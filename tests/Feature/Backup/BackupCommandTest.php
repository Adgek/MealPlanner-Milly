<?php

use App\Backup\BackupFolder;
use App\Backup\BackupName;
use App\Console\Commands\BackupCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

/*
 * The daily backup end to end (MM-10). The dumps are real: MySQL's own mysqldump,
 * against the test database, into folders made for each test. The outside check is
 * faked. The kitchen is in Toronto and the backup time is 3:30 am.
 */

const BACKUP_PING_URL = 'https://hc-ping.com/0a0b0c0d-2222-4a5b-9c3d-2e2f2a2b2c2d';

function aBackupFolder(string $name): string
{
    $path = sys_get_temp_dir().'/milly-backup-test-'.$name.'-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($path);

    return $path;
}

/**
 * @return array<int, string> the folder's file names, sorted
 */
function filesIn(string $folder): array
{
    $names = array_values(array_diff(scandir($folder) ?: [], ['.', '..']));
    sort($names);

    return $names;
}

/**
 * @return array{0: int, 1: string}
 */
function backupRun(array $options = []): array
{
    $status = Artisan::call('milly:backup', $options);

    return [$status, Artisan::output()];
}

/**
 * Old backups, as files with nothing in them: only their names matter to retention.
 */
function oldBackupsIn(string $folder, string ...$moments): void
{
    foreach ($moments as $moment) {
        touch($folder.'/'.BackupName::for(Carbon::parse($moment, 'America/Toronto'), 'America/Toronto'));
    }
}

beforeEach(function () {
    $this->local = aBackupFolder('local');
    $this->copy = aBackupFolder('copy');
    // The household's mark that this really is the off-machine folder (MM-10 review).
    touch($this->copy.'/'.BackupFolder::MARKER);

    config([
        'app.schedule_timezone' => 'America/Toronto',
        'backup.path' => $this->local,
        'backup.copy_path' => null,
        'backup.keep' => 3,
        'backup.at' => '03:30',
        'alerts.missed_backup_ping_url' => null,
    ]);

    Http::swap((new Factory)->preventStrayRequests());
    Http::fake([BACKUP_PING_URL => Http::response('OK')]);
    Cache::forget(BackupCommand::CHECKED_IN_ON);

    theKitchenClockSays('2026-01-11 03:30:00');
});

afterEach(function () {
    Carbon::setTestNow();
    File::deleteDirectory($this->local);
    File::deleteDirectory($this->copy);
});

it('writes a gzipped dump that holds every table and ends where mysqldump finished', function () {
    [$status, $output] = backupRun();

    expect($status)->toBe(0)
        ->and($output)->toContain('Backed up the database "milly_test" to milly-2026-01-11-033000.sql.gz')
        ->and(filesIn($this->local))->toBe(['milly-2026-01-11-033000.sql.gz']);

    $sql = gzdecode(file_get_contents($this->local.'/milly-2026-01-11-033000.sql.gz'));

    expect($sql)->toContain('CREATE TABLE `settings`')
        ->and($sql)->toContain('CREATE TABLE `shopping_day_posts`')
        ->and($sql)->toContain('CREATE TABLE `plan_grocery_items`')
        // No CREATE DATABASE or USE: it restores into whichever empty database it is given.
        ->and($sql)->not->toContain('CREATE DATABASE')
        ->and($sql)->not->toContain('USE `')
        ->and(trim($sql))->toContain('-- Dump completed on');
});

it('makes one a day when the scheduler asks, and catches up a missed night', function () {
    theKitchenClockSays('2026-01-11 03:15:00');
    backupRun(['--if-due' => true]);
    expect(filesIn($this->local))->toBe([]);

    // The machine was asleep at 3:30 and wakes at 9:12.
    theKitchenClockSays('2026-01-11 09:12:00');
    backupRun(['--if-due' => true]);

    theKitchenClockSays('2026-01-11 09:27:00');
    [$status, $output] = backupRun(['--if-due' => true]);

    expect($status)->toBe(0)
        ->and($output)->toBe('')
        ->and(filesIn($this->local))->toBe(['milly-2026-01-11-091200.sql.gz']);
});

