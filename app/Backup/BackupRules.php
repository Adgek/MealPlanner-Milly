<?php

namespace App\Backup;

use App\Planning\CalendarDate;
use App\Settings\TimeOfDay;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * When to back up, what to keep, what to copy and when to tell the outside check
 * (MM-10). Plain values only: file names, the time, the zone. Nothing here reads a
 * folder or the database, so each rule is unit-tested on its own (AGENTS.md).
 *
 * The rules, in words:
 *
 *   - **One backup a day, late rather than never.** A backup is due once the kitchen
 *     clock has passed the backup time and there is no backup dated today. A machine
 *     that was off at 3:30 am backs up when it is next up, the same day.
 *   - **Keep the newest N**, in each folder. A count, not an age: a machine that was
 *     off for a fortnight comes back to N backups, not to one.
 *   - **Copy what the other folder is missing**, among the ones kept. A copy that
 *     failed last night (the NAS was asleep) is made on the next run.
 *   - **Check in once a day**, when today's backup exists here and, if there is a
 *     copy folder, there too. So the outside check hears only about a backup that
 *     exists off the machine as well, which is the one that matters when the disk
 *     dies.
 */
final class BackupRules
{
    /**
     * Is today's backup still to be made?
     *
     * @param  array<int, string>  $names  the backup folder's file names
     */
    public static function isDue(DateTimeInterface $now, string $timeZone, string $backupAt, array $names): bool
    {
        $today = CalendarDate::in($now, $timeZone)->toDateString();
        $time = self::time($backupAt);

        if (CarbonImmutable::instance($now)->lessThan(CarbonImmutable::parse("{$today} {$time}", $timeZone))) {
            return false;
        }

        return ! self::hasBackupDated($names, $today);
    }

    /**
     * The backups to delete: every one but the newest $keep. Files that are not
     * backups are never named.
     *
     * @param  array<int, string>  $names
     * @return array<int, string>
     */
    public static function toPrune(array $names, int $keep): array
    {
        return array_slice(BackupName::newestFirst($names), self::keep($keep));
    }

    /**
     * The backups to copy to the other folder: the ones being kept that it lacks,
     * oldest first, so an interrupted run leaves the gap at the newest end.
     *
     * @param  array<int, string>  $local
     * @param  array<int, string>  $copied
     * @return array<int, string>
     */
    public static function toCopy(array $local, array $copied, int $keep): array
    {
        $kept = array_slice(BackupName::newestFirst($local), 0, self::keep($keep));

        return array_reverse(array_values(array_diff($kept, $copied)));
    }

    /**
     * Is the outside check owed today's ping?
     *
     * @param  array<int, string>  $local
     * @param  array<int, string>|null  $copied  null when there is no copy folder
     * @param  string|null  $lastCheckIn  the kitchen date of the last ping, "Y-m-d"
     */
    public static function checkInOwed(
        DateTimeInterface $now,
        string $timeZone,
        array $local,
        ?array $copied,
        ?string $lastCheckIn,
    ): bool {
        $today = CalendarDate::in($now, $timeZone)->toDateString();

        if ($lastCheckIn === $today) {
            return false;
        }

        $todays = array_values(array_filter(
            BackupName::newestFirst($local),
            fn (string $name): bool => BackupName::dateOf($name) === $today,
        ));

        if ($todays === []) {
            return false;
        }

        return $copied === null || array_intersect($todays, $copied) !== [];
    }

    /**
     * The number to keep, refused when it would keep nothing.
     */
    public static function keep(int|string|null $keep): int
    {
        if (! is_numeric($keep) || (int) $keep < 1 || (string) (int) $keep !== trim((string) $keep)) {
            throw new InvalidArgumentException(sprintf(
                'BACKUP_KEEP in .env is "%s". It is how many backups to keep, so it has to be a whole number, 1 or more.',
                (string) $keep,
            ));
        }

        return (int) $keep;
    }

    /**
     * The backup time as HH:MM, refused when it is not a time.
     */
    public static function time(?string $backupAt): string
    {
        $time = TimeOfDay::normalize($backupAt);

        if ($time === null) {
            throw new InvalidArgumentException(sprintf(
                'BACKUP_AT in .env is "%s". It is the time of the daily backup on the kitchen clock, written HH:MM, like 03:30.',
                (string) $backupAt,
            ));
        }

        return $time;
    }

    /**
     * @param  array<int, string>  $names
     */
    private static function hasBackupDated(array $names, string $date): bool
    {
        foreach ($names as $name) {
            if (BackupName::dateOf($name) === $date) {
                return true;
            }
        }

        return false;
    }
}
