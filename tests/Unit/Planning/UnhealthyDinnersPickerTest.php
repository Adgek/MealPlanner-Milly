<?php

use App\Enums\CookableBy;
use App\Enums\CookAssignment;
use App\Enums\EffortTier;
use App\Enums\Healthiness;
use App\Enums\NightSelection;
use App\Planning\MealPool;
use App\Planning\NightBrief;
use App\Planning\NightPicker;
use App\Planning\Pick;
use App\Planning\PlanningRules;
use App\Planning\RecipeOption;
use App\Planning\SeededRandom;
use App\Planning\UnhealthyNights;
use App\Planning\WindowMeals;
use App\Planning\WindowPicker;

/*
 * Unhealthy dinners in a row (MM-48), on plain values with no database.
 *
 * Milly leaves an unhealthy recipe out of the draw when it would make more unhealthy
 * dinners in a row than the household allows, as long as anything else fits the night.
 * It is a strong preference: when nothing else fits, dinner is still planned.
 *
 * Both halves of that are "always" rules, so they are pinned over many seeds.
 *
 * Unrated recipes are what aRecipe() makes, and they count as medium.
 */

function anUnhealthyDinner(int $id, ?string $name = null, array $packs = [], EffortTier $effort = EffortTier::Workhorse30): RecipeOption
{
    return aRecipe($id, effort: $effort, name: $name ?? "Unhealthy {$id}", packs: $packs, healthiness: Healthiness::Unhealthy);
}

/**
 * Every dinner one night can get, over many seeds.
 *
 * @return array<int, string>
 */
function dinnersDrawn(
    NightBrief $night,
    array $recipes,
    UnhealthyNights $unhealthy,
    array $freezerMeals = [],
    ?PlanningRules $rules = null,
    ?WindowMeals $window = null,
): array {
    $drawn = [];

    for ($seed = 1; $seed <= 200; $seed++) {
        $drawn[] = (string) (new NightPicker($rules ?? theRules()))->pick(
            $night,
            new MealPool($recipes, $freezerMeals),
            new SeededRandom($seed),
            window: $window,
            unhealthy: $unhealthy,
        )->mealName;
    }

    $drawn = array_values(array_unique($drawn));
    sort($drawn);

    return $drawn;
}

/**
 * The longest row of unhealthy dinners in each of 200 seeded windows, Mon 12 to Thu 15.
 *
 * @param  array<int, RecipeOption>  $recipes
 * @param  array<int, NightBrief>|null  $nights
 * @return array<int, int> one per seed
 */
function longestRows(array $recipes, int $allowed, ?array $nights = null, array $freezerMeals = []): array
{
    $unhealthyIds = array_map(
        fn (RecipeOption $recipe) => $recipe->id,
        array_filter($recipes, fn (RecipeOption $recipe) => $recipe->isUnhealthy()),
    );
    $longest = [];

    for ($seed = 1; $seed <= 200; $seed++) {
        $picks = (new WindowPicker(new NightPicker(theRules(unhealthyDinnersInARow: $allowed))))->pick(
            $nights ?? [aNight('2026-01-12'), aNight('2026-01-13'), aNight('2026-01-14'), aNight('2026-01-15')],
            new MealPool($recipes, $freezerMeals),
            new SeededRandom($seed),
        );

        $row = $most = 0;

        foreach ($picks as $pick) {
            expect($pick->selection)->not->toBe(NightSelection::NothingFits);

            $row = in_array($pick->recipeId, $unhealthyIds, true) ? $row + 1 : 0;
            $most = max($most, $row);
        }

        $longest[] = $most;
    }

    return $longest;
}

/*
|--------------------------------------------------------------------------
| A whole window
|--------------------------------------------------------------------------
*/

