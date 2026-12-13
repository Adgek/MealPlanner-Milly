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

            // A photo replaced or removed while tar runs is skipped rather than
            // failing the backup; the listing below is compared with what is left.
            $made = Process::timeout($this->timeout)->run(['tar', '--ignore-failed-read', '-cf', $partial, '-C', $this->photosPath, '-T', $list]);

            if (! $made->successful()) {
                throw new BackupFailed('The photos could not be backed up: '.(trim($made->errorOutput()) ?: 'tar gave no reason.'));
            }

            $stillThere = array_values(array_filter($photos, fn (string $name): bool => is_file($this->photosPath.'/'.$name)));

            if ($this->listed($partial) !== $stillThere) {
                throw new BackupFailed('The photo backup did not read back whole after it was written, so it was not kept. Is the disk full?');
            }

            GzipFile::flushToDisk($partial);

            if (! rename($partial, $path)) {
                throw new BackupFailed("The photo backup was written but could not be moved into place at {$path}.");
            }

            return count($stillThere);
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
            // Owned by whoever runs this, with ordinary permissions: never what the
            // archive says, which matters when it runs as root.
            $unpacked = Process::timeout($this->timeout)->run(['tar', '--no-same-owner', '--no-same-permissions', '-xf', $tar, '-C', $scratch]);

            if (! $unpacked->successful()) {
                throw new BackupFailed('The photo backup could not be unpacked: '.(trim($unpacked->errorOutput()) ?: 'tar gave no reason.'));
            }

            $added = 0;
            $present = 0;

            // Only photo files, from the top of the archive, and only real JPEG files:
            // a link or a folder named like a photo (a tampered archive on a shared
            // NAS) is ignored, so /photos can never serve anything else.
            foreach (array_filter(scandir($scratch) ?: [], PhotoStore::isPhotoFile(...)) as $name) {
                $source = $scratch.'/'.$name;
                $target = rtrim($this->photosPath, '/').'/'.$name;

                if (is_link($source) || ! is_file($source) || ! self::looksLikeJpeg($source)) {
                    continue;
                }

                if (is_file($target)) {
                    $present++;

                    continue;
                }

                if (! @rename($source, $target)) {
                    throw new BackupFailed("{$name} could not be put back in the photo folder ({$this->photosPath}).");
                }

                $this->ownLikeTheFolderAbove($target);
                $added++;
            }

            $this->ownLikeTheFolderAbove($this->photosPath);

            return ['added' => $added, 'present' => $present];
        } finally {
            Process::run(['rm', '-rf', $scratch]);
        }
    }

    private static function looksLikeJpeg(string $path): bool
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        $start = (string) fread($handle, 3);
        fclose($handle);

        return $start === "\xFF\xD8\xFF";
    }

    /**
     * Run as root (`docker compose exec app`), a restored file or a re-made photo
     * folder would belong to root, and the web server could not add photos there
     * on a Linux host. Hand them to whoever owns storage/app. Best effort: as the
     * web server's own user there is nothing to change.
     */
    private function ownLikeTheFolderAbove(string $path): void
    {
        $owner = @fileowner(dirname($this->photosPath));
        $group = @filegroup(dirname($this->photosPath));

        if ($owner !== false && @fileowner($path) !== $owner) {
            @chown($path, $owner);
        }

        if ($group !== false && @filegroup($path) !== $group) {
            @chgrp($path, $group);
        }

        @chmod($path, is_dir($path) ? 0775 : 0644);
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
