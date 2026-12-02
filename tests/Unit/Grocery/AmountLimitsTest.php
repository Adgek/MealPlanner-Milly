<?php

use App\Grocery\AmountLimits;

/*
 * The arithmetic bound the grocery list is stored under (MM-24).
 *
 * No single amount can be typed past 999,999.99, but a list line is a sum of
 * needs, and nothing types the sum. The list's column is sized for the worst
 * line the app can make from what it accepts, and this pins that down: if one of
 * the limits it is built on is raised, this fails and the column has to be
 * looked at again.
 */

it('sizes the list’s column for the largest line a window can make', function () {
    expect(AmountLimits::worstLine())->toBeLessThanOrEqual(AmountLimits::LISTED_MAX);
});

it('takes the ingredient column’s largest amount as the largest a need can be', function () {
    // decimal(8,2): six digits before the point, two after.
    expect(AmountLimits::ENTERED_MAX)->toBe(999999.99);
});

it('counts a window as at most seven nights, a recipe as at most eighty rows and the kid backups as at most sixty', function () {
    expect(AmountLimits::NIGHTS_MAX)->toBe(7)
        ->and(AmountLimits::INGREDIENT_ROWS_MAX)->toBe(80)
        ->and(AmountLimits::KID_FOOD_ROWS_MAX)->toBe(60);
});
