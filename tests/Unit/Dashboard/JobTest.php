<?php

use App\Dashboard\Job;
use App\Dashboard\KitchenBoard;
use App\Reminders\AheadTask;
use App\Reminders\DueAhead;
use Carbon\CarbonImmutable;

/*
 * The tiles in the kitchen dashboard's Today and Tomorrow columns (MM-36): what
 * each says, which one is the strong "do this next" tile, and the order they come in.
 *
 * Unit tests: no framework, no database (AGENTS.md). Moments are on the kitchen
 * clock, as KitchenBoard hands them in.
 */

function kitchen(string $moment): CarbonImmutable
{
    return CarbonImmutable::parse($moment, 'America/Toronto');
}

function dueAt(string $startBy, string $night, string $kind = AheadTask::PREP, string $what = 'Soak the beans'): DueAhead
{
    return new DueAhead(new AheadTask(CarbonImmutable::parse($night), 'Chili', $what, 24, $kind), kitchen($startBy));
}

it('counts down in whole minutes, then hours and minutes', function (string $now, string $expected) {
    expect(Job::countdown(kitchen($now), kitchen('2026-01-14 17:30')))->toBe($expected);
})->with([
    ['2026-01-14 17:11', 'in 19 min'],
    ['2026-01-14 17:11:45', 'in 19 min'],
    ['2026-01-14 17:29', 'in 1 min'],
    ['2026-01-14 17:30:20', 'now'],
    ['2026-01-14 16:30', 'in 1 h'],
    ['2026-01-14 09:00', 'in 8 h 30 min'],
]);

it('makes today\'s shop the strong tile, counting down, until its time has gone by', function () {
    $shop = kitchen('2026-01-14 17:30');
    $about = 'No plan yet for Thu 15 Jan to Sun 18 Jan';

    $before = Job::shop($shop, kitchen('2026-01-14 17:11'), $about);

    expect($before->title)->toBe('Shop at 5:30 pm')
        ->and($before->state)->toBe('in 19 min · No plan yet for Thu 15 Jan to Sun 18 Jan')
        ->and($before->strong)->toBeTrue()
        ->and([$before->tone, $before->icon])->toBe(['shop', 'cart']);

    // Within its minute it is still the shop to go to.
    expect(Job::shop($shop, kitchen('2026-01-14 17:30:40'), $about))
        ->strong->toBeTrue()
        ->state->toBe('now · '.$about);

    $after = Job::shop($shop, kitchen('2026-01-14 17:31'), 'for Thu 15 Jan to Sun 18 Jan');

    expect($after->strong)->toBeFalse()
        ->and($after->state)->toBe('Gone by · for Thu 15 Jan to Sun 18 Jan');
});

it('shows tomorrow\'s shop plainly, with no countdown', function () {
    $job = Job::shop(kitchen('2026-01-14 17:30'), kitchen('2026-01-13 20:00'), 'Planned: Thu 15 Jan to Sun 18 Jan');

    expect($job->strong)->toBeFalse()
        ->and($job->state)->toBe('Planned: Thu 15 Jan to Sun 18 Jan');
});

it('words a prep step and a thaw as the prep reminder does, with their own colours', function () {
    $today = CarbonImmutable::parse('2026-01-12');

    $soak = Job::due(dueAt('2026-01-12 18:00', '2026-01-13'), kitchen('2026-01-12 09:00'), $today);
    $thaw = Job::due(dueAt('2026-01-12 18:00', '2026-01-13', AheadTask::THAW, 'Move Frozen minestrone from the freezer to the fridge'), kitchen('2026-01-12 09:00'), $today);
    $half = Job::due(dueAt('2026-01-12 18:00', '2026-01-13', AheadTask::THAW_HALF, 'Ground beef: move the frozen half from the freezer to the fridge'), kitchen('2026-01-12 09:00'), $today);

    expect([$soak->title, $soak->state, $soak->tone, $soak->icon])
        ->toBe(['Soak the beans', 'Start by 6:00 pm · for Chili tomorrow', 'prep', 'water'])
        ->and([$thaw->state, $thaw->tone, $thaw->icon])
        ->toBe(['Start by 6:00 pm · for dinner tomorrow', 'thaw', 'snowflake-melt'])
        ->and([$half->tone, $half->icon])->toBe(['thaw', 'snowflake-melt']);
});

