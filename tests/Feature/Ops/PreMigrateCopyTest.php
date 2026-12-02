<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

// HB-MIG1 (S6, OPS-23): deploy.sh takes a database copy before `migrate --force`
// when migrations are pending, and stops before migrate if the copy fails.
//
// Unlike DeployAndResilienceTest, this EXECUTES deploy.sh: a copy of it runs in
// a temp dir with php/git/composer replaced by shell functions (BASH_ENV), so
// no real git, composer, artisan or database is touched. The php stub logs
// every call; the order of that log is the behaviour under test.

/** @return array{exit:int, out:string, calls:list<string>} */
function runDeployWithStubs(int $statusExit, int $backupExit = 0): array
{
    $dir = sys_get_temp_dir().'/hb-deploy-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists("{$dir}/bootstrap/cache");
    copy(base_path('deploy.sh'), "{$dir}/deploy.sh");
    file_put_contents("{$dir}/.env", "APP_ENV=production\nAPP_DEBUG=false\n");
    file_put_contents("{$dir}/stubs.sh", <<<'SH'
        php() {
            echo "php $*" >> "$STUB_LOG"
            case "$*" in
                *migrate:status*) return "$STUB_STATUS" ;;
                *backup:run*) return "$STUB_BACKUP" ;;
                *route:cache*) touch "$APP_ROUTES_CACHE" ;;
            esac
            return 0
        }
        git() { [ "$1" = rev-parse ] && echo abc1234; return 0; }
        composer() { return 0; }
        SH);

    try {
        $result = Process::path($dir)->env([
            'BASH_ENV' => "{$dir}/stubs.sh",
            'STUB_LOG' => "{$dir}/calls.log",
            'STUB_STATUS' => (string) $statusExit,
            'STUB_BACKUP' => (string) $backupExit,
            'DEPLOY_IGNORE_LOAD' => '1',
        ])->run(['bash', 'deploy.sh']);

        return [
            'exit' => $result->exitCode(),
            'out' => $result->output(),
            'calls' => file("{$dir}/calls.log", FILE_IGNORE_NEW_LINES) ?: [],
        ];
    } finally {
        File::deleteDirectory($dir);
    }
}

/** Index of the first stub call containing $needle, or -1. */
function callIndex(array $calls, string $needle): int
{
    foreach ($calls as $i => $call) {
        if (str_contains($call, $needle)) {
            return $i;
        }
    }

    return -1;
}

test('pending migrations: the copy is taken before migrate, named after the sha', function () {
    $run = runDeployWithStubs(statusExit: 2);

    $backup = callIndex($run['calls'], 'artisan backup:run --pre-migrate=abc1234');
    $migrate = callIndex($run['calls'], 'artisan migrate --force');

    expect($run['exit'])->toBe(0)
        ->and($backup)->toBeGreaterThan(-1)
        ->and($migrate)->toBeGreaterThan($backup)
        ->and($run['out'])->toContain('DEPLOYED abc1234');
});

test('no pending migrations: no copy, migrate still runs', function () {
    $run = runDeployWithStubs(statusExit: 0);

    expect($run['exit'])->toBe(0)
        ->and(callIndex($run['calls'], 'backup:run'))->toBe(-1)
        ->and(callIndex($run['calls'], 'artisan migrate --force'))->toBeGreaterThan(-1);
});

test('status unreadable: the copy is taken anyway (fail closed)', function () {
    $run = runDeployWithStubs(statusExit: 1);

    expect(callIndex($run['calls'], 'backup:run --pre-migrate'))->toBeGreaterThan(-1);
});

test('a failed copy stops the deploy before migrate, non-zero, one clear line', function () {
    $run = runDeployWithStubs(statusExit: 2, backupExit: 1);
    $lines = array_values(array_filter(explode("\n", trim($run['out']))));

    expect($run['exit'])->not->toBe(0)
        ->and(callIndex($run['calls'], 'artisan migrate --force'))->toBe(-1)
        ->and(callIndex($run['calls'], 'db:seed'))->toBe(-1)
        ->and($run['out'])->toContain('DEPLOY STOPPED: database copy before migrate failed')
        ->and(end($lines))->toStartWith('DEPLOY STOPPED at abc1234');
});

// ── backup:run --pre-migrate: the command deploy.sh calls ──────────────────

function fakePreMigrateDisk(): void
{
    Storage::fake('local');
    config(['backup.disk' => 'local', 'backup.path' => 'backups']);
    config(['database.connections.'.config('database.default').'.driver' => 'mysql']);
    Process::fake(['mysqldump*' => Process::result(str_repeat('-- dump', 200))]);
}

test('backup:run --pre-migrate writes a premigrate dump, no .env, prints path and size only', function () {
    fakePreMigrateDisk();

    $this->artisan('backup:run --pre-migrate=abc1234')
        ->expectsOutputToContain('db-premigrate-')
        ->doesntExpectOutputToContain('BACKUP_DISK')
        ->assertSuccessful();

    $files = Storage::disk('local')->files('backups');
    expect($files)->toHaveCount(1)
        ->and($files[0])->toMatch('/^backups\/db-premigrate-\d{4}-\d{2}-\d{2}_\d{6}-abc1234\.sql$/');
});

test('backup:run --pre-migrate keeps only the last 3 premigrate dumps and never touches nightly ones', function () {
    fakePreMigrateDisk();
    $disk = Storage::disk('local');
    foreach (['2026-11-01_010000-aaa1111', '2026-11-02_010000-bbb2222', '2026-11-03_010000-ccc3333'] as $old) {
        $disk->put("backups/db-premigrate-{$old}.sql", 'x');
    }
    $disk->put('backups/db-2026-11-01_020000.sql', 'nightly');

    $this->artisan('backup:run --pre-migrate=abc1234')->assertSuccessful();

    $files = $disk->files('backups');
    expect($files)->toHaveCount(4)
        ->and($files)->toContain('backups/db-2026-11-01_020000.sql')
        ->and($files)->not->toContain('backups/db-premigrate-2026-11-01_010000-aaa1111.sql');
});

test('backup:run --pre-migrate rejects a value that is not a short sha', function () {
    fakePreMigrateDisk();

    $this->artisan('backup:run', ['--pre-migrate' => '../../evil'])->assertFailed();

    expect(Storage::disk('local')->files('backups'))->toBeEmpty();
});