it('never puts two unhealthy dinners next to each other while something else fits', function () {
    $vault = [
        anUnhealthyDinner(1), anUnhealthyDinner(2), anUnhealthyDinner(3), anUnhealthyDinner(4),
        aRecipe(5), aRecipe(6), aRecipe(7), aRecipe(8),
    ];

    expect(max(longestRows($vault, allowed: 1)))->toBe(1)
        // The same vault without the rule, so the line above is not true by luck.
        ->and(max(longestRows($vault, allowed: 0)))->toBe(4);
});

it('allows two in a row and avoids a third when the household allows two', function () {
    $vault = [
        anUnhealthyDinner(1), anUnhealthyDinner(2), anUnhealthyDinner(3), anUnhealthyDinner(4),
        aRecipe(5), aRecipe(6), aRecipe(7), aRecipe(8),
    ];

    expect(max(longestRows($vault, allowed: 2)))->toBe(2);
});

it('still plans every night when only unhealthy dinners are left', function () {
    // longestRows() checks no night came out empty.
    $vault = [anUnhealthyDinner(1), anUnhealthyDinner(2), anUnhealthyDinner(3), anUnhealthyDinner(4)];

    expect(array_unique(longestRows($vault, allowed: 1)))->toBe([4]);
});

it('starts counting again after a night off, and after a freezer meal', function (NightBrief $tuesday) {
    // Only the stash fits Tuesday, or nobody cooks. Either way Monday and Wednesday are
    // not in a row, so both can be unhealthy although there are other dinners.
    $bothUnhealthy = 0;

    for ($seed = 1; $seed <= 200; $seed++) {
        [$monday, , $wednesday] = (new WindowPicker(new NightPicker(theRules())))->pick(
            [aNight('2026-01-12'), $tuesday, aNight('2026-01-14')],
            new MealPool(
                [anUnhealthyDinner(1), anUnhealthyDinner(2), aRecipe(3), aRecipe(4)],
                [aFreezerMeal(1)],
            ),
            new SeededRandom($seed),
        );

        $bothUnhealthy += $monday->recipeId <= 2 && $wednesday->recipeId <= 2 ? 1 : 0;
    }

    // One in six, as if the rule were off: two of four, then one of the three left.
    expect($bothUnhealthy)->toBeGreaterThan(15);
})->with([
    'a night off' => fn () => aNight('2026-01-13', CookAssignment::Nobody),
    'a freezer meal' => fn () => aNight('2026-01-13', CookAssignment::Partner, EffortTier::Chaos15),
]);

it('counts a kept recipe even when it is retired and missing from the pool', function (bool $retired) {
    $locked = anUnhealthyDinner(3);
    $tuesday = aNight('2026-01-13');
    $vault = [anUnhealthyDinner(1), aRecipe(2)];

    if (! $retired) {
        $vault[] = $locked;
    }

    [$monday] = (new WindowPicker(new NightPicker(theRules())))->pick(
        [aNight('2026-01-12')],
        new MealPool($vault),
        new SeededRandom(4),
        keep: [Pick::recipe($tuesday, $locked)],
        keptMeals: $retired ? [onNight('2026-01-13', $locked)] : [],
    );

    expect($monday->recipeId)->toBe(2);
})->with(['in the vault' => false, 'retired' => true]);

