<?php

use App\Enums\ReminderKind;
use App\Enums\Weekday;
use App\Reminders\ReminderSlot;
use App\Reminders\ReminderTiming;
use Carbon\CarbonImmutable;

/*
 * When each reminder is due (MM-13): the dinner reminder, the prep reminder, and the
 * shopping and prep block reminders. Late, never early, as MM-9's post: each is due
 * from its own time on the kitchen clock until it stops being any use, and the
 * record of what was sent keeps it to once.
 *
 * Unit tests: no framework, no database (AGENTS.md). Every time is handed in, as
 * the settings would hand it. The starting settings: dinner 6:00 pm, the dinner
 * reminder 3:00 pm, the prep reminder 8:00 am, shops Sunday 10:00 and Wednesday
 * 5:30 pm, the prep block Monday 8:00–9:00 pm, in Toronto.
 */

function theTimings(
    string $dinnerTime = '18:00',
    string $dinnerReminderTime = '15:00',
    string $prepReminderTime = '08:00',
    ?array $shoppingTimes = null,
    ?array $prepBlock = null,
    string $timeZone = 'America/Toronto',
): ReminderTiming {
    return new ReminderTiming(
        dinnerTime: $dinnerTime,
        dinnerReminderTime: $dinnerReminderTime,
        prepReminderTime: $prepReminderTime,
        shoppingTimes: $shoppingTimes ?? [
            ['weekday' => Weekday::Wednesday, 'time' => '17:30'],
            ['weekday' => Weekday::Sunday, 'time' => '10:00'],
        ],
        prepBlock: $prepBlock ?? ['weekday' => Weekday::Monday, 'start' => '20:00', 'end' => '21:00'],
        timeZone: $timeZone,
    );
}

function inToronto(string $moment): CarbonImmutable
{
    return CarbonImmutable::parse($moment, 'America/Toronto');
}

/**
 * @param  array<int, ReminderSlot>  $slots
 * @return array<int, string>
 */
function slotsSaid(array $slots): array
{
    return array_map(fn (ReminderSlot $slot) => sprintf(
        '%s %s %s–%s',
        $slot->kind->value,
        $slot->day->toDateString(),
        $slot->from->format('D H:i'),
        $slot->until->format('D H:i'),
    ), $slots);
}

/**
 * @param  array<int, ReminderSlot>  $slots
 * @return array<int, string>
 */
function kindsDue(array $slots): array
{
    return array_map(fn (ReminderSlot $slot) => $slot->kind->value.' '.$slot->day->toDateString(), $slots);
}

it('gives a plain Tuesday a prep reminder and a dinner reminder, in the order they go out', function () {
    expect(slotsSaid(theTimings()->slotsOn(aDate('2026-01-13'))))->toBe([
        'prep 2026-01-13 Tue 08:00–Wed 00:00',
        'dinner 2026-01-13 Tue 15:00–Tue 18:00',
    ]);
});

it('adds the shop on a shopping day and the block on the prep block day', function () {
    expect(slotsSaid(theTimings()->slotsOn(aDate('2026-01-11'))))->toBe([
        'prep 2026-01-11 Sun 08:00–Mon 00:00',
        'shop 2026-01-11 Sun 10:00–Mon 00:00',
        'dinner 2026-01-11 Sun 15:00–Sun 18:00',
    ])->and(slotsSaid(theTimings()->slotsOn(aDate('2026-01-12'))))->toBe([
        'prep 2026-01-12 Mon 08:00–Tue 00:00',
        'dinner 2026-01-12 Mon 15:00–Mon 18:00',
        'prep_block 2026-01-12 Mon 20:00–Mon 21:00',
    ]);
});

it('is not due a minute before the dinner reminder time, and is from it until dinner', function () {
    $timing = theTimings();

    expect(kindsDue($timing->due(inToronto('2026-01-13 14:59'))))->toBe(['prep 2026-01-13'])
        ->and(kindsDue($timing->due(inToronto('2026-01-13 15:00'))))->toBe(['prep 2026-01-13', 'dinner 2026-01-13'])
        ->and(kindsDue($timing->due(inToronto('2026-01-13 17:59'))))->toBe(['prep 2026-01-13', 'dinner 2026-01-13'])
        // At dinner time the reminder about dinner is no use any more.
        ->and(kindsDue($timing->due(inToronto('2026-01-13 18:00'))))->toBe(['prep 2026-01-13']);
});

