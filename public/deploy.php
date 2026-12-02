<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Deploy webhook
|--------------------------------------------------------------------------
| Triggers deploy.sh over HTTPS so a deploy can be kicked off without SSH.
|
| Auth: a secret token. Set DEPLOY_TOKEN in the project .env (a long random
| string). The endpoint fails closed if it's unset.
|
|   curl -H 'X-Deploy-Token: YOURTOKEN' https://<host>/deploy.php
|
| HEADER ONLY (M-5). Presenting this token runs deploy.sh, which does a
| `git reset --hard` then migrations and seeders — it is RCE-equivalent, and a
| ?token= form lands it in access logs, referrers and browser history. The
| query-string branch was removed 2026-08-14; update any bookmark.
|
| If the host disables shell_exec (common on shared hosting) it says so — run
| deploy.sh via the cPanel Terminal / cron instead.
|
| HB-DEP1 (Haze 2026-12-02, port of ATP OPS-2985 #4187): deploy.sh runs
| DETACHED and the call answers 202 at once:
|
|   accepted: deploying origin/main, log storage/logs/deploy-<Ymd>-<His>-<hex>.log
|
| It used to run deploy.sh inside the request and answer with its output, and
| the host cut the request at ~120 s ("Request Timeout", HTTP 500, 2026-12-02)
| with no result line. Read the run back with the status call, same header:
|
|   curl -H 'X-Deploy-Token: YOURTOKEN' 'https://<host>/deploy.php?status=<log name>|latest'
|
| It answers `log: <name>`, `running: yes|no`, `result: <last DEPLOYED /
| DEPLOY STOPPED / DEPLOY HELD / DEPLOY BUSY line | none yet>` and the log's
| last 20 lines. Only run logs storage/logs/deploy-<Ymd>-<His>-<hex>.log are
| readable (storage/ is outside the web root); the requested name is compared
| against a glob of that folder and never used as a path.
|
| One deploy at a time: deploy.sh holds storage/deploy.lock (mkdir) while it
| runs. A deploy call while that lock is younger than 900 s answers 409; a lock
| that old is from a killed run and the next deploy takes it over.
*/

/**
 * HB-DEP1: header token only (M-5: a ?token= is ignored, so refused). Pure.
 * 'forbidden' unless the token matches (hash_equals), for a deploy and a
 * status call alike.
 *
 * @param  array<string, mixed>  $get
 * @param  array<string, mixed>  $server
 * @return 'forbidden'|'status'|'deploy'
 */
function deployTokenAction(string $secret, array $get, array $server): string
{
    $provided = $server['HTTP_X_DEPLOY_TOKEN'] ?? '';
    if ($secret === '' || ! is_string($provided) || ! hash_equals($secret, $provided)) {
        return 'forbidden';
    }

    return array_key_exists('status', $get) ? 'status' : 'deploy';
}

/**
 * HB-DEP1: the run log a status call may read, or null to refuse. Pure. The
 * request value is only compared against $existing (basenames the caller
 * globbed from storage/logs/deploy-*.log), never used as a path. 'latest' =
 * the newest run log by its timestamped name.
 *
 * @param  list<string>  $existing
 */
function deployStatusLog(mixed $requested, array $existing): ?string
{
    $runLogs = array_values(array_filter(
        $existing,
        static fn (string $name): bool => preg_match('/\Adeploy-\d{8}-\d{6}-[a-z0-9]{1,40}\.log\z/', $name) === 1,
    ));

    if ($requested === 'latest') {
        sort($runLogs);

        return $runLogs === [] ? null : $runLogs[count($runLogs) - 1];
    }

    return is_string($requested) && in_array($requested, $runLogs, true) ? $requested : null;
}

/** HB-DEP1: the last $max bytes of a log, read with one bounded fread. '' when unreadable. */
function deployLogTail(string $path, int $max = 65536): string
{
    $fh = is_file($path) ? @fopen($path, 'rb') : false;
    if ($fh === false) {
        return '';
    }
    fseek($fh, max(0, fstat($fh)['size'] - $max));
    $tail = (string) fread($fh, $max);
    fclose($fh);

    return $tail;
}

/** HB-DEP1: deploy.sh holds storage/deploy.lock while it runs; same stale age as deploy.sh. */
function deployRunning(int|false $lockMtime, int $now, int $staleSeconds = 900): bool
{
    return $lockMtime !== false && $now - $lockMtime < $staleSeconds;
}

/** HB-DEP1: the status answer. The result is deploy.sh's last result line (README "Deploy"). */
function deployStatusText(string $name, bool $running, string $tail): string
{
    preg_match_all('/^(?:DEPLOYED \S+|DEPLOY (?:STOPPED|HELD|BUSY)\b.*)$/m', $tail, $m);
    $lines = array_slice(explode("\n", rtrim($tail, "\n")), -20);

    return "log: {$name}\nrunning: ".($running ? 'yes' : 'no')
        ."\nresult: ".(end($m[0]) ?: 'none yet')
        ."\n--- last 20 lines ---\n".implode("\n", $lines)."\n";
}

/**
 * HB-DEP1: launch deploy.sh detached, the exact mechanism ATP uses on the same
 * host: `(nohup ... &)` in its own subshell, so shell_exec() returns at once (a
 * plain `&` keeps the request waiting on the inherited output pipe).
 */
function deployLaunchCommand(string $root, string $log): string
{
    return 'cd '.escapeshellarg($root).' && (nohup bash deploy.sh > '.escapeshellarg($log).' 2>&1 &)';
}

// Everything below is the live webhook. PHP_SAPI is never 'cli' when the web
// server runs this file, so a test can `require` it for the functions above.
if (PHP_SAPI === 'cli') {
    return;
}

$root = dirname(__DIR__);

header('Content-Type: text/plain; charset=UTF-8');
header('Cache-Control: no-store');

/**
 * Read a single key out of the project .env (no framework boot needed).
 *
 * M-28: keeps scanning and returns the LAST match, because that is what
 * phpdotenv does. Returning on the first one made this script disagree with the
 * application about the value of a duplicated key.
 */
$envValue = static function (string $envPath, string $key): ?string {
    if (! is_readable($envPath)) {
        return null;
    }

    $found = null;

    foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || ! str_contains($line, '=')) {
            continue;
        }
        [$k, $v] = explode('=', $line, 2);
        if (trim($k) === $key) {
            $found = trim(trim($v), "\"'");
        }
    }

    return $found;
};

