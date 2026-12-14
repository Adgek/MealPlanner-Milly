<?php

use App\Reminders\AheadOfDinner;
use App\Reminders\AheadTask;
use App\Reminders\DueAhead;
use Carbon\CarbonImmutable;

/*
 * What has to be started on which day, so that dinner can happen (MM-14).
 *
 * The rule behind the dashboard's "Prep today / Prep tomorrow", and the one MM-13's
 * Slack reminders will call. A prep step or a thaw belongs to the kitchen day its
 * start falls on: dinner time on the night, less the step's lead time, read on the
 * household's clock.
 *
 * Unit tests: no framework, no database (AGENTS.md). The dinner time and the zone
 * are handed in, as the settings would hand them.
 */

function theRuleAt(string $dinnerTime = '18:00', string $timeZone = 'America/Toronto'): AheadOfDinner
{
    return new AheadOfDinner($dinnerTime, $timeZone);
}

function soak(string $night, int $hours = 24, string $meal = 'Chili', string $what = 'Soak the beans'): AheadTask
{
    return AheadTask::prepStep(CarbonImmutable::parse($night), $meal, $what, $hours);
}

/**
 * @param  array<int, DueAhead>  $due
 * @return array<int, string>
 */
function whatIsDue(array $due): array
{
    return array_map(fn (DueAhead $item) => $item->what().' @ '.$item->startBy->format('D j M g:i a'), $due);
}

it('puts a 24-hour soak on the day before the dinner, at dinner time', function () {
    $rule = theRuleAt();

    expect(whatIsDue($rule->dueOn([soak('2026-01-14')], aDate('2026-01-13'))))
        ->toBe(['Soak the beans @ Tue 13 Jan 6:00 pm'])
        ->and($rule->dueOn([soak('2026-01-14')], aDate('2026-01-14')))->toBe([]);
});

it('puts a two-hour marinade on the day of the dinner', function () {
    $due = theRuleAt()->dueOn([soak('2026-01-14', 2, 'Beef Bulgogi', 'Marinate the beef')], aDate('2026-01-14'));

    expect(whatIsDue($due))->toBe(['Marinate the beef @ Wed 14 Jan 4:00 pm'])
        ->and($due[0]->isAheadOfTheDay())->toBeFalse();
});

it('never reminds anyone of a step with no lead time, which is part of cooking', function () {
    $rule = theRuleAt();
    $dice = soak('2026-01-14', 0, 'Chili', 'Dice the onions');

    expect($rule->dueOn([$dice], aDate('2026-01-14')))->toBe([])
        ->and($rule->dueOn([$dice], aDate('2026-01-13')))->toBe([]);
});

it('reads the dinner time it was given, not a fixed one', function () {
    expect(whatIsDue(theRuleAt('19:30')->dueOn([soak('2026-01-14')], aDate('2026-01-13'))))
        ->toBe(['Soak the beans @ Tue 13 Jan 7:30 pm']);
});

it('counts a step that starts the evening before as ahead of the day, even under 24 hours', function () {
    // Dinner at 6:00 pm less 20 hours is 10:00 pm the night before: a day earlier
    // than the meal, though the step is shorter than a day.
    $due = theRuleAt()->dueOn([soak('2026-01-14', 20)], aDate('2026-01-13'));

    expect(whatIsDue($due))->toBe(['Soak the beans @ Tue 13 Jan 10:00 pm'])
        ->and($due[0]->isAheadOfTheDay())->toBeTrue();
});

it('puts a late-evening start on the kitchen day, not the UTC one', function () {
    // 6:00 pm on the 14th less 43 hours is 11:00 pm on the 12th in Toronto, which
    // is already 04:00 on the 13th in UTC. It belongs to the 12th.
    $rule = theRuleAt();

    expect(whatIsDue($rule->dueOn([soak('2026-01-14', 43)], aDate('2026-01-12'))))
        ->toBe(['Soak the beans @ Mon 12 Jan 11:00 pm'])
        ->and($rule->dueOn([soak('2026-01-14', 43)], aDate('2026-01-13')))->toBe([]);
});

