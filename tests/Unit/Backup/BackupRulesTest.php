<?php

use App\Backup\BackupName;
use App\Backup\BackupRules;
use Carbon\CarbonImmutable;

/*
 * The daily backup's rules (MM-10): when one is due, which to keep, which to copy and
 * when to tell the outside check. File names in, decisions out: no folder, no
 * database, no framework (AGENTS.md). The kitchen is in Toronto and the backup time
 * is 3:30 am.
 */

const BACKUP_ZONE = 'America/Toronto';

function kitchenMoment(string $moment): CarbonImmutable
{
    return CarbonImmutable::parse($moment, BACKUP_ZONE);
}

/**
 * Backup names for these kitchen moments, written "Y-m-d H:i:s".
 *
 * @return array<int, string>
 */
function backupsTakenAt(string ...$moments): array
{
    return array_map(fn (string $moment) => BackupName::for(kitchenMoment($moment), BACKUP_ZONE), $moments);
}

/**
 * A week of nightly backups, the 5th to the 11th of January.
 *
 * @return array<int, string>
 */
function aWeekOfBackups(): array
{
    return backupsTakenAt(...array_map(fn (int $day) => sprintf('2026-01-%02d 03:30:00', $day), range(5, 11)));
}

describe('the name', function () {
    it('says when the backup was taken on the kitchen clock, and sorts by it', function () {
        // 08:30 UTC is 3:30 am in Toronto in January.
        $name = BackupName::for(CarbonImmutable::parse('2026-01-11 08:30:00', 'UTC'), BACKUP_ZONE);

        expect($name)->toBe('milly-2026-01-11-033000.sql.gz')
            ->and(BackupName::dateOf($name))->toBe('2026-01-11')
            ->and(BackupName::takenAt($name, BACKUP_ZONE)->utc()->toDateTimeString())->toBe('2026-01-11 08:30:00');
    });

    it('is on the kitchen date, not UTC\'s, late in the evening', function () {
        // 11:30 pm in Toronto is already the 12th in UTC.
        expect(BackupName::for(kitchenMoment('2026-01-11 23:30:00'), BACKUP_ZONE))->toBe('milly-2026-01-11-233000.sql.gz');
    });

    it('recognises only its own files', function () {
        expect(BackupName::newestFirst([
            'milly-2026-01-10-033000.sql.gz',
            'notes.txt',
            '.milly-2026-01-12-033000.sql.gz.partial',
            'milly-2026-01-11-033000.sql.gz',
            'milly-2026-01-11-033000.sql',
            'other-2026-01-12-033000.sql.gz',
        ]))->toBe(['milly-2026-01-11-033000.sql.gz', 'milly-2026-01-10-033000.sql.gz']);
    });
});

describe('when a backup is due', function () {
    it('is due once the backup time has passed and there is none dated today', function () {
        $yesterday = backupsTakenAt('2026-01-10 03:30:00');

        expect(BackupRules::isDue(kitchenMoment('2026-01-11 03:29:00'), BACKUP_ZONE, '03:30', $yesterday))->toBeFalse()
            ->and(BackupRules::isDue(kitchenMoment('2026-01-11 03:30:00'), BACKUP_ZONE, '03:30', $yesterday))->toBeTrue();
    });

    it('makes one a day, however often it is asked', function () {
        $today = backupsTakenAt('2026-01-10 03:30:00', '2026-01-11 03:30:05');

        expect(BackupRules::isDue(kitchenMoment('2026-01-11 03:45:00'), BACKUP_ZONE, '03:30', $today))->toBeFalse()
            ->and(BackupRules::isDue(kitchenMoment('2026-01-11 23:59:00'), BACKUP_ZONE, '03:30', $today))->toBeFalse();
    });

    it('catches up the same day when the machine was off at the backup time', function () {
        expect(BackupRules::isDue(kitchenMoment('2026-01-11 09:12:00'), BACKUP_ZONE, '03:30', backupsTakenAt('2026-01-10 03:30:00')))
            ->toBeTrue();
    });

    it('is due on a folder with no backups at all', function () {
        expect(BackupRules::isDue(kitchenMoment('2026-01-11 12:00:00'), BACKUP_ZONE, '03:30', ['notes.txt']))->toBeTrue();
    });

    it('reads the day on the kitchen clock, not UTC\'s', function () {
        // 9:00 pm in Toronto on the 11th is 02:00 UTC on the 12th. Today's backup (the
        // 11th's) is made, so nothing is due, though UTC has no backup "for the 12th".
        $now = CarbonImmutable::parse('2026-01-12 02:00:00', 'UTC');

        expect(BackupRules::isDue($now, BACKUP_ZONE, '03:30', backupsTakenAt('2026-01-11 03:30:00')))->toBeFalse();
    });

    it('takes the backup time from the setting', function () {
        $yesterday = backupsTakenAt('2026-01-10 22:00:00');

        expect(BackupRules::isDue(kitchenMoment('2026-01-11 21:59:00'), BACKUP_ZONE, '22:00', $yesterday))->toBeFalse()
            ->and(BackupRules::isDue(kitchenMoment('2026-01-11 22:00:00'), BACKUP_ZONE, '22:00', $yesterday))->toBeTrue();
    });
});