$secret = $envValue($root.'/.env', 'DEPLOY_TOKEN');

if ($secret === null || $secret === '') {
    http_response_code(503);
    exit("Deploy webhook disabled — set DEPLOY_TOKEN in .env to enable it.\n");
}

$action = deployTokenAction($secret, $_GET, $_SERVER);

if ($action === 'forbidden') {
    http_response_code(403);
    exit("Forbidden.\n");
}

$logDir = $root.'/storage/logs';
$running = deployRunning(@filemtime($root.'/storage/deploy.lock'), time());

if ($action === 'status') {
    $name = deployStatusLog($_GET['status'], array_map('basename', glob($logDir.'/deploy-*.log') ?: []));
    if ($name === null) {
        http_response_code(404);
        exit("No such deploy log.\n");
    }
    exit(deployStatusText($name, $running, deployLogTail($logDir.'/'.$name)));
}

// One deploy at a time. deploy.sh's mkdir lock is the atomic guard (two calls
// in the same instant: the second logs DEPLOY BUSY); this answers the common
// case without launching anything.
if ($running) {
    http_response_code(409);
    exit("busy: a deploy is running, nothing started — read it with ?status=latest\n");
}

$disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
if (! function_exists('shell_exec') || in_array('shell_exec', $disabled, true)) {
    http_response_code(500);
    exit("shell_exec is disabled on this host — run `bash deploy.sh` via the cPanel Terminal or a cron job instead.\n");
}

// The run id is made here (time + random_bytes); nothing from the request reaches the shell.
$logRelative = 'storage/logs/deploy-'.date('Ymd-His').'-'.bin2hex(random_bytes(3)).'.log';

ignore_user_abort(true);
shell_exec(deployLaunchCommand($root, $root.'/'.$logRelative));

http_response_code(202);
exit("accepted: deploying origin/main, log {$logRelative}\n");
