<?php

use App\Enums\ProjectDueReason;
use App\Kitchen\ProjectCadence;

/*
 * When a kitchen project is due (MM-12): every X days from the last time it was
 * done, at once if it has never been done, and sooner when the freezer meal it
 * restocks has run low.
 *
 * Unit tests: no framework, no database (AGENTS.md).
 */

it('is due every X days from the day it was last done', function () {
    $soup = new ProjectCadence(lastDoneOn: aDate('2026-01-05'), everyDays: 7);

    expect($soup->dueOn()->toDateString())->toBe('2026-01-12')
        ->and($soup->isDueBy(aDate('2026-01-11')))->toBeFalse()
        ->and($soup->isDueBy(aDate('2026-01-12')))->toBeTrue()
        ->and($soup->isDueBy(aDate('2026-01-19')))->toBeTrue();
});

it('says why it is due: on the calendar', function () {
    $soup = new ProjectCadence(lastDoneOn: aDate('2025-12-22'), everyDays: 21);

    expect($soup->reasonBy(aDate('2026-01-12')))->toBe(ProjectDueReason::Due)
        ->and($soup->reasonBy(aDate('2026-01-11')))->toBeNull();
});

it('is due straight away when it has never been done', function () {
    $hummus = new ProjectCadence(lastDoneOn: null, everyDays: 14);

    expect($hummus->dueOn())->toBeNull()
        ->and($hummus->isDueBy(aDate('2026-01-12')))->toBeTrue()
        ->and($hummus->reasonBy(aDate('2026-01-12')))->toBe(ProjectDueReason::NeverDone);
});

it('comes due sooner when the stash it restocks is running low', function () {
    // Done a week ago, every three weeks: not due for a fortnight on the calendar.
    $soup = new ProjectCadence(lastDoneOn: aDate('2026-01-05'), everyDays: 21, stashLow: true);

    expect($soup->dueOn()->toDateString())->toBe('2026-01-26')
        ->and($soup->isDueBy(aDate('2026-01-12')))->toBeTrue()
        ->and($soup->reasonBy(aDate('2026-01-12')))->toBe(ProjectDueReason::StashLow);
});

it('names the calendar before the stash when both would make it due', function () {
    $soup = new ProjectCadence(lastDoneOn: aDate('2025-12-01'), everyDays: 21, stashLow: true);
    $never = new ProjectCadence(lastDoneOn: null, everyDays: 21, stashLow: true);

    expect($soup->reasonBy(aDate('2026-01-12')))->toBe(ProjectDueReason::Due)
        ->and($never->reasonBy(aDate('2026-01-12')))->toBe(ProjectDueReason::NeverDone);
});

it('counts calendar days, so a clock change cannot move the due date', function () {
    // Toronto springs forward on Sun 8 Mar 2026; a 7-day cadence still lands on the 9th.
    $stock = new ProjectCadence(lastDoneOn: aDate('2026-03-02'), everyDays: 7);

    expect($stock->dueOn()->toDateString())->toBe('2026-03-09')
        ->and($stock->isDueBy(aDate('2026-03-09')))->toBeTrue();
});
