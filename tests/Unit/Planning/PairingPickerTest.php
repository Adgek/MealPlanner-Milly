<?php

use App\Enums\CookAssignment;
use App\Enums\EffortTier;
use App\Enums\NightSelection;
use App\Planning\MealPool;
use App\Planning\NightBrief;
use App\Planning\NightPicker;
use App\Planning\Pick;
use App\Planning\PlannedMeal;
use App\Planning\RawSplit;
use App\Planning\RawSplitPairing;
use App\Planning\RecipeOption;
use App\Planning\SeededRandom;
use App\Planning\WindowMeals;
use App\Planning\WindowPicker;

/*
 * The picker's preference for a raw split (MM-11), on plain values with no database.
 *
 * Pairing bends MM-6's seeded, weighted draw; it does not replace it. A dinner that
 * would split a pack with one already on the window, inside the pack's fridge life,
 * is the household's raw_split_preference (10 to start) times as likely as its recency alone makes it. A
 * dinner that would be the second half *past* the fridge life is left out of the draw
 * whenever any other recipe fits the night. And the freezer's share of the draw is
 * exactly what it would have been: pairing re-weights recipes against recipes, never
 * against the stash (MM-18).
 *
 * The preference is pinned with ratios over many seeds, as NightPickerTest does for
 * recency, and the fridge-life rule with "never, on any seed".
 *
 * Sunday 11 January 2026 is the shop; the window is Mon 12 to Wed 14. Every pack is
 * ground beef keeping two days, so Tuesday is the last night a raw half keeps.
 */

function beefDinner(int $id, string $name, EffortTier $effort = EffortTier::Workhorse30, ?string $lastCookedOn = null): RecipeOption
{
    return aRecipe($id, effort: $effort, lastCookedOn: $lastCookedOn, name: $name, packs: [aPack()]);
}

/**
 * The Sunday shop's window, with Monday's bulgogi already on it.
 *
 * @param  array<int, PlannedMeal>|null  $meals
 */
function bulgogiOnMonday(?array $meals = null): WindowMeals
{
    return new WindowMeals(aDate('2026-01-11'), $meals ?? [onNight('2026-01-12', beefDinner(100, 'Beef Bulgogi'))]);
}

/**
 * @return array<string, int>
 */
function drawCounts(NightBrief $night, array $recipes, array $freezerMeals = [], ?WindowMeals $window = null, int $rolls = 3000, ?int $rawSplitPreference = null): array
{
    $counts = [];
    $rules = $rawSplitPreference === null ? theRules() : theRules(rawSplitPreference: $rawSplitPreference);

    for ($seed = 1; $seed <= $rolls; $seed++) {
        $pick = (new NightPicker($rules))->pick(
            $night,
            new MealPool($recipes, $freezerMeals),
            new SeededRandom($seed),
            window: $window,
        );

        $name = $pick->selection === NightSelection::NothingFits ? 'nothing fits' : (string) $pick->mealName;
        $counts[$name] = ($counts[$name] ?? 0) + 1;
    }

    return $counts;
}

it('prefers the dinner that splits the pack with one already on the window', function () {
    $vault = [
        beefDinner(1, 'White Boy Tacos'),
        aRecipe(2, name: 'Lentil soup'),
        aRecipe(3, name: 'Stir fry'),
        aRecipe(4, name: 'Omelette'),
    ];
    $tuesday = aNight('2026-01-13');

    $alone = drawCounts($tuesday, $vault)['White Boy Tacos'] / 3000;
    $paired = drawCounts($tuesday, $vault, window: bulgogiOnMonday())['White Boy Tacos'] / 3000;

    // Four dinners never cooked: a quarter each on their own. With bulgogi on
    // Monday the tacos carry ten times the tickets: 10 / 13, about 77%.
    expect($alone)->toBeGreaterThan(0.21)->toBeLessThan(0.29)
        ->and($paired)->toBeGreaterThan(0.73)->toBeLessThan(0.81);
});

