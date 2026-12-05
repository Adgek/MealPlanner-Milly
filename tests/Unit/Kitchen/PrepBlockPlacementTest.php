<?php

use App\Enums\ProjectDueReason;
use App\Enums\Weekday;
use App\Kitchen\PrepBlockPlacement;
use App\Kitchen\ProjectCadence;

/*
 * Placing a due kitchen project on a prep block (MM-12), and which shop buys for it.
 *
 * The prep block is one weekday in Settings (MM-4); a project goes on the first
 * prep block on or after the day it comes due. The block belongs to the shopping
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

it('puts a project on the first prep block on or after the day it comes due', function () {
    $placement = thePrepBlock();
    $today = aDate('2026-01-08'); // a Thursday

    // Due Saturday 10th: Monday 12th is the first block after it.
    expect($placement->blockFor(new ProjectCadence(aDate('2026-01-03'), 7), $today)->toDateString())->toBe('2026-01-12')
        // Due on Monday 12th itself: that block.
        ->and($placement->blockFor(new ProjectCadence(aDate('2026-01-05'), 7), $today)->toDateString())->toBe('2026-01-12')
        // Due Tuesday 13th: it has missed Monday's, so the one a week on.
        ->and($placement->blockFor(new ProjectCadence(aDate('2026-01-06'), 7), $today)->toDateString())->toBe('2026-01-19');
});

it('puts an overdue or never-done project on the next prep block from today, not one gone by', function () {
    $placement = thePrepBlock();
    $today = aDate('2026-01-13'); // the day after a prep block

    expect($placement->blockFor(new ProjectCadence(null, 7), $today)->toDateString())->toBe('2026-01-19')
        ->and($placement->blockFor(new ProjectCadence(aDate('2025-11-01'), 7), $today)->toDateString())->toBe('2026-01-19')
        // On the prep day itself, today's block is still the next one.
        ->and($placement->blockFor(new ProjectCadence(null, 7), aDate('2026-01-12'))->toDateString())->toBe('2026-01-12');
});

it('pulls a project forward to the next prep block when its stash is low', function () {
    $placement = thePrepBlock();
    $notDueTillFebruary = new ProjectCadence(aDate('2026-01-10'), 30);
    $butLow = new ProjectCadence(aDate('2026-01-10'), 30, stashLow: true);

    expect($placement->blockFor($notDueTillFebruary, aDate('2026-01-13'))->toDateString())->toBe('2026-02-09')
        ->and($placement->blockFor($butLow, aDate('2026-01-13'))->toDateString())->toBe('2026-01-19');
});

it('chooses the projects that go on a window’s prep block, and says why', function () {
    $window = aShoppingCalendar()->windowFor(aDate('2026-01-11')); // prep block Mon 12

    $chosen = thePrepBlock()->dueIn($window, [
        'soup' => new ProjectCadence(aDate('2025-12-22'), 21),        // due Mon 12
        'hummus' => new ProjectCadence(null, 14),                     // never done
        'stock' => new ProjectCadence(aDate('2026-01-07'), 7),        // due Wed 14: next week's block
        'sauce' => new ProjectCadence(aDate('2026-01-07'), 30, true), // low stash
    ]);

    expect($chosen)->toBe([
        'soup' => ProjectDueReason::Due,
        'hummus' => ProjectDueReason::NeverDone,
        'sauce' => ProjectDueReason::StashLow,
    ]);
});

it('places nothing on a window with no prep block in it', function () {
    $window = aShoppingCalendar()->windowFor(aDate('2026-01-14')); // Thu–Sun

    expect(thePrepBlock()->dueIn($window, ['hummus' => new ProjectCadence(null, 14)]))->toBe([]);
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
        ->and(thePrepBlock(Weekday::Thursday)->blockFor(new ProjectCadence(null, 7), aDate('2026-01-16'))->toDateString())
        ->toBe('2026-01-22');
});
