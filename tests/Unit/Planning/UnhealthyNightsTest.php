<?php

use App\Planning\UnhealthyNights;
use Carbon\CarbonImmutable;

/*
 * Counting unhealthy dinners in a row (MM-48), on plain dates with no database.
 *
 * The picker asks it before a draw, and the plan page's warning (MM-49) asks it
 * about dinners already planned, so both mean the same thing by "in a row".
 *
 * Monday 12 January 2026 is the night most of these are about.
 */

it('counts a night on its own as one in a row', function () {
    expect(unhealthyOn()->inARowWith(aDate('2026-01-12')))->toBe(1)
        ->and(unhealthyOn('2026-01-10', '2026-01-14')->inARowWith(aDate('2026-01-12')))->toBe(1);
});

it('counts the nights before and after, up to the first gap', function () {
    expect(unhealthyOn('2026-01-11')->inARowWith(aDate('2026-01-12')))->toBe(2)
        ->and(unhealthyOn('2026-01-13')->inARowWith(aDate('2026-01-12')))->toBe(2)
        ->and(unhealthyOn('2026-01-08', '2026-01-10', '2026-01-11', '2026-01-13', '2026-01-15')
            ->inARowWith(aDate('2026-01-12')))->toBe(4);
});

it('says which in the row a night is, without the nights after it', function () {
    $nights = unhealthyOn('2026-01-11', '2026-01-12', '2026-01-13');

    expect($nights->placeInRow(aDate('2026-01-11')))->toBe(1)
        ->and($nights->placeInRow(aDate('2026-01-12')))->toBe(2)
        ->and($nights->placeInRow(aDate('2026-01-13')))->toBe(3)
        // Not in the set: the place it would take.
        ->and($nights->placeInRow(aDate('2026-01-14')))->toBe(4);
});

it('gives the same count for a night that already holds an unhealthy dinner', function () {
    $nights = unhealthyOn('2026-01-11', '2026-01-12', '2026-01-13');

    expect($nights->inARowWith(aDate('2026-01-12')))->toBe(3)
        ->and($nights->has(aDate('2026-01-12')))->toBeTrue()
        ->and($nights->has(aDate('2026-01-14')))->toBeFalse();
});

it('is over the limit only past the number allowed', function (int $allowed, bool $tooMany) {
    // Two before it, so the night would be the third in a row.
    $nights = unhealthyOn('2026-01-10', '2026-01-11');

    expect($nights->tooManyWith(aDate('2026-01-12'), $allowed))->toBe($tooMany);
})->with([
    'one allowed' => [1, true],
    'two allowed' => [2, true],
    'three allowed' => [3, false],
    'off' => [0, false],
]);

it('is past the limit from the night that goes over it, not the nights before', function (int $allowed, array $past) {
    $row = ['2026-01-11', '2026-01-12', '2026-01-13'];
    $nights = unhealthyOn(...$row);

    expect(array_values(array_filter($row, fn (string $date) => $nights->isPastLimitOn(aDate($date), $allowed))))
        ->toBe($past);
})->with([
    'one allowed' => [1, ['2026-01-12', '2026-01-13']],
    'two allowed' => [2, ['2026-01-13']],
    'three allowed' => [3, []],
    'off' => [0, []],
]);

it('is never past the limit on a night without an unhealthy dinner', function () {
    expect(unhealthyOn('2026-01-10', '2026-01-11')->isPastLimitOn(aDate('2026-01-12'), 1))->toBeFalse();
});

it('never calls one unhealthy dinner on its own too many', function () {
    expect(unhealthyOn()->tooManyWith(aDate('2026-01-12'), 1))->toBeFalse();
});

it('takes one more night without changing the nights it was made from', function () {
    $before = unhealthyOn('2026-01-11');
    $after = $before->with(aDate('2026-01-12'));

    expect($after->inARowWith(aDate('2026-01-13')))->toBe(3)
        ->and($before->inARowWith(aDate('2026-01-13')))->toBe(1);
});

it('counts a date once, and goes by the date whatever time or zone it carries', function () {
    // The same Sunday three ways, one of them already Monday in UTC. A 23-hour day
    // (8 March 2026, when the clocks change in Toronto) is still one day.
    $nights = new UnhealthyNights([
        aDate('2026-01-11'),
        CarbonImmutable::parse('2026-01-11 23:00', 'America/Toronto'),
        CarbonImmutable::parse('2026-01-11 00:30', 'UTC'),
    ]);
    $clocksChange = new UnhealthyNights([CarbonImmutable::parse('2026-03-08', 'America/Toronto')]);

    expect($nights->inARowWith(CarbonImmutable::parse('2026-01-12', 'America/Toronto')))->toBe(2)
        ->and($clocksChange->inARowWith(aDate('2026-03-07')))->toBe(2)
        ->and($clocksChange->inARowWith(aDate('2026-03-09')))->toBe(2);
});

it('counts across a month and a year', function () {
    expect(unhealthyOn('2026-12-30', '2026-12-31', '2027-01-02')->inARowWith(aDate('2027-01-01')))->toBe(4);
});
