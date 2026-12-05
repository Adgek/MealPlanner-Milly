<?php

namespace App\Backup;

use App\Backup\Exceptions\BackupFailed;

/**
 * A folder of backups: the one on this machine, or the copy that leaves it (MM-10).
 *
 * The only thing that touches the files. It lists, copies and deletes only what
 * BackupName recognises, so the folder can be shared with anything else.
 */
final class BackupFolder
{
    /**
     * The file that says "this really is the off-machine folder" (MM-10 review).
     *
     * A NAS share or USB disk that is not mounted leaves its mount point behind as an
     * ordinary empty folder on this machine, and Docker makes one if it is missing.
     * Copying there would put the "off-machine" copy on the same disk, and the outside
     * check would be told it was safe. So nothing is copied to a folder, nor any
     * check-in sent, unless the household has put this file in it, on the real disk.
     */
    public const MARKER = '.milly-backup-target';

    public function __construct(
        public readonly string $path,
        private readonly string $label,
    ) {}

    /**
     * Refuse to go on when the folder is missing or cannot be written to.
     *
     * @throws BackupFailed
     */
    public function assertWritable(): void
    {
        if (! is_dir($this->path) && ! @mkdir($this->path, 0775, true)) {
            throw new BackupFailed("The {$this->label} ({$this->path}) does not exist and could not be made. {$this->hint()}");
        }

        if (! is_writable($this->path)) {
            throw new BackupFailed("The {$this->label} ({$this->path}) cannot be written to. {$this->hint()}");
        }
    }

    /**
     * Refuse to copy anything into the off-machine folder unless it is there, is the
     * real one (it holds the marker), and can be written to. Never makes the folder.
     *
     * @throws BackupFailed
     */
    public function assertReadyForCopies(): void
    {
        $problem = $this->problem(requireMarker: true);

        if ($problem !== null) {
            throw new BackupFailed($problem);
        }
    }

    /**
     * What is wrong with this folder, as a sentence, or null. Reads only: nothing is
     * made or written, so `milly:doctor` can ask.
     */
    public function problem(bool $requireMarker = false): ?string
    {
        if (! is_dir($this->path)) {
            return "The {$this->label} ({$this->path}) is not there. {$this->hint()}";
        }

        if ($requireMarker && ! is_file($this->pathTo(self::MARKER))) {
            return "The {$this->label} ({$this->path}) has no ".self::MARKER.' file, so it may be an empty mount point on this machine rather than the disk, share or synced folder itself. '
                .'Once it is mounted, create the file there (an empty one will do), and nothing is copied until then.';
        }

        if (! is_writable($this->path)) {
            return "The {$this->label} ({$this->path}) cannot be written to. {$this->hint()}";
        }

        return null;
    }

    /**
     * The backups in it, newest first.
     *
     * @return array<int, string>
     */
    public function names(): array
    {
        $entries = is_dir($this->path) ? (scandir($this->path) ?: []) : [];

        return BackupName::newestFirst($entries);
    }

    public function pathTo(string $name): string
    {
        return rtrim($this->path, '/').'/'.$name;
    }

    /**
     * Copy a backup in from another folder, whole or not at all.
     *
     * @throws BackupFailed
     */
    public function copyFrom(self $source, string $name): void
    {
        $partial = $this->pathTo('.'.$name.'.'.bin2hex(random_bytes(4)).'.partial');

        try {
            $copied = @copy($source->pathTo($name), $partial)
                && @filesize($partial) === @filesize($source->pathTo($name));

            if ($copied) {
                GzipFile::flushToDisk($partial);
            }

            if (! $copied || ! @rename($partial, $this->pathTo($name))) {
                throw new BackupFailed("{$name} could not be copied to the {$this->label} ({$this->path}). {$this->hint()}");
            }
        } finally {
            @unlink($partial);
        }
    }

    /**
     * Delete these backups. Anything that is not a backup is left alone.
     *
     * @param  array<int, string>  $names
     */
    public function delete(array $names): void
    {
        foreach ($names as $name) {
            if (BackupName::isBackup($name)) {
                @unlink($this->pathTo($name));
            }
        }
    }

    public function sizeOf(string $name): int
    {
        return (int) @filesize($this->pathTo($name));
    }

    private function hint(): string
    {
        return $this->label === 'off-machine folder'
            ? 'Is the disk, share or synced folder that BACKUP_COPY_DIR in .env names mounted?'
            : 'Check BACKUP_DIR in .env, and that the disk is not full.';
    }
}
