<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

// HB-DEP1 (port of ATP OPS-2985 #4187): the deploy webhook launches deploy.sh
// detached and answers at once; a status call on the same header token reads
// the run log back; deploy.sh runs one at a time (mkdir lock, 900 s stale age).
//
// public/deploy.php declares pure functions above a PHP_SAPI === 'cli' return,
// so requiring it here defines them without reading .env or running anything.
require_once dirname(__DIR__, 3).'/public/deploy.php';

const DEP1_TOKEN = 'a-48-char-like-deploy-token-for-the-feature-xxxx';
const DEP1_RUN_LOGS = [
    'deploy-20261202-113700-abc123.log',
    'deploy-20261202-114500-3f9a1c.log',
    'laravel-2026-12-02.log',
];

// ── token: header only (M-5), for a deploy and a status call alike ─────────
test('a missing, wrong, non-string or query-string token is forbidden', function () {
    expect(deployTokenAction(DEP1_TOKEN, [], []))->toBe('forbidden')
        ->and(deployTokenAction(DEP1_TOKEN, ['status' => 'latest'], []))->toBe('forbidden')
        ->and(deployTokenAction(DEP1_TOKEN, ['status' => 'latest'], ['HTTP_X_DEPLOY_TOKEN' => 'wrong']))->toBe('forbidden')
        ->and(deployTokenAction(DEP1_TOKEN, [], ['HTTP_X_DEPLOY_TOKEN' => [DEP1_TOKEN]]))->toBe('forbidden')
        // ?token= stays dead since 2026-08-14: a correct token in the URL is still refused.
        ->and(deployTokenAction(DEP1_TOKEN, ['token' => DEP1_TOKEN], []))->toBe('forbidden')
        ->and(deployTokenAction(DEP1_TOKEN, ['token' => DEP1_TOKEN, 'status' => 'latest'], []))->toBe('forbidden')
        ->and(deployTokenAction('', [], ['HTTP_X_DEPLOY_TOKEN' => '']))->toBe('forbidden');
});

test('a good header token deploys, or reads status when ?status is given', function () {
    $hdr = ['HTTP_X_DEPLOY_TOKEN' => DEP1_TOKEN];

    expect(deployTokenAction(DEP1_TOKEN, [], $hdr))->toBe('deploy')
        ->and(deployTokenAction(DEP1_TOKEN, ['status' => 'latest'], $hdr))->toBe('status');
});

// ── status: only run logs, never a path ────────────────────────────────────
test('status names a run log or the latest one', function () {
    expect(deployStatusLog('deploy-20261202-113700-abc123.log', DEP1_RUN_LOGS))->toBe('deploy-20261202-113700-abc123.log')
        ->and(deployStatusLog('latest', DEP1_RUN_LOGS))->toBe('deploy-20261202-114500-3f9a1c.log')
        ->and(deployStatusLog('latest', ['laravel-2026-12-02.log']))->toBeNull()
        ->and(deployStatusLog('latest', []))->toBeNull();
});

test('status refuses any name outside the run logs', function (mixed $name) {
    expect(deployStatusLog($name, DEP1_RUN_LOGS))->toBeNull();
})->with([
    'dot-dot to .env' => ['../.env'],
    'absolute path' => ['/etc/passwd'],
    'other log' => ['laravel-2026-12-02.log'],
    'NUL byte' => ["deploy-20261202-113700-abc123.log\0.php"],
    'trailing newline' => ["deploy-20261202-113700-abc123.log\n"],
    'run log then dot-dot' => ['deploy-20261202-113700-abc123.log/../../.env'],
    'dot-slash prefix' => ['./deploy-20261202-113700-abc123.log'],
    'glob' => ['deploy-*.log'],
    'stream wrapper' => ['php://filter/resource=../.env'],
    'well-formed but absent' => ['deploy-20261202-120000-nothere.log'],
    'empty' => [''],
    'array' => [['deploy-20261202-113700-abc123.log']],
    'null' => [null],
]);

test('a listed entry that is not a run log name is never served', function () {
    expect(deployStatusLog('../.env', ['../.env']))->toBeNull()
        ->and(deployStatusLog('latest', ['../.env', 'laravel.log']))->toBeNull();
});

test('status answers running, the last result line and the last 20 lines', function () {
    $log = implode("\n", array_map(fn ($i) => "line {$i}", range(1, 30)))
        ."\nDEPLOY STOPPED at abc1234\n→ rebuild\nDEPLOYED abc1234\n";

    $done = deployStatusText('deploy-20261202-113700-abc123.log', false, $log);
    $lines = explode("\n", rtrim($done, "\n"));

    expect($lines[0])->toBe('log: deploy-20261202-113700-abc123.log')
        ->and($lines[1])->toBe('running: no')
        ->and($lines[2])->toBe('result: DEPLOYED abc1234')
        ->and(array_slice($lines, 4))->toHaveCount(20)
        ->and(end($lines))->toBe('DEPLOYED abc1234');

    $running = deployStatusText('deploy-20261202-113700-abc123.log', true, "→ php: /usr/bin/php\n→ sync to origin/main\n");
    expect($running)->toContain("running: yes\nresult: none yet\n");

    foreach (['DEPLOY HELD: load 18.2', 'DEPLOY STOPPED at abc1234 (was def5678)', 'DEPLOY BUSY: another deploy is running (lock 12s old); nothing touched'] as $last) {
        expect(deployStatusText('x', false, "a\n{$last}\n"))->toContain("result: {$last}\n");
    }
});

