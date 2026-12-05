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
        $partial = $this->pathTo('.'.$name.'.partial');

        try {
            if (! @copy($source->pathTo($name), $partial) || ! @rename($partial, $this->pathTo($name))) {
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
            ? 'Is the disk, share or synced folder that BACKUP_COPY_DIR in .env names there and mounted?'
            : 'Check BACKUP_DIR in .env, and that the disk is not full.';
    }
}
