<?php

namespace App\Console\Commands;

use App\Alerts\CheckIn;
use App\Backup\BackupFolder;
use App\Backup\BackupName;
use App\Backup\BackupRules;
use App\Backup\DatabaseDump;
use App\Backup\Exceptions\BackupFailed;
use App\Backup\PhotoArchive;
use App\Planning\CalendarDate;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Number;
use Throwable;

/**
 * Back up the household's database (MM-10), and its recipe photos beside it (MM-35).
 *
 *   - **`milly:backup`** makes a backup now, whatever the time: before an upgrade, or
 *     to try it.
 *   - **`milly:backup --no-prune`** makes one backup and does nothing else. `make
 *     restore` runs it before it replaces the database: a full run would remove the
 *     oldest backup when there are already BACKUP_KEEP, and that may be the very one
 *     being restored (MM-10 review).
 *   - **`milly:backup --if-due`** is what the scheduler runs. It makes today's backup
 *     once the kitchen clock passes BACKUP_AT, or as soon as the machine is next up
 *     after that, and does nothing otherwise.
 *
 * Either way it then copies to the off-machine folder whatever that folder is
 * missing, keeps the newest BACKUP_KEEP in each folder, and pings the missed-backup
 * check once today's backup exists in both places. The rules are BackupRules; the
 * files are BackupFolder's; this only puts them in order and says what happened.
 */
class BackupCommand extends Command
{
    /** The cache key that remembers the kitchen date of the last missed-backup ping. */
    public const CHECKED_IN_ON = 'alerts.backup.checked_in_on';