it('draws the same windows as before this rule when it is set to 0', function () {
    // Recorded with these dinners on the code as it was before MM-48, one window per
    // seed from 1: Thu, Fri and Sun, by recipe number, "f1" for the freezer meal.
    // Saturday is locked on an unhealthy dinner. The packs, the solo night, the stash
    // and the last-cooked dates are there so that every rule has a say in the draw.
    $before = [
        '4 f1 6', '8 5 7', '4 f1 6', '1 f1 5', '7 4 8', '8 4 5',
        '7 5 1', '2 5 7', '4 7 2', '7 4 6', '7 4 2', '1 f1 7',
        '4 7 8', '8 f1 5', '4 f1 2', '2 f1 5', '4 7 1', '8 f1 5',
        '1 f1 7', '2 4 7', '4 f1 1', '8 4 5', '4 f1 7', '8 7 5',
        '4 f1 5', '2 f1 5', '4 5 8', '8 7 5', '2 5 7', '2 7 5',
        '4 f1 1', '2 5 7', '1 f1 7', '4 f1 6', '4 f1 7', '8 f1 7',
        '4 5 8', '4 f1 2', '4 f1 1', '4 5 8', '4 7 6', '7 4 5',
        '8 f1 7', '4 7 2', '4 f1 5', '4 f1 5', '2 f1 7', '2 f1 7',
        '8 f1 7', '4 5 8', '4 f1 8', '2 4 7', '4 f1 1', '4 7 8',
        '4 5 8', '8 f1 7', '2 4 5', '5 7 2', '7 4 1', '8 4 5',
    ];

    $locked = anUnhealthyDinner(3);
    $windows = fn (int $allowed) => array_map(fn (int $seed) => implode(' ', array_map(
        fn (Pick $pick) => str_replace(['recipe:', 'freezer:'], ['', 'f'], (string) $pick->mealKey()),
        (new WindowPicker(new NightPicker(theRules(unhealthyDinnersInARow: $allowed))))->pick(
            [
                aNight('2026-01-15'),
                aNight('2026-01-16', CookAssignment::Partner, EffortTier::Chaos15),
                aNight('2026-01-18', CookAssignment::Me, EffortTier::Project60),
            ],
            new MealPool([
                aRecipe(1, lastCookedOn: '2026-01-01', packs: [aPack()], healthiness: Healthiness::Medium),
                anUnhealthyDinner(2, packs: [aPack()]),
                $locked,
                aRecipe(4, CookableBy::Partner, EffortTier::Chaos15, healthiness: Healthiness::Unhealthy),
                aRecipe(5, effort: EffortTier::Chaos15, lastCookedOn: '2026-01-10', healthiness: Healthiness::Unhealthy),
                aRecipe(6, CookableBy::Me, EffortTier::Project60, packs: [aPack()], healthiness: Healthiness::Healthy),
                aRecipe(7, effort: EffortTier::Chaos15, lastCookedOn: '2026-01-08', healthiness: Healthiness::Healthy),
                anUnhealthyDinner(8, packs: [aPack()]),
            ], [aFreezerMeal(1)]),
            new SeededRandom($seed),
            keep: [Pick::recipe(aNight('2026-01-17'), $locked)],
            shoppingDate: aDate('2026-01-14'),
            unhealthy: unhealthyOn('2026-01-17'),
        ),
    )), range(1, count($before)));

    expect($windows(0))->toBe($before)
        // And the rule does change them, so this is not a vault it can't touch.
        ->and($windows(1))->not->toBe($before);
});

/*
|--------------------------------------------------------------------------
| One night, and the nights either side of it
|--------------------------------------------------------------------------
*/

it('looks at the night before and the night after', function (array $unhealthyNights) {
    // Tue 13. What is on the nights around it was planned, locked or picked by hand:
    // the picker is only told it is unhealthy.
    expect(dinnersDrawn(
        aNight('2026-01-13'),
        [anUnhealthyDinner(1), anUnhealthyDinner(2), aRecipe(3, name: 'Lentil soup')],
        unhealthyOn(...$unhealthyNights),
    ))->toBe(['Lentil soup']);
})->with([
    'before' => [['2026-01-12']],
    'after' => [['2026-01-14']],
    'both' => [['2026-01-12', '2026-01-14']],
]);

it('adds up both sides when two are allowed', function (array $unhealthyNights, array $expected) {
    expect(dinnersDrawn(
        aNight('2026-01-13'),
        [anUnhealthyDinner(1, 'Nachos'), aRecipe(2, name: 'Lentil soup')],
        unhealthyOn(...$unhealthyNights),
        rules: theRules(unhealthyDinnersInARow: 2),
    ))->toBe($expected);
})->with([
    'one before makes two' => [['2026-01-12'], ['Lentil soup', 'Nachos']],
    'one on each side makes three' => [['2026-01-12', '2026-01-14'], ['Lentil soup']],
    'two before makes three' => [['2026-01-11', '2026-01-12'], ['Lentil soup']],
]);

