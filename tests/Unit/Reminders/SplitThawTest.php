<?php

use App\Planning\RawSplit;
use App\Planning\RawSplitPairing;
use App\Reminders\AheadOfDinner;
use App\Reminders\AheadTask;
use App\Reminders\DueAhead;
use App\Reminders\PrepReminders;

/*
 * The frozen half of a raw split comes out of the freezer the night before (MM-27,
 * from MM-13's "Known and accepted").
 *
 * MM-11's note on the second night says "Thaw it the night before", but only that
 * night's own dinner reminder said it — by then too late. PrepReminders now turns
 * every half that has to be frozen into a thaw task, and AheadOfDinner places it like
 * any other: the tablet's "Prep tomorrow" and Slack's prep reminder say it in time.
 *
 * Unit tests: no database (AGENTS.md). Sunday 11 January 2026 is the shop; ground
 * beef keeps two days raw, so a Wednesday second half is frozen.
 */

/**
 * @return array<int, RawSplit>
 */
function beefSplitOn(string $shop, string $first, string $second, int $fridgeLifeDays = 2): array
{
    return RawSplitPairing::pairs([
        onNight($first, aRecipe(1, name: 'Beef Bulgogi', packs: [aPack(1, 'Ground beef', $fridgeLifeDays)])),
        onNight($second, aRecipe(2, name: 'White Boy Tacos', packs: [aPack(1, 'Ground beef', $fridgeLifeDays)])),
    ], aDate($shop));
}

/**
 * @param  array<int, DueAhead>  $due
 * @return array<int, string>
 */
function thawLines(array $due, string $today): array
{
    return array_map(
        fn (DueAhead $item) => $item->what().' — '.$item->startBy->format('D j M g:i a').' · '.$item->forWhat(aDate($today)),
        $due,
    );
}

it('makes a thaw task for the frozen second half, on the second dinner’s night', function () {
    $tasks = PrepReminders::halvesToThaw(beefSplitOn('2026-01-11', '2026-01-12', '2026-01-14'));

    expect($tasks)->toHaveCount(1)
        ->and($tasks[0]->night->toDateString())->toBe('2026-01-14')
        ->and($tasks[0]->meal)->toBe('White Boy Tacos')
        ->and($tasks[0]->what)->toBe('Ground beef: move the frozen half from the freezer to the fridge')
        ->and($tasks[0]->leadTimeHours)->toBe(RawSplit::FROZEN_HALF_THAW_HOURS)
        ->and($tasks[0]->isThaw())->toBeFalse();
});

it('makes nothing to thaw when the raw half keeps', function () {
    expect(PrepReminders::halvesToThaw(beefSplitOn('2026-01-11', '2026-01-12', '2026-01-13')))->toBe([]);
});

it('thaws both halves when the pack was frozen on the shopping day', function () {
    // Wednesday's shop, a one-day pack, Friday and Saturday: both are past it.
    $tasks = PrepReminders::halvesToThaw(beefSplitOn('2026-01-14', '2026-01-16', '2026-01-17', fridgeLifeDays: 1));

    expect(array_map(fn (AheadTask $task) => $task->meal.' '.$task->night->format('D'), $tasks))
        ->toBe(['Beef Bulgogi Fri', 'White Boy Tacos Sat']);
});

it('is due the evening before, by dinner time, as the note says', function () {
    $rule = new AheadOfDinner('18:00', 'America/Toronto');
    $tasks = PrepReminders::halvesToThaw(beefSplitOn('2026-01-11', '2026-01-12', '2026-01-14'));

    expect(thawLines($rule->dueOn($tasks, aDate('2026-01-13')), '2026-01-13'))
        ->toBe(['Ground beef: move the frozen half from the freezer to the fridge — Tue 13 Jan 6:00 pm · for White Boy Tacos tomorrow'])
        ->and($rule->dueOn($tasks, aDate('2026-01-14')))->toBe([])
        ->and($rule->dueOn($tasks, aDate('2026-01-13'))[0]->isAheadOfTheDay())->toBeTrue();
});