it('bends the draw rather than replacing it: a partner cooked yesterday is still not forced', function () {
    // Recency still counts. Tacos last night is two tickets, ten times over is 20,
    // against 22 for each of three dinners never cooked: about 23%, not 100%.
    $counts = drawCounts(aNight('2026-01-13'), [
        beefDinner(1, 'White Boy Tacos', lastCookedOn: '2026-01-12'),
        aRecipe(2, name: 'Lentil soup'),
        aRecipe(3, name: 'Stir fry'),
        aRecipe(4, name: 'Omelette'),
    ], window: bulgogiOnMonday());

    $share = $counts['White Boy Tacos'] / 3000;

    expect($share)->toBeGreaterThan(0.19)->toBeLessThan(0.28);
});

it('never draws the second half past the fridge life while another recipe fits', function () {
    // Wednesday is three days after Sunday's shop; ground beef keeps two.
    $counts = drawCounts(aNight('2026-01-14'), [
        beefDinner(1, 'White Boy Tacos'),
        aRecipe(2, name: 'Lentil soup'),
    ], window: bulgogiOnMonday(), rolls: 500);

    expect($counts)->toBe(['Lentil soup' => 500]);
});

it('still makes dinner past the fridge life when nothing else fits, because pairing is a preference', function () {
    // The plan then tells Monday to freeze the second half (RawSplit), rather than
    // leaving Wednesday with nothing to cook.
    $counts = drawCounts(aNight('2026-01-14'), [beefDinner(1, 'White Boy Tacos')], window: bulgogiOnMonday(), rolls: 200);

    expect($counts)->toBe(['White Boy Tacos' => 200]);
});

it('draws exactly as before when nothing on the window shares a pack', function () {
    $vault = [beefDinner(1, 'White Boy Tacos'), aRecipe(2, name: 'Lentil soup'), aRecipe(3, name: 'Stir fry')];
    $noPartner = new WindowMeals(aDate('2026-01-11'), [onNight('2026-01-12', aRecipe(100, name: 'Quick Pasta'))]);

    for ($seed = 1; $seed <= 200; $seed++) {
        $without = (new NightPicker(theRules()))->pick(aNight('2026-01-13'), new MealPool($vault), new SeededRandom($seed));
        $with = (new NightPicker(theRules()))->pick(aNight('2026-01-13'), new MealPool($vault), new SeededRandom($seed), window: $noPartner);

        expect($with->mealName)->toBe($without->mealName);
    }
});

it('leaves the freezer’s share of the draw alone when it prefers a pair', function () {
    // A 15-minute Tuesday: the stash is open. Three candidates never cooked, so the
    // freezer is a third of the draw, and the pairing must not move that.
    $vault = [
        beefDinner(1, 'Beef wraps', EffortTier::Chaos15),
        aRecipe(2, effort: EffortTier::Chaos15, name: 'Quick Pasta'),
    ];
    $stash = [aFreezerMeal(1, 5, name: 'Frozen minestrone')];
    $tuesday = aNight('2026-01-13', CookAssignment::Together, EffortTier::Chaos15);

    $alone = drawCounts($tuesday, $vault, $stash);
    $paired = drawCounts($tuesday, $vault, $stash, bulgogiOnMonday());

    expect(abs($paired['Frozen minestrone'] - $alone['Frozen minestrone']) / 3000)->toBeLessThan(0.03)
        ->and($paired['Beef wraps'])->toBeGreaterThan($paired['Quick Pasta'] * 6);
});

it('leaves the freezer’s share alone when it steers away from a split past the fridge life', function () {
    $vault = [
        beefDinner(1, 'Beef wraps', EffortTier::Chaos15),
        aRecipe(2, effort: EffortTier::Chaos15, name: 'Quick Pasta'),
    ];
    $stash = [aFreezerMeal(1, 5, name: 'Frozen minestrone')];
    $wednesday = aNight('2026-01-14', CookAssignment::Together, EffortTier::Chaos15);

    $alone = drawCounts($wednesday, $vault, $stash);
    $steered = drawCounts($wednesday, $vault, $stash, bulgogiOnMonday());

    expect($steered)->not->toHaveKey('Beef wraps')
        ->and(abs($steered['Frozen minestrone'] - $alone['Frozen minestrone']) / 3000)->toBeLessThan(0.03);
});

