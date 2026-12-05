<?php

use App\Enums\Weekday;
use App\Kitchen\PrepBlockPlacement;

/*
 * Where a prep block falls (MM-12), and which shop buys for it. Which projects go
 * on it is BlockPlacementsTest.
 *
 * The prep block is one weekday in Settings (MM-4). The block belongs to the shopping
 * window whose nights include its date, exactly as a dinner on that date would,
 * so its ingredients go on that window's list.
 *
 * With the starting settings (shops Sunday and Wednesday, prep Monday) the Sunday
 * shop buys Mon–Wed and so buys for Monday's prep block.
 *
 * Unit tests: no framework, no database (AGENTS.md).
 */

function thePrepBlock(Weekday $day = Weekday::Monday): PrepBlockPlacement
{
    return new PrepBlockPlacement($day);
}

it('finds the prep block inside a window', function () {
    $calendar = aShoppingCalendar();

    // Sun 11 Jan buys Mon 12 – Wed 14, which holds Monday's prep block.
    expect(thePrepBlock()->prepDateIn($calendar->windowFor(aDate('2026-01-11')))?->toDateString())
        ->toBe('2026-01-12')
        // Wed 14 buys Thu 15 – Sun 18: no Monday, so no prep block.
        ->and(thePrepBlock()->prepDateIn($calendar->windowFor(aDate('2026-01-14'))))->toBeNull();
});

it('buys for a prep block on a shopping day with the shop before, like that night’s dinner', function () {
    $calendar = aShoppingCalendar();

    // Prep on Wednesday, which is also a shopping day: Wednesday's dinner is bought
    // on Sunday (the time of the shop is not part of a window, MM-6), so the
    // block's ingredients are too.
    expect($calendar->windowCovering(aDate('2026-01-14'))->shoppingDate->toDateString())->toBe('2026-01-11')
        ->and(thePrepBlock(Weekday::Wednesday)->prepDateIn($calendar->windowFor(aDate('2026-01-11')))?->toDateString())
        ->toBe('2026-01-14')
        ->and(thePrepBlock(Weekday::Wednesday)->prepDateIn($calendar->windowFor(aDate('2026-01-14'))))->toBeNull();

    // Prep on Sunday is the last night of the Wednesday shop's window.
    expect(thePrepBlock(Weekday::Sunday)->prepDateIn($calendar->windowFor(aDate('2026-01-14')))?->toDateString())
        ->toBe('2026-01-18');
});

it('follows the prep day the household set, with no weekday in the rule', function () {
    $calendar = aShoppingCalendar(Weekday::Tuesday, Weekday::Friday);

    // Tue 13 buys Wed 14 – Fri 16; a Thursday prep block is in it.
    expect(thePrepBlock(Weekday::Thursday)->prepDateIn($calendar->windowFor(aDate('2026-01-13')))?->toDateString())
        ->toBe('2026-01-15')
        ->and(thePrepBlock(Weekday::Thursday)->nextBlockOnOrAfter(aDate('2026-01-16'))->toDateString())
        ->toBe('2026-01-22');
});

it('finds the next prep block on or after a day, for a window that holds none', function () {
    // The Wednesday shop's window starts Thu 15; the next Monday is the 19th.
    expect(thePrepBlock()->nextBlockOnOrAfter(aDate('2026-01-15'))->toDateString())->toBe('2026-01-19')
        ->and(thePrepBlock()->nextBlockOnOrAfter(aDate('2026-01-12'))->toDateString())->toBe('2026-01-12');
});
