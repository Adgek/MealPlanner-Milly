<?php

namespace App\Backup;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * What a backup file is called, and what its name says (MM-10).
 *
 * `milly-2026-01-11-033000.sql.gz`: the moment it was taken, on the kitchen clock,
 * so a person choosing one to restore reads the date they mean. The name sorts in
 * the order the backups were taken, which is what retention and "the newest" use.
 *
 * Only files named like this are ever counted, copied or deleted. The backup folder
 * may be a shared one (a NAS, a synced cloud folder), and nothing else in it is ours.
 *
 * A backup may have its photos beside it (MM-35): `milly-2026-01-11-033000.photos.tar`,
 * the same name with another ending. The dump is the backup; the photos go wherever
 * it goes (copied with it, deleted with it), so the rules about retention, copying and
 * check-ins count dumps only, as before.
 */
final class BackupName
{
    private const PATTERN = '/^milly-(\d{4}-\d{2}-\d{2})-(\d{2})(\d{2})(\d{2})\.sql\.gz$/';

    private const PHOTOS_SUFFIX = '.photos.tar';

    /**
     * The name of the photos that go with a backup (MM-35).
     */
    public static function photosFor(string $name): string
    {
        if (! self::isBackup($name)) {
            throw new InvalidArgumentException("{$name} is not the name of a backup, so it has no photos.");
        }

        return substr($name, 0, -strlen('.sql.gz')).self::PHOTOS_SUFFIX;
    }

    /**
     * The name for a backup taken at this moment.
     */
    public static function for(DateTimeInterface $moment, string $timeZone): string
    {
        return 'milly-'.CarbonImmutable::instance($moment)->setTimezone($timeZone)->format('Y-m-d-His').'.sql.gz';
    }

    public static function isBackup(string $name): bool
    {
        return preg_match(self::PATTERN, $name) === 1;
    }

    /**
     * The kitchen date the backup was taken on, as "Y-m-d", or null for a file that
     * is not one of ours.
     */
    public static function dateOf(string $name): ?string
    {
        return preg_match(self::PATTERN, $name, $parts) === 1 ? $parts[1] : null;
    }

    /**
     * When the backup was taken, as a moment in the kitchen's zone.
     */
    public static function takenAt(string $name, string $timeZone): ?CarbonImmutable
    {
        if (preg_match(self::PATTERN, $name, $parts) !== 1) {
            return null;
        }

        return CarbonImmutable::parse("{$parts[1]} {$parts[2]}:{$parts[3]}:{$parts[4]}", $timeZone);
    }

    /**
     * Our backups among these names, the newest first. Anything else is dropped.
     *
     * @param  array<int, string>  $names
     * @return array<int, string>
     */
    public static function newestFirst(array $names): array
    {
        $ours = array_values(array_unique(array_filter($names, self::isBackup(...))));

        rsort($ours, SORT_STRING);

        return $ours;
    }
}
