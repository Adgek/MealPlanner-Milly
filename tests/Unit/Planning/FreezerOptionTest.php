<?php

use App\Planning\FreezerOption;
use Carbon\CarbonImmutable;

/*
 * What a stash item was last spent on, before a given night (MM-18 review B1).
 *
 * Plain values, no database: the nights holding a portion are handed in, and the
 * question asked is always "before this night", never "ever".
 */

function spentBefore(string $night, string ...$heldFor): ?string
{
    return (new FreezerOption(1, 'Frozen minestrone', 4, array_map(
        fn (string $date) => CarbonImmutable::parse($date),
        $heldFor,
    )))->lastCookedBefore(CarbonImmutable::parse($night))?->toDateString();
}

it('has never been spent before a night when no portion is held', function () {
    expect(spentBefore('2026-01-20'))->toBeNull();
});

it('is not spent before a night it is held for, because that portion is not eaten yet', function () {
    expect(spentBefore('2026-01-20', '2026-01-20'))->toBeNull();
});

it('is not spent before a night for a portion held only for a later night', function () {
    expect(spentBefore('2026-01-20', '2026-01-25'))->toBeNull();
});

it('is spent before the nights after the one it is held for', function () {
    expect(spentBefore('2026-01-21', '2026-01-20'))->toBe('2026-01-20');
});

it('takes the latest spend before the night, not the latest spend at all', function () {
    // An earlier real spend (the 10th) is not hidden by a later hold (the 25th), and
    // a spend after the night (the 25th) does not count for it.
    expect(spentBefore('2026-01-20', '2026-01-25', '2026-01-10'))->toBe('2026-01-10')
        ->and(spentBefore('2026-01-26', '2026-01-25', '2026-01-10'))->toBe('2026-01-25');
});

it('reads the holds in date order whatever order they came back in', function () {
    expect(spentBefore('2026-01-22', '2026-01-18', '2026-01-05', '2026-01-12'))->toBe('2026-01-18');
});
