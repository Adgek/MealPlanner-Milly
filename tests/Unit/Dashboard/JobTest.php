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

    $before = Job::shop($shop, kitchen('2026-01-14 17:11'), $about, hasPassed: false);

    expect($before->title)->toBe('Shop at 5:30 pm')
        ->and($before->state)->toBe('in 19 min · No plan yet for Thu 15 Jan to Sun 18 Jan')
        ->and($before->strong)->toBeTrue()
        ->and([$before->tone, $before->icon])->toBe(['shop', 'cart']);

    // Within its minute it is still the next shop (NextBlocks), so not gone by.
    expect(Job::shop($shop, kitchen('2026-01-14 17:30:40'), $about, hasPassed: false))
        ->strong->toBeTrue()
        ->state->toBe('now · '.$about);

    $after = Job::shop($shop, kitchen('2026-01-14 17:31'), 'for Thu 15 Jan to Sun 18 Jan', hasPassed: true);

    expect($after->strong)->toBeFalse()
        ->and($after->spent)->toBeTrue()
        ->and($after->state)->toBe('Gone by · for Thu 15 Jan to Sun 18 Jan');
});

it('shows tomorrow\'s shop plainly, with no countdown', function () {
    $job = Job::shop(kitchen('2026-01-14 17:30'), kitchen('2026-01-13 20:00'), 'Planned: Thu 15 Jan to Sun 18 Jan', hasPassed: false);

    expect($job->strong)->toBeFalse()
        ->and($job->state)->toBe('Planned: Thu 15 Jan to Sun 18 Jan');
});

it('reads "today" on the kitchen clock, not UTC\'s', function () {
    // 2:00 am UTC on the 14th is 9:00 pm on the 13th in Toronto: the shop on the
    // 14th is tomorrow's, plain, with no countdown.
    $job = Job::shop(kitchen('2026-01-14 17:30'), CarbonImmutable::parse('2026-01-14 02:00', 'UTC'), 'for Thu 15 Jan to Sun 18 Jan', hasPassed: false);

    expect($job->strong)->toBeFalse()
        ->and($job->state)->toBe('for Thu 15 Jan to Sun 18 Jan');

    // And 9:00 pm UTC on the 14th is 4:00 pm in Toronto: today's, counting down.
    expect(Job::shop(kitchen('2026-01-14 17:30'), CarbonImmutable::parse('2026-01-14 21:00', 'UTC'), 'for …', hasPassed: false))
        ->strong->toBeTrue()
        ->state->toBe('in 1 h 30 min · for …');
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
        Job::shop(kitchen('2026-01-12 10:00'), $now, 'for Tue 13 Jan to Wed 14 Jan', hasPassed: false),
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
        ->and(KitchenBoard::shortDay(CarbonImmutable::parse('2026-01-14'), $today))->toBe('Wed')
        ->and(KitchenBoard::shortDay(CarbonImmutable::parse('2026-01-18'), $today))->toBe('Sun')
        // A week away is dated: Monday evening's "Mon" would read as tonight.
        ->and(KitchenBoard::shortDay(CarbonImmutable::parse('2026-01-19'), $today))->toBe('Mon 19 Jan');
});

it('says a quiet day plainly, with no "else"', function () {
    expect(KitchenBoard::quietDay('today'))->toBe(['Nothing due today', 'Nothing to prep or thaw today, and no shop.'])
        ->and(KitchenBoard::quietDay('tomorrow'))->toBe(['Nothing due tomorrow', 'Nothing to prep or thaw tomorrow, and no shop.']);
});

/** @param  array<int, Job>  $jobs */
function titles(array $jobs): array
{
    return array_map(fn (Job $job) => $job->title, $jobs);
}

it('keeps every job when they fit', function () {
    $now = kitchen('2026-01-12 19:00');
    $jobs = [
        Job::shop(kitchen('2026-01-12 10:00'), $now, 'for …', hasPassed: true),
        Job::prepBlock(kitchen('2026-01-12 20:00'), kitchen('2026-01-12 21:00'), $now),
    ];

    expect(titles(Job::fitting($jobs, 4)))->toBe(['Shop at 10:00 am', 'Prep block 8:00–9:00 pm']);
});

it('gives a full column\'s places to what is still to do: a shop gone by and a done project go first', function () {
    $now = kitchen('2026-01-12 19:00');
    $today = CarbonImmutable::parse('2026-01-12');
    $block = kitchen('2026-01-12 20:00');

    $jobs = Job::inTimeOrder([
        Job::shop(kitchen('2026-01-12 10:00'), $now, 'for …', hasPassed: true),
        Job::due(dueAt('2026-01-12 16:00', '2026-01-12', what: 'Marinate the beef'), $now, $today),
        Job::due(dueAt('2026-01-12 18:00', '2026-01-13'), $now, $today),
        Job::prepBlock($block, kitchen('2026-01-12 21:00'), $now),
        Job::project(['name' => 'Hummus', 'status' => 'Done Mon 12 Jan', 'done' => true], $block),
        Job::project(['name' => 'Chicken stock', 'status' => 'Never done before', 'done' => false], $block),
    ]);

    // Six for four places: the shop and the done hummus give theirs up; the overdue
    // marinade keeps its, and the rest stay in time order.
    expect(titles(Job::fitting($jobs, 4)))->toBe(['Marinate the beef', 'Soak the beans', 'Prep block 8:00–9:00 pm', 'Chicken stock']);

    // Five for four: only the first of what is behind us goes.
    expect(titles(Job::fitting(array_slice($jobs, 0, 5), 4)))
        ->toBe(['Marinate the beef', 'Soak the beans', 'Prep block 8:00–9:00 pm', 'Hummus']);
});

it('leaves the latest for "and N more" when nothing is behind us', function () {
    $now = kitchen('2026-01-12 09:00');
    $today = CarbonImmutable::parse('2026-01-12');

    $jobs = Job::inTimeOrder(array_map(
        fn (string $at) => Job::due(dueAt("2026-01-12 {$at}", '2026-01-13', what: "Step at {$at}"), $now, $today),
        ['10:00', '12:00', '14:00', '16:00', '18:00'],
    ));

    expect(titles(Job::fitting($jobs, 4)))->toBe(['Step at 10:00', 'Step at 12:00', 'Step at 14:00', 'Step at 16:00']);
});