    protected $signature = 'milly:backup
        {--if-due : Only back up if today\'s backup has not been made yet and BACKUP_AT has passed (what the scheduler runs)}
        {--no-prune : Make this one backup and touch nothing else: no copy, no old backups removed, no check-in (what make restore runs first)}';

    protected $description = 'Back up the database to the backup folder, copy it off the machine, and keep the newest few';

    public function handle(): int
    {
        try {
            $now = CarbonImmutable::now();
            $timeZone = (string) config('app.schedule_timezone');
            $keep = BackupRules::keep(config('backup.keep'));
            $at = BackupRules::time((string) config('backup.at'));

            $local = new BackupFolder((string) config('backup.path'), 'backup folder');
            $local->assertWritable();

            $copy = config('backup.copy_path')
                ? new BackupFolder((string) config('backup.copy_path'), 'off-machine folder')
                : null;

            if ($this->option('no-prune')) {
                $this->backUp($local, $now, $timeZone);

                return self::SUCCESS;
            }

            if (! $this->option('if-due') || BackupRules::isDue($now, $timeZone, $at, $local->names())) {
                $this->backUp($local, $now, $timeZone);
            } else {
                $this->whenVerbose('Today\'s backup is already made.');
                $this->catchUpPhotos($local, $now, $timeZone);
            }

            if ($copy !== null) {
                $copy->assertReadyForCopies();
                $this->copy($local, $copy, $keep);
            }

            $this->prune($local, $keep);

            if ($copy !== null) {
                $this->prune($copy, $keep);
            }

            $this->checkIn($local, $copy, $now, $timeZone, $keep);
        } catch (Throwable $failure) {
            // One sentence a person can act on, never a stack trace.
            $this->components->error($failure->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * The photos first, then the database (MM-35): the dump is what makes it a
     * backup, so a dump that is there has its photos beside it. A dump that fails
     * takes its photos with it.
     *
     * Photos that cannot be archived (a full disk, an unreadable folder) never
     * cost the database its backup: the dump is still made, and then the run
     * fails with both facts in the sentence, so it is not copied, pruned against
     * or checked in, and the next run tries again.
     */
    private function backUp(BackupFolder $local, CarbonImmutable $now, string $timeZone): void
    {
        $dump = DatabaseDump::fromConfig();
        $name = BackupName::for($now, $timeZone);
        $photosPath = $local->pathTo(BackupName::photosFor($name));
        $photos = 0;
        $photosFailed = null;

        try {
            $photos = PhotoArchive::fromConfig()->to($photosPath);
        } catch (Throwable $failure) {
            $photosFailed = $failure;
        }

        try {
            $size = $dump->to($local->pathTo($name));
        } catch (Throwable $failure) {
            if ($photos > 0) {
                @unlink($photosPath);
            }

            throw $failure;
        }

        if ($photosFailed !== null) {
            throw new BackupFailed(sprintf(
                'The database is backed up to %s, but the recipe photos are not, and the next run tries them again: %s',
                $name,
                $photosFailed->getMessage(),
            ));
        }

        $this->components->info(sprintf(
            'Backed up the database "%s" to %s (%s).',
            $dump->database(),
            $name,
            Number::fileSize($size, precision: 1),
        ));

        if ($photos === 0) {
            $this->whenVerbose('There are no recipe photos to back up.');

            return;
        }

        $this->components->info(sprintf(
            'Backed up the recipe photos (%d %s) to %s (%s).',
            $photos,
            $photos === 1 ? 'file' : 'files',
            BackupName::photosFor($name),
            Number::fileSize((int) filesize($photosPath), precision: 1),
        ));
    }

    /**
     * Today's backup was made but its photos could not be (MM-35): try them again,
     * beside the same dump. Photos from a few minutes later than the dump are far
     * better than none.
     */
    private function catchUpPhotos(BackupFolder $local, CarbonImmutable $now, string $timeZone): void
    {
        $today = CalendarDate::in($now, $timeZone)->toDateString();
        $name = $local->names()[0] ?? null;

        if ($name === null || BackupName::dateOf($name) !== $today || $local->hasPhotosFor($name)) {
            return;
        }

        $photos = PhotoArchive::fromConfig()->to($local->pathTo(BackupName::photosFor($name)));

        if ($photos > 0) {
            $this->components->info(sprintf(
                'Backed up the recipe photos (%d files) beside %s, which an earlier run could not.',
                $photos,
                $name,
            ));
        }
    }

    private function copy(BackupFolder $local, BackupFolder $copy, int $keep): void
    {
        foreach (BackupRules::toCopy($local->names(), $copy->names(), $keep) as $name) {
            $copy->copyFrom($local, $name);
            $this->components->info($local->hasPhotosFor($name)
                ? "Copied {$name} and its photos to the off-machine folder."
                : "Copied {$name} to the off-machine folder.");
        }
    }

    private function prune(BackupFolder $folder, int $keep): void
    {
        $old = BackupRules::toPrune($folder->names(), $keep);

        if ($old === []) {
            return;
        }

        $folder->delete($old);

        $this->components->info(sprintf(
            'Removed %d old %s from %s, keeping the newest %d.',
            count($old),
            count($old) === 1 ? 'backup' : 'backups',
            $folder->path,
            $keep,
        ));
    }

    /**
     * Tell the missed-backup check, once a day, that today's backup exists here and
     * off the machine. A failed ping is said, and tried again on the next run; it does
     * not make the backup a failure, because the backup is there.
     */
    private function checkIn(BackupFolder $local, ?BackupFolder $copy, CarbonImmutable $now, string $timeZone, int $keep): void
    {
        $url = config('alerts.missed_backup_ping_url');

        if (! CheckIn::isSetUp($url)) {
            $this->whenVerbose('The missed-backup check is not set up (MISSED_BACKUP_PING_URL), so nobody was told.');

            return;
        }

        $names = $local->names();

        if (! BackupRules::checkInOwed($now, $timeZone, $names, $copy?->names(), Cache::get(self::CHECKED_IN_ON))) {
            return;
        }

        try {
            (new CheckIn((string) $url, 'MISSED_BACKUP_PING_URL'))->ping(sprintf(
                'Backed up: %s. %d kept on the machine%s.',
                $names[0],
                min(count($names), $keep),
                $copy === null ? ', none copied off it' : sprintf(', %d off it', count($copy->names())),
            ));
        } catch (Throwable $failure) {
            $this->components->warn($failure->getMessage().' The backup itself is fine; the next run tries again.');

            return;
        }

        Cache::forever(self::CHECKED_IN_ON, CalendarDate::in($now, $timeZone)->toDateString());
        $this->whenVerbose('Told the missed-backup check.');
    }

    private function whenVerbose(string $line): void
    {
        if ($this->output->isVerbose()) {
            $this->components->info($line);
        }
    }
}