it('is not due a minute before the prep reminder time, and is late, never early, until midnight', function () {
    $timing = theTimings();

    expect(kindsDue($timing->due(inToronto('2026-01-13 07:59'))))->toBe([])
        ->and(kindsDue($timing->due(inToronto('2026-01-13 08:00'))))->toBe(['prep 2026-01-13'])
        ->and(kindsDue($timing->due(inToronto('2026-01-13 23:59'))))->toBe(['prep 2026-01-13'])
        ->and(kindsDue($timing->due(inToronto('2026-01-14 00:00'))))->toBe([]);
});

it('reads the kitchen clock, not UTC: 7:30 pm in Toronto is already tomorrow in UTC', function () {
    // 00:30 UTC on Wednesday 14 Jan is 7:30 pm on Tuesday 13 Jan in Toronto. Tuesday's
    // prep reminder is still due, and Wednesday's is not yet.
    $now = CarbonImmutable::parse('2026-01-14 00:30', 'UTC');

    expect(kindsDue(theTimings()->due($now)))->toBe(['prep 2026-01-13']);
});

it('reads a late-evening reminder on the kitchen clock too', function () {
    // A dinner at 10:00 pm with its reminder at 7:30 pm: 00:30 UTC is in its window.
    $timing = theTimings(dinnerTime: '22:00', dinnerReminderTime: '19:30');

    expect(kindsDue($timing->due(CarbonImmutable::parse('2026-01-14 00:29', 'UTC'))))->toBe(['prep 2026-01-13'])
        ->and(kindsDue($timing->due(CarbonImmutable::parse('2026-01-14 00:30', 'UTC'))))->toBe(['prep 2026-01-13', 'dinner 2026-01-13']);
});

it('keeps a dinner reminder set at or after dinner time due until midnight, rather than never', function () {
    expect(slotsSaid([theTimings(dinnerReminderTime: '18:30')->slotsOn(aDate('2026-01-13'))[1]]))
        ->toBe(['dinner 2026-01-13 Tue 18:30–Wed 00:00']);
});

it('is due at the shop’s own time, each shop at its own, until the end of that day', function () {
    $timing = theTimings();

    expect(kindsDue($timing->due(inToronto('2026-01-11 09:59'))))->toBe(['prep 2026-01-11'])
        ->and(kindsDue($timing->due(inToronto('2026-01-11 10:00'))))->toBe(['prep 2026-01-11', 'shop 2026-01-11'])
        ->and(kindsDue($timing->due(inToronto('2026-01-14 17:29'))))->toBe(['prep 2026-01-14', 'dinner 2026-01-14'])
        ->and(kindsDue($timing->due(inToronto('2026-01-14 17:30'))))->toBe(['prep 2026-01-14', 'dinner 2026-01-14', 'shop 2026-01-14']);
});

it('is due at the prep block’s start until its end', function () {
    $timing = theTimings();

    expect(kindsDue($timing->due(inToronto('2026-01-12 19:59'))))->toBe(['prep 2026-01-12'])
        ->and(kindsDue($timing->due(inToronto('2026-01-12 20:00'))))->toBe(['prep 2026-01-12', 'prep_block 2026-01-12'])
        ->and(kindsDue($timing->due(inToronto('2026-01-12 20:59'))))->toBe(['prep 2026-01-12', 'prep_block 2026-01-12'])
        ->and(kindsDue($timing->due(inToronto('2026-01-12 21:00'))))->toBe(['prep 2026-01-12']);
});

