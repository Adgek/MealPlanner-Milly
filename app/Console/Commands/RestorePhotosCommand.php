<?php

namespace App\Console\Commands;

use App\Backup\BackupFolder;
use App\Backup\BackupName;
use App\Backup\PhotoArchive;
use Illuminate\Console\Command;
use Throwable;

/**
 * Put a backup's recipe photos back (MM-35).
 *
 *   php artisan milly:restore-photos milly-2026-01-11-033000.sql.gz
 *
 * `make restore` runs it before it replaces the database, so a restored household
 * gets its pictures back. It only ever adds the files that are missing, never
 * deletes or overwrites one (PhotoArchive::restoreFrom()), so it is safe on its
 * own too: after a lost or emptied photo folder, with the database left as it is.
 */
class RestorePhotosCommand extends Command
{
    protected $signature = 'milly:restore-photos {backup : The backup\'s name, milly-YYYY-MM-DD-HHMMSS.sql.gz}';

    protected $description = 'Put the recipe photos from a backup back in the photo folder (only adds missing files)';

    public function handle(): int
    {
        $name = basename((string) $this->argument('backup'));

        if (! BackupName::isBackup($name)) {
            $this->components->error("{$name} is not the name of a backup. Name one like milly-2026-01-11-033000.sql.gz.");

            return self::FAILURE;
        }

        $folder = new BackupFolder((string) config('backup.path'), 'backup folder');

        if (! $folder->hasPhotosFor($name)) {
            $this->components->warn(sprintf(
                '%s has no photos beside it (%s): no recipe had a photo when it was taken, or it was made before photos were backed up. No photos were put back.',
                $name,
                BackupName::photosFor($name),
            ));

            return self::SUCCESS;
        }

        try {
            $result = PhotoArchive::fromConfig()->restoreFrom($folder->pathTo(BackupName::photosFor($name)));
        } catch (Throwable $failure) {
            $this->components->error($failure->getMessage().' The photos already here are untouched.');

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Put back %d photo %s from %s; %d %s already here.',
            $result['added'],
            $result['added'] === 1 ? 'file' : 'files',
            BackupName::photosFor($name),
            $result['present'],
            $result['present'] === 1 ? 'was' : 'were',
        ));

        return self::SUCCESS;
    }
}
