<?php

use App\Enums\Weekday;
use App\Reminders\NextBlocks;
use Carbon\CarbonImmutable;

/*
 * When the next shop and the next prep block are, as moments on the kitchen clock
 * (MM-14). Read from the household's shopping days and prep block, never from a
 * weekday written in code.
 *
 * Unit tests: no framework, no database (AGENTS.md).
 */

/**
 * @param  array<int, array{0: Weekday, 1: string}>  $shops
 */
function theBlocks(
    array $shops = [[Weekday::Sunday, '10:00'], [Weekday::Wednesday, '17:30']],
    Weekday $prepDay = Weekday::Monday,
    string $prepStart = '20:00',
    string $prepEnd = '21:00',
    string $timeZone = 'America/Toronto',
): NextBlocks {
    return new NextBlocks(
        shoppingTimes: array_map(fn (array $shop) => ['weekday' => $shop[0], 'time' => $shop[1]], $shops),
        prepBlock: ['weekday' => $prepDay, 'start' => $prepStart, 'end' => $prepEnd],
        timeZone: $timeZone,
    );
}

function inTheKitchen(string $moment): CarbonImmutable
{
    return CarbonImmutable::parse($moment, 'America/Toronto');
}

it('finds the next shop from the shopping days', function () {
    // Monday 12 January 2026: the next shop is Wednesday at 5:30 pm.
    expect(theBlocks()->nextShop(inTheKitchen('2026-01-12 09:00'))->format('D j M g:i a'))
        ->toBe('Wed 14 Jan 5:30 pm');
});

it('keeps today’s shop until its time, then moves on to the next one', function () {
    $blocks = theBlocks();

    expect($blocks->nextShop(inTheKitchen('2026-01-11 09:59'))->format('D j M g:i a'))->toBe('Sun 11 Jan 10:00 am')
        ->and($blocks->nextShop(inTheKitchen('2026-01-11 10:00'))->format('D j M g:i a'))->toBe('Sun 11 Jan 10:00 am')
        ->and($blocks->nextShop(inTheKitchen('2026-01-11 10:01'))->format('D j M g:i a'))->toBe('Wed 14 Jan 5:30 pm');
});

it('follows the shopping days the household set', function () {
    $blocks = theBlocks(shops: [[Weekday::Tuesday, '08:00'], [Weekday::Friday, '19:00']]);

    expect($blocks->nextShop(inTheKitchen('2026-01-12 09:00'))->format('D j M g:i a'))->toBe('Tue 13 Jan 8:00 am')
        ->and($blocks->nextShop(inTheKitchen('2026-01-13 09:00'))->format('D j M g:i a'))->toBe('Fri 16 Jan 7:00 pm');
});

it('finds a weekly shop a week on, once this week’s has gone', function () {
    $blocks = theBlocks(shops: [[Weekday::Sunday, '10:00']]);

    expect($blocks->nextShop(inTheKitchen('2026-01-11 12:00'))->format('D j M g:i a'))->toBe('Sun 18 Jan 10:00 am');
});

it('reads the kitchen clock, not UTC', function () {
    // 9:00 pm on Saturday in Toronto is already Sunday 02:00 in UTC. The shop is
    // still tomorrow morning, not "today".
    $now = CarbonImmutable::parse('2026-01-11 02:00', 'UTC');

    expect(theBlocks()->nextShop($now)->format('D j M g:i a T'))->toBe('Sun 11 Jan 10:00 am EST');
});

it('says what time a shop on a given date is, or that there is none', function () {
    $blocks = theBlocks();

    expect($blocks->shopOn(aDate('2026-01-14'))?->format('D j M g:i a'))->toBe('Wed 14 Jan 5:30 pm')
        ->and($blocks->shopOn(aDate('2026-01-13')))->toBeNull();
});

it('finds the next prep block, and keeps it while it is under way', function () {
    $blocks = theBlocks();

    [$start, $end] = $blocks->nextPrepBlock(inTheKitchen('2026-01-11 12:00'));
    expect($start->format('D j M g:i a'))->toBe('Mon 12 Jan 8:00 pm')
        ->and($end->format('g:i a'))->toBe('9:00 pm')
        ->and($blocks->isPrepBlockUnderway(inTheKitchen('2026-01-12 19:59')))->toBeFalse()
        ->and($blocks->isPrepBlockUnderway(inTheKitchen('2026-01-12 20:30')))->toBeTrue();

    [$start] = $blocks->nextPrepBlock(inTheKitchen('2026-01-12 20:30'));
    expect($start->format('D j M g:i a'))->toBe('Mon 12 Jan 8:00 pm');

    [$start] = $blocks->nextPrepBlock(inTheKitchen('2026-01-12 21:00'));
    expect($start->format('D j M g:i a'))->toBe('Mon 19 Jan 8:00 pm');
});

it('follows the prep block the household set', function () {
    [$start, $end] = theBlocks(prepDay: Weekday::Saturday, prepStart: '09:30', prepEnd: '11:00')
        ->nextPrepBlock(inTheKitchen('2026-01-12 09:00'));

    expect($start->format('D j M g:i a'))->toBe('Sat 17 Jan 9:30 am')
        ->and($end->format('g:i a'))->toBe('11:00 am');
});

it('words a day relative to today', function () {
    $today = aDate('2026-01-12');

    expect(NextBlocks::dayWords(aDate('2026-01-12'), $today))->toBe('Today')
        ->and(NextBlocks::dayWords(aDate('2026-01-13'), $today))->toBe('Tomorrow')
        ->and(NextBlocks::dayWords(inTheKitchen('2026-01-14 17:30'), $today))->toBe('Wed 14 Jan');
});