it('does not stand in for a freezer meal: a split past the fridge life beats the stash only as often as it did', function () {
    // Only recipes are steered between. When the one recipe that fits would split
    // past the fridge life, it keeps its share against the stash rather than
    // handing the night to the freezer.
    $vault = [beefDinner(1, 'Beef wraps', EffortTier::Chaos15)];
    $stash = [aFreezerMeal(1, 5, name: 'Frozen minestrone')];
    $wednesday = aNight('2026-01-14', CookAssignment::Together, EffortTier::Chaos15);

    $alone = drawCounts($wednesday, $vault, $stash);
    $steered = drawCounts($wednesday, $vault, $stash, bulgogiOnMonday());

    expect($steered)->toBe($alone);
});

it('reads each pack’s own fridge life', function () {
    $longLife = fn (int $id, string $name) => aRecipe($id, name: $name, packs: [aPack(fridgeLifeDays: 3)]);
    $window = new WindowMeals(aDate('2026-01-11'), [onNight('2026-01-12', $longLife(100, 'Beef Bulgogi'))]);

    $counts = drawCounts(aNight('2026-01-14'), [$longLife(1, 'Chili'), aRecipe(2, name: 'Lentil soup')], window: $window, rolls: 1000);

    expect($counts['Chili'] / 1000)->toBeGreaterThan(0.85);
});

it('prefers a first half when the second is already on the window', function () {
    // A re-roll of Monday with Tuesday's tacos staying where they are.
    $window = new WindowMeals(aDate('2026-01-11'), [onNight('2026-01-13', beefDinner(100, 'White Boy Tacos'))]);

    $counts = drawCounts(aNight('2026-01-12'), [
        beefDinner(1, 'Beef Bulgogi'),
        aRecipe(2, name: 'Lentil soup'),
        aRecipe(3, name: 'Stir fry'),
    ], window: $window);

    expect($counts['Beef Bulgogi'] / 3000)->toBeGreaterThan(0.78);
});

/**
 * Plan the whole Sunday window over many seeds.
 *
 * @return array<int, array<int, Pick>>
 */
function windowsOver(array $vault, int $rolls, bool $withShoppingDate = true): array
{
    $windows = [];

    for ($seed = 1; $seed <= $rolls; $seed++) {
        $windows[] = (new WindowPicker(new NightPicker(theRules())))->pick(
            [aNight('2026-01-12'), aNight('2026-01-13'), aNight('2026-01-14')],
            new MealPool($vault),
            new SeededRandom($seed),
            shoppingDate: $withShoppingDate ? aDate('2026-01-11') : null,
        );
    }

    return $windows;
}

/**
 * @param  array<int, Pick>  $picks
 * @return array<int, RawSplit>
 */
function splitsOf(array $picks, array $vault): array
{
    $byId = [];

    foreach ($vault as $recipe) {
        $byId[$recipe->id] = $recipe;
    }

    $meals = [];

    foreach ($picks as $pick) {
        if ($pick->recipeId !== null) {
            $meals[] = new PlannedMeal($pick->night->date, $byId[$pick->recipeId]);
        }
    }

    return RawSplitPairing::pairs($meals, aDate('2026-01-11'));
}