it('counts lead time in real hours across a clock change', function () {
    // Toronto springs forward at 2:00 am on Sunday 8 March 2026. A 24-hour soak for
    // Sunday's 6:00 pm dinner has to start 24 real hours earlier, which on Saturday's
    // clock is 5:00 pm.
    expect(whatIsDue(theRuleAt()->dueOn([soak('2026-03-08')], aDate('2026-03-07'))))
        ->toBe(['Soak the beans @ Sat 7 Mar 5:00 pm']);
});

it('never starts a thaw after the previous dinner when the clocks go back (MM-13)', function () {
    // Toronto falls back at 2:00 am on Sunday 1 November 2026. Real hours alone put
    // a 24-hour thaw for Sunday's 6:00 pm dinner at 7:00 pm Saturday, after Saturday's
    // own dinner. The earlier of real hours and the kitchen clock counted back is
    // 6:00 pm Saturday: 25 real hours, and by dinner time the night before.
    $thaw = AheadTask::thaw(aDate('2026-11-01'), 'Frozen minestrone', 24);

    expect(whatIsDue(theRuleAt()->dueOn([$thaw], aDate('2026-10-31'))))
        ->toBe(['Move Frozen minestrone from the freezer to the fridge @ Sat 31 Oct 6:00 pm']);
});

it('takes the earlier start on both clock changes, and the same start on any other weekend', function () {
    $rule = theRuleAt();

    // Spring: real hours are earlier (5:00 pm), so the beans still get 24 hours.
    expect($rule->startBy(soak('2026-03-08'))->format('D j M g:i a T'))->toBe('Sat 7 Mar 5:00 pm EST')
        // Autumn: the clock counted back is earlier (6:00 pm, not 7:00 pm).
        ->and($rule->startBy(soak('2026-11-01'))->format('D j M g:i a T'))->toBe('Sat 31 Oct 6:00 pm EDT')
        // A 20-hour step across the autumn change: 10:00 pm Saturday, not 11:00 pm.
        ->and($rule->startBy(soak('2026-11-01', 20))->format('D j M g:i a T'))->toBe('Sat 31 Oct 10:00 pm EDT')
        // A weekend with no change: both readings agree.
        ->and($rule->startBy(soak('2026-01-18'))->format('D j M g:i a T'))->toBe('Sat 17 Jan 6:00 pm EST')
        // A lead that does not cross the change is untouched by it.
        ->and($rule->startBy(soak('2026-11-01', 2))->format('D j M g:i a T'))->toBe('Sun 1 Nov 4:00 pm EST');
});

it('puts a thaw on the day it has to come out of the freezer', function () {
    $thaw = AheadTask::thaw(aDate('2026-01-14'), 'Frozen minestrone', 24);
    $due = theRuleAt()->dueOn([$thaw], aDate('2026-01-13'));

    expect(whatIsDue($due))->toBe(['Move Frozen minestrone from the freezer to the fridge @ Tue 13 Jan 6:00 pm'])
        ->and($due[0]->task->isThaw())->toBeTrue();
});

it('lists a day in the order things have to start, then by night, then as the recipe lists them', function () {
    $due = theRuleAt()->dueOn([
        soak('2026-01-15', 48, 'Chili', 'Soak the beans'),
        soak('2026-01-13', 2, 'Beef Bulgogi', 'Marinate the beef'),
        AheadTask::thaw(aDate('2026-01-13'), 'Frozen minestrone', 6),
        soak('2026-01-13', 2, 'Beef Bulgogi', 'Grate the pear'),
    ], aDate('2026-01-13'));

    expect(whatIsDue($due))->toBe([
        'Move Frozen minestrone from the freezer to the fridge @ Tue 13 Jan 12:00 pm',
        'Marinate the beef @ Tue 13 Jan 4:00 pm',
        'Grate the pear @ Tue 13 Jan 4:00 pm',
        'Soak the beans @ Tue 13 Jan 6:00 pm',
    ]);
});