it('marks a start that has gone by as overdue, in the reminder\'s words', function () {
    $job = Job::due(dueAt('2026-01-12 16:00', '2026-01-12', what: 'Marinate the beef'), kitchen('2026-01-12 17:00'), CarbonImmutable::parse('2026-01-12'));

    expect($job->overdue)->toBeTrue()
        ->and($job->state)->toBe('Overdue: it should have started by 4:00 pm · for Chili tonight');
});

it('says the prep block\'s hours, or that it is on now', function () {
    $start = kitchen('2026-01-12 20:00');
    $end = kitchen('2026-01-12 21:00');

    expect(Job::prepBlock($start, $end, kitchen('2026-01-12 09:00'))->title)->toBe('Prep block 8:00–9:00 pm')
        ->and(Job::prepBlock($start, $end, kitchen('2026-01-12 20:15'))->title)->toBe('Prep block now, until 9:00 pm')
        ->and(Job::prepBlock(kitchen('2026-01-13 10:00'), kitchen('2026-01-13 13:00'), kitchen('2026-01-12 09:00'))->title)
        ->toBe('Prep block 10:00 am–1:00 pm');
});

it('shows a project that is done in done\'s colour, with the tick', function () {
    $block = kitchen('2026-01-12 20:00');

    $done = Job::project(['name' => 'Big batch minestrone', 'status' => 'Done Mon 12 Jan', 'done' => true], $block);
    $due = Job::project(['name' => 'Chicken stock', 'status' => 'Never done before', 'done' => false], $block);

    expect([$done->tone, $done->icon, $done->done])->toBe(['done', 'check', true])
        ->and([$due->tone, $due->icon, $due->done])->toBe(['prep', 'knife', false]);
});

it('puts a day\'s jobs in time order, keeping a prep block\'s projects under it', function () {
    $block = kitchen('2026-01-12 20:00');
    $today = CarbonImmutable::parse('2026-01-12');
    $now = kitchen('2026-01-12 09:00');

    $jobs = Job::inTimeOrder([
        Job::prepBlock($block, kitchen('2026-01-12 21:00'), $now),
        Job::project(['name' => 'Hummus', 'status' => 'Never done before', 'done' => false], $block),
        Job::project(['name' => 'Chicken stock', 'status' => 'Never done before', 'done' => false], $block),
        Job::due(dueAt('2026-01-12 18:00', '2026-01-13'), $now, $today),
        Job::shop(kitchen('2026-01-12 10:00'), $now, 'for Tue 13 Jan to Wed 14 Jan'),
        Job::due(dueAt('2026-01-12 16:00', '2026-01-12', what: 'Marinate the beef'), $now, $today),
    ]);

    expect(array_map(fn (Job $job) => $job->title, $jobs))->toBe([
        'Shop at 10:00 am',
        'Marinate the beef',
        'Soak the beans',
        'Prep block 8:00–9:00 pm',
        'Hummus',
        'Chicken stock',
    ]);
});

it('says a badge\'s day and time as short as they read', function () {
    $today = CarbonImmutable::parse('2026-01-12');

    expect(KitchenBoard::shortTime(kitchen('2026-01-12 20:00')))->toBe('8 pm')
        ->and(KitchenBoard::shortTime(kitchen('2026-01-14 17:30')))->toBe('5:30 pm')
        ->and(KitchenBoard::shortDay(CarbonImmutable::parse('2026-01-12'), $today))->toBe('today')
        ->and(KitchenBoard::shortDay(CarbonImmutable::parse('2026-01-13'), $today))->toBe('tomorrow')
        ->and(KitchenBoard::shortDay(CarbonImmutable::parse('2026-01-14'), $today))->toBe('Wed');
});