it('keeps the newest few and leaves every other file alone', function () {
    oldBackupsIn($this->local, '2026-01-07 03:30:00', '2026-01-08 03:30:00', '2026-01-09 03:30:00', '2026-01-10 03:30:00');
    touch($this->local.'/README.txt');

    [, $output] = backupRun(['--if-due' => true]);

    expect($output)->toContain('Removed 2 old backups')
        ->and($output)->toContain('keeping the newest 3')
        ->and(filesIn($this->local))->toBe([
            'README.txt',
            'milly-2026-01-09-033000.sql.gz',
            'milly-2026-01-10-033000.sql.gz',
            'milly-2026-01-11-033000.sql.gz',
        ]);
});

it('copies to the off-machine folder what it is missing, and keeps the newest few there too', function () {
    config(['backup.copy_path' => $this->copy]);
    oldBackupsIn($this->local, '2026-01-09 03:30:00', '2026-01-10 03:30:00');
    oldBackupsIn($this->copy, '2026-01-06 03:30:00', '2026-01-07 03:30:00', '2026-01-08 03:30:00', '2026-01-09 03:30:00');

    [$status, $output] = backupRun(['--if-due' => true]);

    expect($status)->toBe(0)
        ->and($output)->toContain('Copied milly-2026-01-10-033000.sql.gz to the off-machine folder.')
        ->and($output)->toContain('Copied milly-2026-01-11-033000.sql.gz to the off-machine folder.')
        ->and(filesIn($this->copy))->toBe([
            BackupFolder::MARKER,
            'milly-2026-01-09-033000.sql.gz',
            'milly-2026-01-10-033000.sql.gz',
            'milly-2026-01-11-033000.sql.gz',
        ])
        ->and(file_get_contents($this->copy.'/milly-2026-01-11-033000.sql.gz'))
        ->toBe(file_get_contents($this->local.'/milly-2026-01-11-033000.sql.gz'));
});

it('says plainly when the off-machine folder is not there, keeps the backup, and does not check in', function () {
    config([
        'backup.copy_path' => '/proc/no-such-share',
        'alerts.missed_backup_ping_url' => BACKUP_PING_URL,
    ]);

    [$status, $output] = backupRun(['--if-due' => true]);

    expect($status)->toBe(1)
        ->and($output)->toContain('The off-machine folder (/proc/no-such-share) is not there')
        ->and($output)->toContain('BACKUP_COPY_DIR')
        ->and(filesIn($this->local))->toBe(['milly-2026-01-11-033000.sql.gz']);

    Http::assertNothingSent();
});

it('tells the missed-backup check once a day, once the backup is off the machine', function () {
    config([
        'backup.copy_path' => $this->copy,
        'alerts.missed_backup_ping_url' => BACKUP_PING_URL,
    ]);

    backupRun(['--if-due' => true]);

    theKitchenClockSays('2026-01-11 03:45:00');
    backupRun(['--if-due' => true]);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->url() === BACKUP_PING_URL
        && $request->body() === 'Backed up: milly-2026-01-11-033000.sql.gz. 1 kept on the machine, 1 off it.');

    theKitchenClockSays('2026-01-12 03:30:00');
    backupRun(['--if-due' => true]);

    Http::assertSentCount(2);
});

it('tries the check-in again on the next run when the check could not be reached', function () {
    config(['alerts.missed_backup_ping_url' => BACKUP_PING_URL]);

    Http::swap((new Factory)->preventStrayRequests());
    Http::fake([BACKUP_PING_URL => fn () => Http::failedConnection('cURL error 6: Could not resolve host')]);

    [$status, $output] = backupRun(['--if-due' => true]);

    expect($status)->toBe(0)
        ->and($output)->toContain('could not be reached')
        ->and($output)->toContain('The backup itself is fine');

    Http::swap((new Factory)->preventStrayRequests());
    Http::fake([BACKUP_PING_URL => Http::response('OK')]);

    theKitchenClockSays('2026-01-11 03:45:00');
    backupRun(['--if-due' => true]);

    Http::assertSentCount(1);
    expect(filesIn($this->local))->toHaveCount(1);
});

