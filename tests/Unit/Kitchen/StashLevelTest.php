<?php

use App\Kitchen\StashLevel;

/*
 * The low-stash rule (MM-12): a freezer meal is running low when its portions
 * drop to the household's warning level, `low_freezer_stash_portions` (default 2,
 * on the Settings page since MM-4). The Settings hint says it: "Warn when the
 * 80%-prepped stash drops to this many portions. Zero means never warn."
 *
 * Unit tests: no framework, no database (AGENTS.md).
 */

it('is low at the warning level and below it, and not above it', function () {
    expect(StashLevel::isLow(portions: 3, threshold: 2))->toBeFalse()
        ->and(StashLevel::isLow(portions: 2, threshold: 2))->toBeTrue()
        ->and(StashLevel::isLow(portions: 1, threshold: 2))->toBeTrue()
        ->and(StashLevel::isLow(portions: 0, threshold: 2))->toBeTrue();
});

it('never warns when the warning level is zero, not even for an empty box', function () {
    expect(StashLevel::isLow(portions: 0, threshold: 0))->toBeFalse()
        ->and(StashLevel::isLow(portions: 5, threshold: 0))->toBeFalse();
});

it('never calls a freezer meal the household took out of the stash low', function () {
    // Retired (MM-15): its portions are still counted, but nothing is planned
    // around it, so there is nothing to restock it for.
    expect(StashLevel::isLow(portions: 0, threshold: 2, retired: true))->toBeFalse();
});

it('follows a warning level the household changed', function () {
    expect(StashLevel::isLow(portions: 4, threshold: 5))->toBeTrue()
        ->and(StashLevel::isLow(portions: 6, threshold: 5))->toBeFalse();
});

it('adds a finished batch to the count, stopping where the stash form stops', function () {
    expect(StashLevel::restocked(portions: 1, adding: 6))->toBe(7)
        ->and(StashLevel::restocked(portions: 95, adding: 6))->toBe(StashLevel::MOST_PORTIONS)
        ->and(StashLevel::MOST_PORTIONS)->toBe(99);
});
