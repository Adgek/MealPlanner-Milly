<?php

use App\Alerts\PostCheckIn;
use App\Enums\Weekday;
use Carbon\CarbonImmutable;

/*
 * The missed-post alert's rules (MM-10): which shops the outside check is told about,
 * and the schedule it is given. Plain values, no database, no framework (AGENTS.md).
 */

/**
 * @return array<int, array{weekday: Weekday, time: string}>
 */
function checkInShops(array $shops = ['sunday' => '10:00', 'wednesday' => '17:30']): array
{
    return array_map(
        fn (string $day, string $time) => ['weekday' => Weekday::from($day), 'time' => $time],
        array_keys($shops),
        array_values($shops),
    );
}

/**
 * @return array<int, string>
 */
function owedShops(array $due, array $records): array
{
    return array_map(
        fn (CarbonImmutable $shop) => $shop->toDateString(),
        PostCheckIn::owed(array_map(fn (string $date) => CarbonImmutable::parse($date), $due), $records),
    );
}

describe('which shops are owed a ping', function () {
    it('pings for a due shop Slack has confirmed', function () {
        expect(owedShops(['2026-01-11'], ['2026-01-11' => ['posted' => true, 'checkedIn' => false]]))
            ->toBe(['2026-01-11']);
    });

    it('pings once: a shop already checked in is not owed again', function () {
        expect(owedShops(['2026-01-11'], ['2026-01-11' => ['posted' => true, 'checkedIn' => true]]))
            ->toBe([]);
    });

    it('never vouches for a post Slack has not confirmed, claimed or not', function () {
        expect(owedShops(['2026-01-11'], ['2026-01-11' => ['posted' => false, 'checkedIn' => false]]))->toBe([])
            ->and(owedShops(['2026-01-11'], []))->toBe([]);
    });

    it('only pings for shops that are due, so a post sent early by hand waits for its evening', function () {
        // The shop on the 14th was posted on Monday with --now. On Saturday evening only
        // the 11th is due; the 14th is pinged on Tuesday evening, when the check expects it.
        $records = [
            '2026-01-11' => ['posted' => true, 'checkedIn' => false],
            '2026-01-14' => ['posted' => true, 'checkedIn' => false],
        ];

        expect(owedShops(['2026-01-11'], $records))->toBe(['2026-01-11'])
            ->and(owedShops(['2026-01-14'], $records))->toBe(['2026-01-14']);
    });

    it('pings for each of two shops due at once', function () {
        $records = [
            '2026-01-12' => ['posted' => true, 'checkedIn' => false],
            '2026-01-13' => ['posted' => true, 'checkedIn' => false],
        ];

        expect(owedShops(['2026-01-12', '2026-01-13'], $records))->toBe(['2026-01-12', '2026-01-13']);
    });
});

describe('the schedule the check is given', function () {
    it('expects a ping at the post time on the evening before each shop', function () {
        // Sunday and Wednesday shops: posts on Saturday (6) and Tuesday (2), at 7:00 pm.
        expect(PostCheckIn::cron(checkInShops(), '19:00'))->toBe('0 19 * * 2,6')
            ->and(PostCheckIn::describe(checkInShops(), '19:00'))->toBe('7:00 pm on Tuesday and Saturday');
    });

    it('follows the settings when the shopping days or the post time change', function () {
        $shops = checkInShops(['tuesday' => '18:00', 'friday' => '09:00']);

        expect(PostCheckIn::cron($shops, '20:15'))->toBe('15 20 * * 1,4')
            ->and(PostCheckIn::describe($shops, '20:15'))->toBe('8:15 pm on Monday and Thursday');
    });

    it('wraps a Monday shop round to Sunday, which cron calls 0', function () {
        $shops = checkInShops(['monday' => '10:00', 'thursday' => '10:00', 'saturday' => '10:00']);

        expect(PostCheckIn::cron($shops, '07:05'))->toBe('5 7 * * 0,3,5')
            ->and(PostCheckIn::describe($shops, '07:05'))->toBe('7:05 am on Wednesday, Friday and Sunday');
    });

    it('names a day once, however the shops are listed', function () {
        expect(PostCheckIn::cron(checkInShops(['sunday' => '10:00']), '19:00'))->toBe('0 19 * * 6')
            ->and(PostCheckIn::describe(checkInShops(['sunday' => '10:00']), '19:00'))->toBe('7:00 pm on Saturday');
    });

    it('refuses a schedule with no shops or no time, rather than one that never fires', function () {
        expect(fn () => PostCheckIn::cron([], '19:00'))->toThrow(InvalidArgumentException::class, 'no shopping days')
            ->and(fn () => PostCheckIn::cron(checkInShops(), '7pm'))->toThrow(InvalidArgumentException::class, '"7pm" is not a time');
    });
});