test('the log tail is bounded', function () {
    $path = tempnam(sys_get_temp_dir(), 'hbdep1');
    file_put_contents($path, str_repeat('x', 200000).'END');

    expect(strlen(deployLogTail($path)))->toBe(65536)
        ->and(deployLogTail($path))->toEndWith('END')
        ->and(deployLogTail($path, 3))->toBe('END');

    unlink($path);
    expect(deployLogTail($path))->toBe('');
});

// ── one deploy at a time ───────────────────────────────────────────────────
test('running means a lock younger than the 900 s stale age', function () {
    expect(deployRunning(1000, 1010))->toBeTrue()
        ->and(deployRunning(1000, 1900))->toBeFalse()
        ->and(deployRunning(false, 1010))->toBeFalse();
});

// ── detached launch ───────────────────────────────────────────────────────
test('the launch returns at once and deploy.sh keeps writing its log', function () {
    $root = sys_get_temp_dir().'/hbdep1-launch-'.bin2hex(random_bytes(4));
    mkdir($root);
    file_put_contents("{$root}/deploy.sh", "echo started\nsleep 3\necho 'DEPLOYED abc1234'\n");
    $log = "{$root}/deploy-20261202-113700-abc123.log";

    $t = microtime(true);
    shell_exec(deployLaunchCommand($root, $log));
    expect(microtime(true) - $t)->toBeLessThan(2.0);

    for ($i = 0; $i < 60 && ! str_contains((string) @file_get_contents($log), 'DEPLOYED'); $i++) {
        usleep(100000);
    }
    expect(file_get_contents($log))->toBe("started\nDEPLOYED abc1234\n");
    File::deleteDirectory($root);
});

test('the launch command quotes its paths and takes nothing from the request', function () {
    expect(deployLaunchCommand("/a b/c'd", '/a b/storage/logs/deploy-x.log'))
        ->toBe("cd '/a b/c'\\''d' && (nohup bash deploy.sh > '/a b/storage/logs/deploy-x.log' 2>&1 &)");

    $php = file_get_contents(base_path('public/deploy.php'));
    // the run id is server-made: date + random_bytes, never $_GET / $_SERVER.
    expect($php)->toContain("'storage/logs/deploy-'.date('Ymd-His').'-'.bin2hex(random_bytes(3)).'.log'")
        ->and($php)->not->toContain('set_time_limit(900)');
});

// ── deploy.sh lock, executed with stubbed php/git/composer ─────────────────
/** @return array{exit:int, out:string, calls:list<string>, lockLeft:bool} */
function dep1RunDeploy(?int $lockAge, string $debug = 'false'): array
{
    $dir = sys_get_temp_dir().'/hbdep1-sh-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists("{$dir}/bootstrap/cache");
    File::ensureDirectoryExists("{$dir}/storage");
    copy(base_path('deploy.sh'), "{$dir}/deploy.sh");
    file_put_contents("{$dir}/.env", "APP_ENV=production\nAPP_DEBUG={$debug}\n");
    file_put_contents("{$dir}/stubs.sh", <<<'SH'
        php() {
            echo "php $*" >> "$STUB_LOG"
            case "$*" in *route:cache*) touch "$APP_ROUTES_CACHE" ;; esac
            return 0
        }
        git() { [ "$1" = rev-parse ] && echo abc1234; return 0; }
        composer() { return 0; }
        SH);
    if ($lockAge !== null) {
        mkdir("{$dir}/storage/deploy.lock");
        touch("{$dir}/storage/deploy.lock", time() - $lockAge);
    }

    try {
        $r = Process::path($dir)->env([
            'BASH_ENV' => "{$dir}/stubs.sh",
            'STUB_LOG' => "{$dir}/calls.log",
            'DEPLOY_IGNORE_LOAD' => '1',
        ])->run(['bash', 'deploy.sh']);

        return [
            'exit' => $r->exitCode(),
            'out' => $r->output(),
            'calls' => @file("{$dir}/calls.log", FILE_IGNORE_NEW_LINES) ?: [],
            'lockLeft' => is_dir("{$dir}/storage/deploy.lock"),
        ];
    } finally {
        File::deleteDirectory($dir);
    }
}

test('a second deploy while one runs says DEPLOY BUSY, exits 1, touches nothing', function () {
    $run = dep1RunDeploy(lockAge: 10);

    expect($run['exit'])->toBe(1)
        ->and(str($run['out'])->trim()->afterLast("\n")->value())->toStartWith('DEPLOY BUSY: another deploy is running')
        ->and($run['out'])->not->toContain('→ php:')
        ->and($run['calls'])->toBe([])
        ->and($run['lockLeft'])->toBeTrue();
});

test('a stale lock (900 s or older) is taken over and freed on exit', function () {
    $run = dep1RunDeploy(lockAge: 1000);

    expect($run['out'])->toContain('stale deploy lock')
        ->and($run['out'])->toContain('DEPLOYED abc1234')
        ->and($run['lockLeft'])->toBeFalse();
});

test('a free lock is taken and freed on exit, a failed run frees it too', function () {
    $run = dep1RunDeploy(lockAge: null);

    expect($run['exit'])->toBe(0)
        ->and($run['out'])->not->toContain('BUSY')
        ->and($run['lockLeft'])->toBeFalse();

    $stopped = dep1RunDeploy(lockAge: null, debug: 'true');
    expect($stopped['exit'])->toBe(1)
        ->and($stopped['out'])->toContain('DEPLOY STOPPED at abc1234')
        ->and($stopped['lockLeft'])->toBeFalse();
});