it('never plans a second half past the fridge life across a whole window', function () {
    $vault = [
        beefDinner(1, 'Beef Bulgogi'),
        beefDinner(2, 'White Boy Tacos'),
        beefDinner(3, 'Sloppy joes'),
        aRecipe(4, name: 'Lentil soup'),
        aRecipe(5, name: 'Stir fry'),
        aRecipe(6, name: 'Omelette'),
    ];

    $paired = 0;

    foreach (windowsOver($vault, 400) as $picks) {
        foreach (splitsOf($picks, $vault) as $split) {
            expect($split->keepsRaw)->toBeTrue();
        }

        $paired += splitsOf($picks, $vault) === [] ? 0 : 1;
    }

    // And it does pair: the plain draw on the same vault, which knows nothing of
    // packs, lands on a split that keeps raw far less often, and on one past the
    // fridge life often.
    $unbent = 0;
    $unbentPast = 0;

    foreach (windowsOver($vault, 400, withShoppingDate: false) as $picks) {
        $splits = splitsOf($picks, $vault);
        $unbent += array_filter($splits, fn ($split) => $split->keepsRaw) === [] ? 0 : 1;
        $unbentPast += array_filter($splits, fn ($split) => ! $split->keepsRaw) === [] ? 0 : 1;
    }

    expect($paired)->toBeGreaterThan($unbent + 60)
        ->and($unbentPast)->toBeGreaterThan(40);
});

it('pairs whenever a first half is on the window and a partner fits the next night', function () {
    $vault = [
        beefDinner(1, 'Beef Bulgogi'),
        beefDinner(2, 'White Boy Tacos'),
        aRecipe(3, name: 'Lentil soup'),
        aRecipe(4, name: 'Stir fry'),
    ];

    $mondayBeef = 0;
    $tuesdayPartner = 0;

    foreach (windowsOver($vault, 1000) as $picks) {
        if (in_array($picks[0]->recipeId, [1, 2], true)) {
            $mondayBeef++;
            $tuesdayPartner += in_array($picks[1]->recipeId, [1, 2], true) ? 1 : 0;
        }
    }

    // Tuesday's draw is the other beef dinner at ten tickets against two at one:
    // about 83% of the windows that could pair do.
    expect($tuesdayPartner / $mondayBeef)->toBeGreaterThan(0.77);
});

/*
 * The preference is the household's dial (MM-27): `raw_split_preference` on the
 * Settings page, 10 to start, as MM-11 measured it. 1 means no preference.
 */

it('takes the strength of the preference from the household’s rules', function (int $preference, float $low, float $high) {
    $vault = [
        beefDinner(1, 'White Boy Tacos'),
        aRecipe(2, name: 'Lentil soup'),
        aRecipe(3, name: 'Stir fry'),
        aRecipe(4, name: 'Omelette'),
    ];

    $share = drawCounts(aNight('2026-01-13'), $vault, window: bulgogiOnMonday(), rawSplitPreference: $preference)['White Boy Tacos'] / 3000;

    // The partner's share is p / (p + 3) against three dinners never cooked.
    expect($share)->toBeGreaterThan($low)->toBeLessThan($high);
})->with([
    'no preference: a quarter, like any other' => [1, 0.21, 0.29],
    'four times: 4 / 7, about 57%' => [4, 0.53, 0.61],
    'the starting ten: 10 / 13, about 77%' => [10, 0.73, 0.81],
    'twenty times: 20 / 23, about 87%' => [20, 0.84, 0.90],
]);

it('draws a partner seed for seed like any other dinner when the preference is 1', function () {
    $vault = [beefDinner(1, 'White Boy Tacos'), aRecipe(2, name: 'Lentil soup'), aRecipe(3, name: 'Stir fry')];

    for ($seed = 1; $seed <= 200; $seed++) {
        $plain = (new NightPicker(theRules(rawSplitPreference: 1)))->pick(aNight('2026-01-13'), new MealPool($vault), new SeededRandom($seed));
        $paired = (new NightPicker(theRules(rawSplitPreference: 1)))->pick(aNight('2026-01-13'), new MealPool($vault), new SeededRandom($seed), window: bulgogiOnMonday());

        expect($paired->mealName)->toBe($plain->mealName);
    }
});

it('still leaves out a second half past the fridge life when the preference is 1', function () {
    // The dial is how much a pair is wanted; the fridge life is whether the beef keeps.
    $counts = drawCounts(aNight('2026-01-14'), [
        beefDinner(1, 'White Boy Tacos'),
        aRecipe(2, name: 'Lentil soup'),
    ], window: bulgogiOnMonday(), rolls: 300, rawSplitPreference: 1);

    expect($counts)->toBe(['Lentil soup' => 300]);
});