it('leaves nothing behind that looks like a backup when mysqldump fails', function () {
    Process::fake(['*mysqldump*' => Process::result(
        errorOutput: "mysqldump: Got error: 1045: Access denied for user 'milly'@'172.18.0.4' (using password: YES) when trying to connect",
        exitCode: 2,
    )]);

    [$status, $output] = backupRun();

    expect($status)->toBe(1)
        ->and($output)->toContain('mysqldump could not back up the database "milly_test" (exit 2)')
        ->and($output)->toContain('Access denied')
        ->and(filesIn($this->local))->toBe([]);
});

it('never passes the database password on the command line', function () {
    Process::fake(['*' => Process::result(exitCode: 2)]);

    backupRun();

    Process::assertRan(function ($process) {
        $command = is_array($process->command) ? implode(' ', $process->command) : $process->command;

        return str_contains($command, '--defaults-extra-file=')
            && ! str_contains($command, (string) config('database.connections.mysql_testing.password'));
    });
});

it('refuses a dump that stopped before the end', function () {
    // mysqldump "succeeds" but the file it wrote has no closing line: a full disk.
    Process::fake(function ($process) {
        foreach ($process->command as $argument) {
            if (str_starts_with($argument, '--result-file=')) {
                file_put_contents(substr($argument, strlen('--result-file=')), "CREATE TABLE `settings` (\n");
            }
        }

        return Process::result();
    });

    [$status, $output] = backupRun();

    expect($status)->toBe(1)
        ->and($output)->toContain('stopped before the end of the database')
        ->and(filesIn($this->local))->toBe([]);
});

it('explains a bad setting in .env instead of guessing', function () {
    config(['backup.keep' => 0]);

    [$status, $output] = backupRun();

    expect($status)->toBe(1)
        ->and($output)->toContain('BACKUP_KEEP in .env is "0"')
        ->and(filesIn($this->local))->toBe([]);
});

it('is scheduled every fifteen minutes, deciding for itself, with its output in a log', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains((string) $event->command, 'milly:backup'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->command)->toContain('--if-due')
        ->and($events->first()->expression)->toBe('*/15 * * * *')
        ->and($events->first()->output)->toEndWith('storage/logs/backup.log');
});

it('copies nothing and tells nobody when the off-machine folder lacks its marker, as an unmounted disk leaves it', function () {
    // The NAS is not mounted: its mount point is an ordinary, empty folder on this machine.
    unlink($this->copy.'/'.BackupFolder::MARKER);

    config([
        'backup.copy_path' => $this->copy,
        'alerts.missed_backup_ping_url' => BACKUP_PING_URL,
    ]);

    [$status, $output] = backupRun(['--if-due' => true]);

    expect($status)->toBe(1)
        ->and($output)->toContain('has no .milly-backup-target file')
        ->and(filesIn($this->copy))->toBe([])
        ->and(filesIn($this->local))->toBe(['milly-2026-01-11-033000.sql.gz']);

    Http::assertNothingSent();
});

it('makes one backup and touches nothing else with --no-prune, so a restore never removes the backup it is restoring', function () {
    config(['backup.copy_path' => $this->copy, 'alerts.missed_backup_ping_url' => BACKUP_PING_URL]);
    oldBackupsIn($this->local, '2026-01-08 03:30:00', '2026-01-09 03:30:00', '2026-01-10 03:30:00');

    [$status, $output] = backupRun(['--no-prune' => true]);

    expect($status)->toBe(0)
        ->and($output)->toContain('Backed up the database "milly_test" to milly-2026-01-11-033000.sql.gz')
        ->and($output)->not->toContain('Removed')
        ->and(filesIn($this->local))->toBe([
            'milly-2026-01-08-033000.sql.gz',
            'milly-2026-01-09-033000.sql.gz',
            'milly-2026-01-10-033000.sql.gz',
            'milly-2026-01-11-033000.sql.gz',
        ])
        ->and(filesIn($this->copy))->toBe([BackupFolder::MARKER]);

    Http::assertNothingSent();
});