it('plans the unhealthy one anyway when nothing else fits', function () {
    // There is a medium dinner in the vault, but it needs an hour.
    expect(dinnersDrawn(
        aNight('2026-01-13'),
        [anUnhealthyDinner(1, 'Nachos'), aRecipe(2, effort: EffortTier::Project60, name: 'Chili')],
        unhealthyOn('2026-01-12', '2026-01-14'),
    ))->toBe(['Nachos']);
});

it('counts healthy, medium and not rated as fine, and prefers none of them', function () {
    $recipes = fn (?Healthiness ...$ratings) => array_map(
        fn (int $i, ?Healthiness $rating) => aRecipe($i + 1, name: "Dinner {$i}", healthiness: $rating),
        array_keys($ratings),
        $ratings,
    );
    $draw = fn (array $recipes, int $seed) => (new NightPicker(theRules()))->pick(
        aNight('2026-01-13'),
        new MealPool($recipes),
        new SeededRandom($seed),
        unhealthy: unhealthyOn('2026-01-12'),
    )->mealName;

    $drawn = [];

    for ($seed = 1; $seed <= 200; $seed++) {
        $name = $draw($recipes(Healthiness::Healthy, Healthiness::Medium, null), $seed);

        // Seed for seed the same as three recipes nobody has rated.
        expect($name)->toBe($draw($recipes(null, null, null), $seed));
        $drawn[$name] = true;
    }

    expect($drawn)->toHaveCount(3);
});

it('spends a freezer meal rather than a second unhealthy dinner', function () {
    // A 15-minute night, so the stash is open. A freezer meal is never unhealthy.
    $recipes = [anUnhealthyDinner(1, 'Nachos', effort: EffortTier::Chaos15)];
    $tuesday = aNight('2026-01-13', timeBudget: EffortTier::Chaos15);

    expect(dinnersDrawn($tuesday, $recipes, unhealthyOn('2026-01-12'), [aFreezerMeal(1)]))->toBe(['Freezer meal 1'])
        ->and(dinnersDrawn($tuesday, $recipes, unhealthyOn(), [aFreezerMeal(1)]))->toBe(['Freezer meal 1', 'Nachos']);
});

it('does not spend a freezer meal on a night the stash is kept from', function () {
    expect(dinnersDrawn(
        aNight('2026-01-13'),
        [anUnhealthyDinner(1, 'Nachos')],
        unhealthyOn('2026-01-12'),
        [aFreezerMeal(1)],
    ))->toBe(['Nachos']);
});

/*
|--------------------------------------------------------------------------
| Before the raw split (MM-11)
|--------------------------------------------------------------------------
*/

it('gives up a raw split rather than have two unhealthy dinners in a row', function () {
    // Tacos would split Monday's beef, ten times as likely. They are unhealthy too.
    expect(dinnersDrawn(
        aNight('2026-01-13'),
        [anUnhealthyDinner(1, 'White Boy Tacos', [aPack()]), aRecipe(2, name: 'Lentil soup')],
        unhealthyOn('2026-01-12'),
        window: new WindowMeals(aDate('2026-01-11'), [onNight('2026-01-12', aRecipe(100, packs: [aPack()]))]),
    ))->toBe(['Lentil soup']);
});

it('plans a second half past its fridge life rather than two unhealthy dinners in a row', function () {
    // Wednesday, a day after raw beef from Sunday's shop is good. The bulgogi's half
    // can be frozen, so it is the one to plan.
    expect(dinnersDrawn(
        aNight('2026-01-14'),
        [anUnhealthyDinner(1, 'Nachos'), aRecipe(2, name: 'Beef Bulgogi', packs: [aPack()])],
        unhealthyOn('2026-01-13'),
        window: new WindowMeals(aDate('2026-01-11'), [onNight('2026-01-12', aRecipe(100, packs: [aPack()]))]),
    ))->toBe(['Beef Bulgogi']);
});
