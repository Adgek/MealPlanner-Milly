<?php

use App\Backup\BackupName;
use App\Models\ShoppingDayPost;
use App\Settings\HouseholdSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

/*
 * `milly:doctor` (MM-10): the home deploy checked in one command. The judgements are
 * unit-tested in GoLiveChecksTest; this is the command reading the real config,
 * settings and folders, and its exit code.
 */

beforeEach(function () {
    $this->local = sys_get_temp_dir().'/milly-doctor-'.bin2hex(random_bytes(4));
    $this->copy = $this->local.'-copy';
    File::ensureDirectoryExists($this->local);
    File::ensureDirectoryExists($this->copy);

    theKitchenClockSays('2026-01-11 09:00:00');
    $backup = BackupName::for(Carbon::parse('2026-01-11 03:30:00', 'America/Toronto'), 'America/Toronto');
    touch($this->local.'/'.$backup);
    touch($this->copy.'/'.$backup);
    touch($this->copy.'/.milly-backup-target');

    config([
        'app.url' => 'http://192.168.1.50:8000',
        'app.debug' => false,
        'app.env' => 'production',
        'app.schedule_timezone' => 'America/Toronto',
        'deploy.bind_address' => '192.168.1.50',
        'deploy.port' => '8000',
        'deploy.db_root_password' => 'a-household-root-password',
        'database.connections.mysql_testing.password' => 'a-household-password',
        'services.slack.notifications.bot_user_oauth_token' => 'xoxb-household',
        'services.slack.notifications.channel' => '#meal-plan',
        'alerts.missed_post_ping_url' => 'https://hc-ping.com/5f1c0c4e-1111-4a5b-9c3d-2e2f2a2b2c2d',
        'alerts.missed_backup_ping_url' => 'https://hc-ping.com/0a0b0c0d-2222-4a5b-9c3d-2e2f2a2b2c2d',
        'backup.path' => $this->local,
        'backup.copy_path' => $this->copy,
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
    File::deleteDirectory($this->local);
    File::deleteDirectory($this->copy);
});

it('passes a home deploy that is set up, and prints the schedule for the missed-post check', function () {
    ShoppingDayPost::factory()->checkedIn()->create(['shopping_date' => '2026-01-11']);

    $status = Artisan::call('milly:doctor');
    $output = Artisan::output();

    expect($status)->toBe(0)
        ->and($output)->toContain('Nothing to do: the home deploy looks right.')
        ->and($output)->toContain('7:00 pm on Tuesday and Saturday')
        ->and($output)->toContain('0 19 * * 2,6')
        ->and($output)->toContain('America/Toronto')
        ->and($output)->toContain('the shop on Sun 11 Jan')
        ->and($output)->toContain('milly-2026-01-11-033000.sql.gz')
        ->not->toContain('LOOK');
});

it('lists what is left to do on a machine still set up for development', function () {
    config([
        'app.url' => 'http://localhost:8000',
        'app.debug' => true,
        'deploy.bind_address' => '0.0.0.0',
        'alerts.missed_post_ping_url' => null,
        'backup.copy_path' => null,
    ]);
    File::cleanDirectory($this->local);

    $status = Artisan::call('milly:doctor');
    $output = Artisan::output();

    expect($status)->toBe(1)
        ->and($output)->toContain('published on every network')
        ->and($output)->toContain("opens the phone's own address")
        ->and($output)->toContain('APP_DEBUG is true')
        ->and($output)->toContain('MISSED_POST_PING_URL is not set')
        ->and($output)->toContain('There are none yet')
        ->and($output)->toContain('BACKUP_COPY_DIR is not set')
        ->and($output)->toContain('6 things to look at');
});

it('says when the newest backup is more than a day old', function () {
    theKitchenClockSays('2026-01-13 09:00:00');

    Artisan::call('milly:doctor');

    expect(Artisan::output())->toContain('The newest backup is from Sun 11 Jan, 3:30 am. Is the scheduler running?');
});

it('says when the off-machine folder has no marker, and makes no folder that is missing', function () {
    unlink($this->copy.'/.milly-backup-target');
    config(['backup.path' => $this->local.'-not-there']);

    Artisan::call('milly:doctor');
    $output = Artisan::output();

    expect($output)->toContain('is not there')
        ->and(is_dir($this->local.'-not-there'))->toBeFalse();

    config(['backup.path' => $this->local]);
    Artisan::call('milly:doctor');

    expect(Artisan::output())->toContain('has no .milly-backup-target file');
});

it('checks the Slack channel saved on the Settings page, not only the one in .env (MM-31)', function () {
    config(['services.slack.notifications.channel' => '']);

    Artisan::call('milly:doctor');
    expect(Artisan::output())->toContain('No Slack channel is set. Name the household channel on the Settings page');

    HouseholdSettings::set(HouseholdSettings::KEY_SLACK_CHANNEL, '#dinner-crew');

    Artisan::call('milly:doctor');
    expect(Artisan::output())->not->toContain('No Slack channel is set');
});

it('keeps going when the database cannot be read, and checks the channel in .env (MM-31 review)', function () {
    // The household's database is down, or its password no longer matches: every
    // read of a setting fails. The test's own connection is left alone.
    config([
        'database.connections.broken' => array_merge(
            config('database.connections.mysql_testing'),
            ['database' => 'no_such_database_test'],
        ),
        'database.default' => 'broken',
    ]);

    $status = Artisan::call('milly:doctor');
    $output = Artisan::output();

    expect($status)->toBe(1)
        ->and($output)->toContain('Could not read the Slack channel from Settings, so this checked the one in .env, #meal-plan')
        ->and($output)->not->toContain('No Slack channel is set')
        // The sections after Slack still ran.
        ->and($output)->toContain('Missed-post check')
        ->and($output)->toContain('milly-2026-01-11-033000.sql.gz');

    // Back to the test's own database, which RefreshDatabase rolls back.
    config(['database.default' => 'mysql_testing']);
});
