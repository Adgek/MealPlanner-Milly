<?php

namespace App\Backup;

use App\Backup\Exceptions\BackupFailed;
use App\Photos\PhotoStore;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * The recipe photos, as one tar file beside the database dump (MM-35).
 *
 * `milly-2026-01-11-033000.photos.tar` goes with `milly-2026-01-11-033000.sql.gz`:
 * the same moment, so the database and its pictures are restored together, and it
 * is kept, copied off the machine and deleted with its dump (BackupFolder). Plain
 * tar, not gzipped: JPEGs do not get smaller.
 *
 * Only photo files are archived (PhotoStore::FILE_PATTERN), the way only backup
 * files are ever touched in the backup folder. Whole or nothing, like the dump: it
 * is written under a temporary name, listed back and compared with what went in,
 * flushed to disk, and only then renamed into place. With no photos there is no
 * file, so the backups of a household that never added one look as they did.
 *
 * Restored by `milly:restore-photos` (which only ever adds files) and checked by
 * `make restore-check`, which unpacks it beside the restored database.
 */
final class PhotoArchive
{
    public function __construct(
        private readonly string $photosPath,
        private readonly int $timeout = 600,
    ) {}

    public static function fromConfig(): self
    {
        return new self(PhotoStore::path(), (int) config('backup.timeout', 600));
    }

    /**
     * The photo files there are now, sorted.
     *
     * @return array<int, string>
     */
    public function photos(): array
    {
        $entries = is_dir($this->photosPath) ? (scandir($this->photosPath) ?: []) : [];
        $photos = array_values(array_filter($entries, PhotoStore::isPhotoFile(...)));
        sort($photos);

        return $photos;
    }

    /**
     * Archive the photos to this path. Returns how many files went in; 0 means
     * there were none, and nothing was written.
     *
     * @throws BackupFailed with a sentence, leaving nothing behind at $path
     */
    public function to(string $path): int
    {
        $photos = $this->photos();

        if ($photos === []) {
            return 0;
        }

        if (file_exists($path)) {
            throw new BackupFailed("A photo backup called {$path} is already there, so nothing was written. Wait a second and run it again.");
        }

        $list = (string) tempnam(sys_get_temp_dir(), 'milly-photos-');
        $partial = dirname($path).'/.'.basename($path).'.'.bin2hex(random_bytes(4)).'.partial';

        try {
            file_put_contents($list, implode("\n", $photos)."\n");

            $made = Process::timeout($this->timeout)->run(['tar', '-cf', $partial, '-C', $this->photosPath, '-T', $list]);

            if (! $made->successful()) {
                throw new BackupFailed('The photos could not be backed up: '.(trim($made->errorOutput()) ?: 'tar gave no reason.'));
            }

            if ($this->listed($partial) !== $photos) {
                throw new BackupFailed('The photo backup did not read back whole after it was written, so it was not kept. Is the disk full?');
            }

            GzipFile::flushToDisk($partial);

            if (! rename($partial, $path)) {
                throw new BackupFailed("The photo backup was written but could not be moved into place at {$path}.");
            }

            return count($photos);
        } catch (BackupFailed $failed) {
            throw $failed;
        } catch (Throwable $failure) {
            throw new BackupFailed('The photos could not be backed up: '.$failure->getMessage(), previous: $failure);
        } finally {
            @unlink($list);
            @unlink($partial);
        }
    }

    /**
     * Put a photo backup's files back, adding only the ones that are missing.
     *
     * Nothing is ever deleted or overwritten: a photo file never changes under its
     * name, so one already here is the same picture, and a photo the restored
     * database no longer names is only an unused file. That makes it safe to run
     * before, after or without the database restore, and twice.
     *
     * @return array{added: int, present: int}
     *
     * @throws BackupFailed
     */
    public function restoreFrom(string $tar): array
    {
        if (! is_file($tar)) {
            throw new BackupFailed("There is no photo backup at {$tar}.");
        }

        if (! is_dir($this->photosPath) && ! @mkdir($this->photosPath, 0775, true)) {
            throw new BackupFailed("The photo folder ({$this->photosPath}) does not exist and could not be made.");
        }

        // Unpacked beside the photo folder, on the same disk, so each file is
        // moved in with a rename rather than copied.
        $scratch = dirname($this->photosPath).'/.photos-restore-'.bin2hex(random_bytes(4));
        mkdir($scratch, 0775, true);

        try {
            $unpacked = Process::timeout($this->timeout)->run(['tar', '-xf', $tar, '-C', $scratch]);

            if (! $unpacked->successful()) {
                throw new BackupFailed('The photo backup could not be unpacked: '.(trim($unpacked->errorOutput()) ?: 'tar gave no reason.'));
            }

            $added = 0;
            $present = 0;

            // Only photo files, from the top of the archive: anything else in it is ignored.
            foreach (array_filter(scandir($scratch) ?: [], PhotoStore::isPhotoFile(...)) as $name) {
                $target = rtrim($this->photosPath, '/').'/'.$name;

                if (is_file($target)) {
                    $present++;

                    continue;
                }

                if (! @rename($scratch.'/'.$name, $target)) {
                    throw new BackupFailed("{$name} could not be put back in the photo folder ({$this->photosPath}).");
                }

                $added++;
            }

            return ['added' => $added, 'present' => $present];
        } finally {
            Process::run(['rm', '-rf', $scratch]);
        }
    }

    /**
     * The files a tar holds, sorted, or null when it cannot be read.
     *
     * @return array<int, string>|null
     */
    public function listed(string $tar): ?array
    {
        $listing = Process::timeout($this->timeout)->run(['tar', '-tf', $tar]);

        if (! $listing->successful()) {
            return null;
        }

        $names = array_values(array_filter(array_map('trim', explode("\n", $listing->output())), fn (string $name): bool => $name !== ''));
        sort($names);

        return $names;
    }
}
