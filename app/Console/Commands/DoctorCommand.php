<?php

namespace App\Console\Commands;

use App\Alerts\CheckIn;
use App\Alerts\PostCheckIn;
use App\Backup\BackupFolder;
use App\Backup\BackupName;
use App\Backup\BackupRules;
use App\Deploy\GoLiveChecks;
use App\Models\ShoppingDayPost;
use App\Settings\HouseholdSettings;
use App\Slack\SlackBot;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Is the machine at home set up the way docs/decisions.md asks (MM-10)?
 *
 * Run it after deploying, after a power cut and after a router change: it says, in
 * sentences, whether the app is on the home network only, whether the Slack links
 * lead to it, whether the secrets are the household's own, whether the backups are
 * being made and copied off the machine, and whether the outside checks are set up,
 * with the schedule to give the missed-post check. Exit 0 when nothing needs doing.
 *
 * It reads and judges; it changes nothing. The judgements are GoLiveChecks.
 */
class DoctorCommand extends Command
{
    /** How old the newest backup may be before it is worth saying: a day, plus slack for a late run. */
    private const BACKUP_STALE_HOURS = 26;

    protected $signature = 'milly:doctor';

    protected $description = 'Check the home deploy: the address, the secrets, the backups and the outside alerts';

    private int $problems = 0;

    public function handle(): int
    {
        $this->section('On the home network or the tailnet, and only there');
        $this->report(
            sprintf('Published on %s:%s, links to %s', config('deploy.bind_address'), config('deploy.port'), config('app.url')),
            GoLiveChecks::address((string) config('app.url'), (string) config('deploy.bind_address'), (string) config('deploy.port')),
        );
        $this->detail('Reachable from', GoLiveChecks::reach((string) config('deploy.bind_address')));

        $this->section('Secrets and safety');
        $this->report('Database passwords', GoLiveChecks::databasePasswords(
            config('database.connections.'.config('database.default').'.password'),
            config('deploy.db_root_password'),
        ));
        $this->report('Error pages and destructive commands', GoLiveChecks::debug(
            (bool) config('app.debug'),
            (string) config('app.env'),
        ));
        $this->slack();

        $this->section('The missed-post alert');
        $this->missedPost();

        $this->section('Backups');
        $this->backups();

        $this->newLine();

        if ($this->problems === 0) {
            $this->components->info('Nothing to do: the home deploy looks right.');

            return self::SUCCESS;
        }

        $this->components->warn(sprintf(
            '%d %s to look at, above.',
            $this->problems,
            $this->problems === 1 ? 'thing' : 'things',
        ));

        return self::FAILURE;
    }

    /**
     * The token, and the channel the posts go to. The channel is a setting since
     * MM-31, and the settings live in the database, which is exactly what may be
     * down after a power cut: then the .env channel is checked, it is said, and the
     * doctor goes on to the alerts and the backups (MM-31 review, B1).
     */
    private function slack(): void
    {
        try {
            $channel = SlackBot::channel();
        } catch (Throwable $failure) {
            $channel = HouseholdSettings::slackChannelFromEnv();

            $this->report('Reading the Slack channel', [sprintf(
                'Could not read the Slack channel from Settings, so this checked the one in .env, %s. (%s)',
                $channel === '' ? 'which is empty' : $channel,
                $failure->getMessage(),
            )]);
        }

        $problem = SlackBot::problemWith(config('services.slack.notifications.bot_user_oauth_token'), $channel);
        $this->report('Slack bot token and channel', $problem === null ? [] : [$problem]);
    }

    private function missedPost(): void
    {
        $url = config('alerts.missed_post_ping_url');

        if (! CheckIn::isSetUp($url)) {
            $this->report('Missed-post check', ['MISSED_POST_PING_URL is not set, so nobody hears about a post that did not go out. The README, "The missed-post alert", says how to set one up.']);
        } else {
            $problem = CheckIn::problemWith($url, 'MISSED_POST_PING_URL');
            $this->report('Missed-post check', $problem === null ? [] : [$problem]);
        }

        try {
            $shoppingTimes = HouseholdSettings::shoppingTimes();
            $postTime = HouseholdSettings::planPostTime();

            $this->detail('The schedule to give the check', PostCheckIn::describe($shoppingTimes, $postTime));
            $this->detail('as cron', PostCheckIn::cron($shoppingTimes, $postTime));
            $this->detail('in the time zone', HouseholdSettings::timeZone());
            $this->detail('with a grace period of', '1 hour');

            $last = ShoppingDayPost::query()->whereNotNull('checked_in_at')->latest('checked_in_at')->first();
            $this->detail('Last told', $last === null
                ? 'never'
                : sprintf('the shop on %s, at %s', $last->shopping_date->format('D j M'), $this->kitchen($last->checked_in_at)));
        } catch (Throwable $failure) {
            $this->report('Reading the settings', [$failure->getMessage()]);
        }
    }

