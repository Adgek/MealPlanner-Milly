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

it('counts every kitchen project on the prep block in the worst line (MM-12)', function () {
    // A project's ingredients join the same merged lines as the dinners', so the
    // worst line is every recipe row of every night, every row of every project
    // the household can keep, and every kid backup food, all for one thing.
    expect(AmountLimits::PROJECTS_MAX)->toBe(40)
        ->and(AmountLimits::worstLine())->toBe(
            AmountLimits::ENTERED_MAX * (
                AmountLimits::NIGHTS_MAX * AmountLimits::INGREDIENT_ROWS_MAX
                + AmountLimits::PROJECTS_MAX * AmountLimits::INGREDIENT_ROWS_MAX
                + AmountLimits::KID_FOOD_ROWS_MAX
            ),
        )
        ->and(AmountLimits::worstLine())->toBeLessThanOrEqual(AmountLimits::LISTED_MAX);
});
