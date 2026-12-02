<?php

use App\Enums\CookableBy;
use App\Enums\EffortTier;
use App\Grocery\GroceryListBuilder;
use App\Models\Recipe;
use Illuminate\Support\Carbon;

/*
 * The largest amount the editors accept, added up on the list (MM-24).
 *
 * An ingredient holds at most 999,999.99 (decimal(8,2), refused at the editors
 * by MM-15). Two dinners that each need that much of one thing sum to
 * 1,999,999.98, which the list's own column used to refuse: MySQL raised 22003
 * inside chooseMeal(), and the dinner the household had just chosen was rolled
 * back with the list. Nobody types the sum, so the list's column has to hold it.
 *
 * Time is frozen at Sunday 11 January 2026, a shopping day: the next window is
 * Mon 12 to Wed 14.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-01-11 08:00:00', 'America/Toronto'));
    theWeekIs();
});

afterEach(fn () => Carbon::setTestNow());

function aDinnerNeedingAmount(string $name, float $quantity): Recipe
{
    $recipe = Recipe::factory()->create([
        'name' => $name,
        'cookable_by' => CookableBy::Both,
        'effort_tier' => EffortTier::Workhorse30,
    ]);

    $recipe->ingredients()->create([
        'name' => 'Ground beef',
        'quantity' => $quantity,
        'unit' => 'lb',
        'store_section' => 'Meat',
    ]);

    return $recipe;
}

it('holds the sum of two dinners that each need the largest amount the editors accept', function () {
    $plan = aPlannedWindowOf(
        aDinnerNeedingAmount('Chili', 999999.99),
        aDinnerNeedingAmount('Tacos', 999999.99),
        Recipe::factory()->create(['effort_tier' => EffortTier::Workhorse30]),
    );

    $groceries = new GroceryListBuilder;

    expect($groceries->listFor($plan)->lineFor('Ground beef', 'lb')->quantity)->toBe(1999999.98)
        ->and($groceries->isStale($plan))->toBeFalse();
});