    private function backups(): void
    {
        $now = CarbonImmutable::now();
        $local = new BackupFolder((string) config('backup.path'), 'backup folder');

        // Read-only: the doctor never makes a folder, so it cannot hide a missing one.
        $problem = $local->problem();

        if ($problem !== null) {
            $this->report('Backup folder', [$problem]);

            return;
        }

        try {
            $keep = BackupRules::keep(config('backup.keep'));
            $at = BackupRules::time((string) config('backup.at'));
        } catch (Throwable $failure) {
            $this->report('Backup settings', [$failure->getMessage()]);

            return;
        }

        $names = $local->names();
        $this->detail('Made daily at', $at.' (BACKUP_AT), keeping the newest '.$keep.' (BACKUP_KEEP)');
        $this->freshness('Backups on this machine', $names, $now, 'BACKUP_DIR');

        $copyPath = config('backup.copy_path');

        if ($copyPath === null) {
            $this->report('Copied off the machine', ['BACKUP_COPY_DIR is not set, so the backups are only on this machine, and a dead disk takes them with the data. The README, "Backups", lists places to point it.']);
        } else {
            $copy = new BackupFolder((string) $copyPath, 'off-machine folder');
            $problem = $copy->problem(requireMarker: true);

            $problem === null
                ? $this->freshness('Backups off the machine', $copy->names(), $now, 'BACKUP_COPY_DIR')
                : $this->report('Copied off the machine', [$problem]);
        }

        $url = config('alerts.missed_backup_ping_url');
        $problem = CheckIn::isSetUp($url)
            ? CheckIn::problemWith($url, 'MISSED_BACKUP_PING_URL')
            : 'MISSED_BACKUP_PING_URL is not set, so nobody hears about a backup that stopped. Optional, but cheap: a check that expects a ping every day, with a few hours\' grace.';
        $this->report('Missed-backup check', $problem === null ? [] : [$problem]);
    }

    /**
     * How many backups a folder holds and how old the newest is, said as a pass or a
     * problem.
     *
     * @param  array<int, string>  $names
     */
    private function freshness(string $label, array $names, CarbonImmutable $now, string $setting): void
    {
        if ($names === []) {
            $this->report("{$label}: none", ["There are none yet in the folder {$setting} names. Run `make backup`, then `make restore-check`."]);

            return;
        }

        $newest = BackupName::takenAt($names[0], (string) config('app.schedule_timezone'));
        $stale = $newest !== null && $newest->diffInHours($now) > self::BACKUP_STALE_HOURS;

        $this->report(sprintf('%s: %d', $label, count($names)), $stale
            ? ["The newest backup is from {$newest->format('D j M, g:i a')}. Is the scheduler running? `docker compose ps`, then storage/logs/backup.log."]
            : []);
        $this->detail('newest', sprintf('%s, %s', $names[0], $newest?->diffForHumans() ?? ''));
    }

    private function section(string $title): void
    {
        $this->newLine();
        $this->line("  <options=bold>{$title}</>");
    }

    /**
     * @param  array<int, string>  $problems
     */
    private function report(string $label, array $problems): void
    {
        $this->components->twoColumnDetail($label, $problems === [] ? '<fg=green;options=bold>OK</>' : '<fg=yellow;options=bold>LOOK</>');

        foreach ($problems as $problem) {
            $this->line('    <fg=yellow>→</> '.$problem);
            $this->problems++;
        }
    }

    private function detail(string $label, string $value): void
    {
        $this->components->twoColumnDetail("<fg=gray>{$label}</>", "<fg=gray>{$value}</>");
    }

    private function kitchen(CarbonImmutable $moment): string
    {
        return $moment->setTimezone(HouseholdSettings::timeZone())->format('g:i a \o\n D j M');
    }
}