it('belongs to the kitchen’s day when the start is already tomorrow in UTC', function () {
    // Dinner at 7:30 pm: Tuesday's start is 00:30 Wednesday in UTC, and still Tuesday's.
    $rule = new AheadOfDinner('19:30', 'America/Toronto');
    $tasks = PrepReminders::halvesToThaw(beefSplitOn('2026-01-11', '2026-01-12', '2026-01-14'));
    $due = $rule->dueOn($tasks, aDate('2026-01-13'));

    expect(thawLines($due, '2026-01-13'))
        ->toBe(['Ground beef: move the frozen half from the freezer to the fridge — Tue 13 Jan 7:30 pm · for White Boy Tacos tomorrow'])
        ->and($due[0]->startBy->utc()->toDateString())->toBe('2026-01-14');
});

it('keeps the whole night before across the spring and autumn clock changes', function () {
    $rule = new AheadOfDinner('18:00', 'America/Toronto');

    // Spring forward, Sun 8 Mar 2026: 24 real hours start at 5:00 pm Saturday.
    $spring = PrepReminders::halvesToThaw(beefSplitOn('2026-03-04', '2026-03-05', '2026-03-08', fridgeLifeDays: 3));

    // Fall back, Sun 1 Nov 2026: by Saturday's dinner, 6:00 pm, not 7:00 pm.
    $autumn = PrepReminders::halvesToThaw(beefSplitOn('2026-10-28', '2026-10-29', '2026-11-01', fridgeLifeDays: 3));

    expect(thawLines($rule->dueOn($spring, aDate('2026-03-07')), '2026-03-07'))
        ->toBe(['Ground beef: move the frozen half from the freezer to the fridge — Sat 7 Mar 5:00 pm · for White Boy Tacos tomorrow'])
        ->and(thawLines($rule->dueOn($autumn, aDate('2026-10-31')), '2026-10-31'))
        ->toBe(['Ground beef: move the frozen half from the freezer to the fridge — Sat 31 Oct 6:00 pm · for White Boy Tacos tomorrow']);
});

it('thaws a half frozen on the shopping day at the first dinner, which is when the note says it is in the freezer', function () {
    // MM-27 review, B1: Tuesday is the two-day pack's last raw day and the tacos are
    // on Wednesday. The thaw starts at Tuesday's dinner; the half went into the
    // freezer at the shop, not at that dinner.
    $splits = beefSplitOn('2026-01-11', '2026-01-13', '2026-01-14');
    $rule = new AheadOfDinner('18:00', 'America/Toronto');
    [$thaw] = $rule->dueOn(PrepReminders::halvesToThaw($splits), aDate('2026-01-13'));

    expect($splits[0]->noteFor(aDate('2026-01-13')))->toContain('freeze half on the shopping day, Sun 11 Jan')
        ->and($splits[0]->noteFor(aDate('2026-01-14')))->toContain('frozen on the shopping day, Sun 11 Jan')
        ->and($splits[0]->listLabelFor(aDate('2026-01-14')))->toBe('White Boy Tacos Wed from frozen')
        ->and($thaw->startBy->equalTo($rule->dinnerOn(aDate('2026-01-13'))))->toBeTrue()
        ->and(thawLines([$thaw], '2026-01-13'))
        ->toBe(['Ground beef: move the frozen half from the freezer to the fridge — Tue 13 Jan 6:00 pm · for White Boy Tacos tomorrow']);
});

it('makes no thaw for a half that was never frozen, because the split was planned too late (MM-27 re-review)', function () {
    $late = RawSplitPairing::pairs([
        onNight('2026-01-13', aRecipe(1, name: 'Beef Bulgogi', packs: [aPack(1, 'Ground beef', 2)]), '2026-01-12'),
        onNight('2026-01-14', aRecipe(2, name: 'White Boy Tacos', packs: [aPack(1, 'Ground beef', 2)]), '2026-01-12'),
    ], aDate('2026-01-11'));

    expect(PrepReminders::halvesToThaw($late))->toBe([]);
});