it('follows changed settings, with no weekday or time of its own', function () {
    $timing = theTimings(
        dinnerTime: '19:00',
        dinnerReminderTime: '16:15',
        prepReminderTime: '06:45',
        shoppingTimes: [['weekday' => Weekday::Tuesday, 'time' => '09:00']],
        prepBlock: ['weekday' => Weekday::Tuesday, 'start' => '13:00', 'end' => '15:00'],
    );

    expect(slotsSaid($timing->slotsOn(aDate('2026-01-13'))))->toBe([
        'prep 2026-01-13 Tue 06:45–Wed 00:00',
        'shop 2026-01-13 Tue 09:00–Wed 00:00',
        'prep_block 2026-01-13 Tue 13:00–Tue 15:00',
        'dinner 2026-01-13 Tue 16:15–Tue 19:00',
    ])->and(slotsSaid($timing->slotsOn(aDate('2026-01-11'))))->toBe([
        'prep 2026-01-11 Sun 06:45–Mon 00:00',
        'dinner 2026-01-11 Sun 16:15–Sun 19:00',
    ]);
});

it('lists in the first prep reminder everything that starts before the next one', function () {
    [$from, $until] = theTimings()->prepCovers(aDate('2026-01-13'));

    expect($from->format('D j M H:i'))->toBe('Tue 13 Jan 08:00')
        ->and($until->format('D j M H:i'))->toBe('Wed 14 Jan 08:00');
});

it('starts a prep reminder where the last one sent stopped, whatever the setting says now (MM-13 review, B1)', function () {
    // Monday's went out at 8:00 am and covered to Tuesday 8:00 am; the time is now 8:00 pm.
    [$from, $until] = theTimings(prepReminderTime: '20:00')->prepCovers(aDate('2026-01-13'), inToronto('2026-01-13 08:00'));

    expect($from->format('D j M H:i'))->toBe('Tue 13 Jan 08:00')
        ->and($until->format('D j M H:i'))->toBe('Wed 14 Jan 20:00');

    // Monday's went out at 8:00 pm and covered to Tuesday 8:00 pm; the time is now 8:00 am.
    [$from, $until] = theTimings()->prepCovers(aDate('2026-01-13'), inToronto('2026-01-13 20:00'));

    expect($from->format('D j M H:i'))->toBe('Tue 13 Jan 20:00')
        ->and($until->format('D j M H:i'))->toBe('Wed 14 Jan 08:00');
});

it('reaches back over a missed day, but never further than the longest lead', function () {
    // Monday's was the last sent; Tuesday's was missed.
    [$from] = theTimings()->prepCovers(aDate('2026-01-14'), inToronto('2026-01-13 08:00'));
    expect($from->format('D j M H:i'))->toBe('Tue 13 Jan 08:00');

    // The last one sent was a month ago: eight days back is as far as any start can be
    // from a dinner still to come.
    [$from] = theTimings()->prepCovers(aDate('2026-01-14'), inToronto('2025-12-14 08:00'));
    expect($from->format('D j M H:i'))->toBe('Tue 6 Jan 00:00');
});

it('covers nothing when the last one sent already reaches past the next prep time', function () {
    [$from, $until] = theTimings()->prepCovers(aDate('2026-01-13'), inToronto('2026-01-14 20:00'));

    expect($from->equalTo($until))->toBeTrue();
});

it('is an hour late, never early, for a reminder time the clocks skip', function () {
    // Toronto skips 2:00 to 3:00 am on Sunday 8 March 2026.
    $timing = theTimings(prepReminderTime: '02:30');

    expect(kindsDue($timing->due(inToronto('2026-03-08 01:59'))))->toBe([])
        ->and(slotsSaid([$timing->slotsOn(aDate('2026-03-08'))[0]]))->toBe(['prep 2026-03-08 Sun 03:30–Mon 00:00']);
});

it('keeps each day to its own date across the autumn change', function () {
    // Sunday 1 November 2026 has 25 hours; its slots are still that date's.
    expect(slotsSaid(theTimings()->slotsOn(aDate('2026-11-01'))))->toBe([
        'prep 2026-11-01 Sun 08:00–Mon 00:00',
        'shop 2026-11-01 Sun 10:00–Mon 00:00',
        'dinner 2026-11-01 Sun 15:00–Sun 18:00',
    ]);
});

it('names each reminder by its kind and its day, the key that keeps it to once', function () {
    [$prep, $dinner] = theTimings()->slotsOn(aDate('2026-01-13'));

    expect($prep->kind)->toBe(ReminderKind::Prep)
        ->and($dinner->key())->toBe('dinner 2026-01-13');
});