it('reads far enough ahead to catch the longest lead the editors allow', function () {
    // A week-long lead for a night eight days out, with dinner just after midnight,
    // across the spring-forward night: the furthest a start can sit from its night.
    $rule = theRuleAt('00:30');
    $task = soak('2026-03-09', AheadOfDinner::LONGEST_LEAD_HOURS);
    $due = $rule->dueOn([$task], aDate('2026-03-01'));

    expect(whatIsDue($due))->toBe(['Soak the beans @ Sun 1 Mar 11:30 pm'])
        ->and($rule->lastNightToRead(aDate('2026-03-01'))->toDateString())->toBe('2026-03-09');
});

it('says when and what for, in the household’s words', function () {
    $rule = theRuleAt();
    $today = aDate('2026-01-13');

    [$soak] = $rule->dueOn([soak('2026-01-14')], $today);
    [$marinade] = $rule->dueOn([soak('2026-01-13', 2, 'Beef Bulgogi', 'Marinate the beef')], $today);
    [$later] = $rule->dueOn([soak('2026-01-16', 72)], $today);
    [$thaw] = $rule->dueOn([AheadTask::thaw(aDate('2026-01-14'), 'Frozen minestrone', 24)], $today);

    expect($soak->startByLabel())->toBe('Start by 6:00 pm')
        ->and($soak->forWhat($today))->toBe('for Chili tomorrow')
        ->and($marinade->forWhat($today))->toBe('for Beef Bulgogi tonight')
        ->and($later->forWhat($today))->toBe('for Chili on Fri 16 Jan')
        ->and($thaw->forWhat($today))->toBe('for dinner tomorrow');
});

it('says a start that has gone by is overdue, in the reminder’s words (MM-27)', function () {
    [$soak] = theRuleAt()->dueOn([soak('2026-01-14')], aDate('2026-01-13'));
    $before = CarbonImmutable::parse('2026-01-13 17:59', 'America/Toronto');
    $after = CarbonImmutable::parse('2026-01-13 18:00', 'America/Toronto');

    expect($soak->isOverdueAt($before))->toBeFalse()
        ->and($soak->startLabelAt($before))->toBe('Start by 6:00 pm')
        // On the minute it is due it is not late yet; a minute after, it is.
        ->and($soak->isOverdueAt($after))->toBeFalse()
        ->and($soak->isOverdueAt($after->addMinute()))->toBeTrue()
        ->and($soak->startLabelAt($after->addMinute()))->toBe('Overdue: it should have started by 6:00 pm');
});

it('says the day as well, for a page that lists a whole window (MM-37)', function () {
    [$soak] = theRuleAt()->dueOn([soak('2026-01-14')], aDate('2026-01-13'));
    $before = CarbonImmutable::parse('2026-01-12 09:00', 'America/Toronto');
    $after = CarbonImmutable::parse('2026-01-13 18:01', 'America/Toronto');

    expect($soak->datedStartLabelAt($before))->toBe('Start by 6:00 pm on Tue 13 Jan')
        ->and($soak->datedStartLabelAt($after))->toBe('Overdue: it should have started by 6:00 pm on Tue 13 Jan');
});

it('reads a lead time longer than a week as a week, so it is never read past (MM-27)', function () {
    $rule = theRuleAt();
    $brine = soak('2026-01-19', 400, 'Brined ham', 'Start the brine');

    expect($brine->leadTimeHours)->toBe(AheadOfDinner::LONGEST_LEAD_HOURS)
        ->and(whatIsDue($rule->dueOn([$brine], aDate('2026-01-12'))))->toBe(['Start the brine @ Mon 12 Jan 6:00 pm'])
        ->and($rule->lastNightToRead(aDate('2026-01-12'))->greaterThanOrEqualTo(aDate('2026-01-19')))->toBeTrue();
});