describe('what is kept', function () {
    it('keeps the newest N and deletes the rest', function () {
        expect(BackupRules::toPrune(aWeekOfBackups(), 3))->toBe(backupsTakenAt(
            '2026-01-08 03:30:00',
            '2026-01-07 03:30:00',
            '2026-01-06 03:30:00',
            '2026-01-05 03:30:00',
        ));
    });

    it('counts backups, not days, so a long outage does not leave just one', function () {
        // Off for a fortnight: the three before it are still the three after it.
        $before = backupsTakenAt('2025-12-20 03:30:00', '2025-12-21 03:30:00', '2025-12-22 03:30:00');

        expect(BackupRules::toPrune([...$before, ...backupsTakenAt('2026-01-05 09:00:00')], 3))
            ->toBe(backupsTakenAt('2025-12-20 03:30:00'));
    });

    it('never deletes a file that is not a backup', function () {
        expect(BackupRules::toPrune(['notes.txt', 'milly.sql', ...backupsTakenAt('2026-01-11 03:30:00')], 1))->toBe([]);
    });

    it('refuses to keep none, or a number that is not one', function () {
        expect(fn () => BackupRules::toPrune(aWeekOfBackups(), 0))->toThrow(InvalidArgumentException::class, 'BACKUP_KEEP')
            ->and(fn () => BackupRules::keep('seven'))->toThrow(InvalidArgumentException::class, 'whole number, 1 or more')
            ->and(fn () => BackupRules::keep('2.5'))->toThrow(InvalidArgumentException::class)
            ->and(BackupRules::keep('7'))->toBe(7);
    });

    it('refuses a backup time that is not a time', function () {
        expect(fn () => BackupRules::time('3am'))->toThrow(InvalidArgumentException::class, 'BACKUP_AT')
            ->and(BackupRules::time('3:30'))->toBe('03:30');
    });
});

describe('what is copied off the machine', function () {
    it('copies what the other folder lacks, oldest first', function () {
        $local = aWeekOfBackups();
        $copied = array_slice($local, 0, 4); // the 5th to the 8th made it; the NAS slept since

        expect(BackupRules::toCopy($local, $copied, 7))->toBe(backupsTakenAt(
            '2026-01-09 03:30:00',
            '2026-01-10 03:30:00',
            '2026-01-11 03:30:00',
        ));
    });

    it('copies only the ones being kept', function () {
        expect(BackupRules::toCopy(aWeekOfBackups(), [], 2))->toBe(backupsTakenAt('2026-01-10 03:30:00', '2026-01-11 03:30:00'));
    });

    it('copies nothing when the other folder is up to date', function () {
        expect(BackupRules::toCopy(aWeekOfBackups(), aWeekOfBackups(), 7))->toBe([]);
    });
});

describe('when the outside check is told', function () {
    it('is told once today\'s backup exists, once a day', function () {
        $now = kitchenMoment('2026-01-11 03:31:00');

        expect(BackupRules::checkInOwed($now, BACKUP_ZONE, aWeekOfBackups(), null, '2026-01-10'))->toBeTrue()
            ->and(BackupRules::checkInOwed($now, BACKUP_ZONE, aWeekOfBackups(), null, '2026-01-11'))->toBeFalse();
    });

    it('is not told before today\'s backup is made', function () {
        $now = kitchenMoment('2026-01-12 01:00:00');

        expect(BackupRules::checkInOwed($now, BACKUP_ZONE, aWeekOfBackups(), null, '2026-01-11'))->toBeFalse();
    });

    it('waits until today\'s backup is off the machine too, when there is a copy folder', function () {
        $now = kitchenMoment('2026-01-11 03:31:00');
        $local = aWeekOfBackups();
        $copiedUpToYesterday = array_slice($local, 0, 6);

        expect(BackupRules::checkInOwed($now, BACKUP_ZONE, $local, $copiedUpToYesterday, '2026-01-10'))->toBeFalse()
            ->and(BackupRules::checkInOwed($now, BACKUP_ZONE, $local, $local, '2026-01-10'))->toBeTrue();
    });
});

it('names the photos that go with a backup, which are never counted as a backup themselves (MM-35)', function () {
    expect(BackupName::photosFor('milly-2026-01-11-033000.sql.gz'))->toBe('milly-2026-01-11-033000.photos.tar')
        ->and(BackupName::isBackup('milly-2026-01-11-033000.photos.tar'))->toBeFalse()
        ->and(BackupRules::toPrune(['milly-2026-01-11-033000.photos.tar', 'milly-2026-01-11-033000.sql.gz'], 1))->toBe([]);
});

it('refuses to name photos for something that is not a backup', function () {
    BackupName::photosFor('README.txt');
})->throws(InvalidArgumentException::class);
