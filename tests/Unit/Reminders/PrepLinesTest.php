<?php

use App\Reminders\AheadOfDinner;
use App\Reminders\AheadTask;
use App\Reminders\PrepLines;
use Carbon\CarbonImmutable;

/*
 * What a night's card on /plan says has to be started ahead (MM-37).
 *
 * The tasks are PrepReminders::tasksFrom()'s and the times AheadOfDinner's, the same
 * as the dashboard's and the Slack prep reminder's; this pins which of them make a
 * line on the card and how the line reads. No framework, no database (AGENTS.md).
 */

function theCardLines(array $tasks, string $now = '2026-01-11 08:00'): array
{
    return (new PrepLines(new AheadOfDinner('18:00', 'America/Toronto')))
        ->byNight($tasks, CarbonImmutable::parse($now, 'America/Toronto'));
}

function aNightOn(string $date): CarbonImmutable
{
    return CarbonImmutable::parse($date);
}

it('gives a night a line for each prep step it has to start ahead, with the day', function () {
    expect(theCardLines([
        AheadTask::prepStep(aNightOn('2026-01-13'), 'Chili', 'Soak the black beans', 24),
        AheadTask::prepStep(aNightOn('2026-01-13'), 'Chili', 'Make the spice mix', 2),
        AheadTask::prepStep(aNightOn('2026-01-12'), 'Beef Bulgogi', 'Marinate the beef', 2),
    ]))->toBe([
        '2026-01-13' => [
            'Soak the black beans — Start by 6:00 pm on Mon 12 Jan',
            'Make the spice mix — Start by 4:00 pm on Tue 13 Jan',
        ],
        '2026-01-12' => ['Marinate the beef — Start by 4:00 pm on Mon 12 Jan'],
    ]);
});

it('leaves out a step that is part of cooking, a thaw and a split’s frozen half', function () {
    // The thaws are the dashboard's and the reminder's; the card has the split on a
    // line of its own.
    expect(theCardLines([
        AheadTask::prepStep(aNightOn('2026-01-13'), 'Chili', 'Chop the onions', 0),
        AheadTask::thaw(aNightOn('2026-01-13'), 'Frozen minestrone', 24),
        AheadTask::thawHalf(aNightOn('2026-01-13'), 'White Boy Tacos', 'Ground beef', 24),
    ]))->toBe([]);
});

it('says a start that has gone by is overdue, in the reminder’s words', function () {
    expect(theCardLines(
        [AheadTask::prepStep(aNightOn('2026-01-13'), 'Chili', 'Soak the black beans', 24)],
        now: '2026-01-12 18:30',
    ))->toBe(['2026-01-13' => ['Soak the black beans — Overdue: it should have started by 6:00 pm on Mon 12 Jan']]);
});
