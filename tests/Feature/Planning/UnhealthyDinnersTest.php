<?php

use App\Enums\CookableBy;
use App\Enums\EffortTier;
use App\Enums\Healthiness;
use App\Models\PlanNight;
use App\Models\Recipe;
use App\Planning\MealPlanner;
use App\Settings\HouseholdSettings;
use Illuminate\Support\Carbon;

/*
 * Unhealthy dinners in a row (MM-48), against the real database: the planner tells the
 * picker which nights already hold one, on this shop and on the shops either side of it,
 * whether a night is drawn with its window, re-rolled, or drawn again after a change.
 *
 * The rule itself is pinned in tests/Unit/Planning/UnhealthyDinnersPickerTest.php.
 *
 * Time is frozen at Sunday 11 January 2026, 8:00 am in Toronto. Sunday's shop feeds
 * Mon 12 to Wed 14 and Wednesday's feeds Thu 15 to Sun 18. Every night is Together on
 * 30 minutes, so every 30-minute recipe fits every night and the stash is closed.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-01-11 08:00:00', 'America/Toronto'));
    theWeekIs();
});

afterEach(fn () => Carbon::setTestNow());

function aRatedDinner(string $name, ?Healthiness $healthiness = null, EffortTier $effort = EffortTier::Workhorse30): Recipe
{
    return Recipe::factory()->create([
        'name' => $name,
        'cookable_by' => CookableBy::Both,
        'effort_tier' => $effort,
        'healthiness' => $healthiness,
    ]);
}

/**
 * Four unhealthy dinners, and four that aren't: one of each other rating and two that
 * nobody has rated.
 */
function aMixedVault(): void
{
    foreach (['Nachos', 'Pizza', 'Burgers', 'Fried chicken'] as $name) {
        aRatedDinner($name, Healthiness::Unhealthy);
    }

    aRatedDinner('Lentil soup', Healthiness::Healthy);
    aRatedDinner('Stir fry', Healthiness::Medium);
    aRatedDinner('Omelette');
    aRatedDinner('Bulgogi');
}

function recipeCalled(string $name): Recipe
{
    return Recipe::query()->where('name', $name)->sole();
}

/**
 * The saved dinners by date, across every plan: "U" for unhealthy, "-" for the rest.
 */
function healthOfTheNights(): string
{
    return PlanNight::query()->with('recipe')->orderBy('date')->get()
        ->map(fn (PlanNight $night) => $night->recipe?->healthiness === Healthiness::Unhealthy ? 'U' : '-')
        ->implode('');
}

it('plans a window with no two unhealthy dinners next to each other', function () {
    aMixedVault();
    $planner = new MealPlanner;
    $seen = [];

    for ($seed = 1; $seed <= 40; $seed++) {
        $planner->planWindow($planner->windowFor(aDate('2026-01-14')), seed: $seed, replan: true);
        $seen[] = healthOfTheNights();
    }

    expect(implode(' ', $seen))->not->toContain('UU')
        // It avoids a row, not unhealthy dinners.
        ->toContain('U');
});

it('counts Wednesday’s dinner for Thursday, on the next shop', function () {
    aMixedVault();
    $planner = new MealPlanner;
    $plan = $planner->planWindow(seed: 1);
    $planner->chooseMeal(theNight($plan, 2), recipeCalled('Nachos'));
    $nextShop = $planner->windowFor(aDate('2026-01-14'));

    for ($seed = 1; $seed <= 25; $seed++) {
        $thursday = $planner->planWindow($nextShop, seed: $seed, replan: true)->nights[0];

        expect($thursday->date->toDateString())->toBe('2026-01-15')
            ->and($thursday->recipe->healthiness)->not->toBe(Healthiness::Unhealthy);
    }
});

it('counts Wednesday’s dinner for Thursday once Wednesday has gone by', function () {
    aMixedVault();
    $planner = new MealPlanner;
    $planner->chooseMeal(theNight($planner->planWindow(seed: 1), 2), recipeCalled('Nachos'));

    // Thursday morning, and Wednesday's shop was never planned.
    Carbon::setTestNow(Carbon::parse('2026-01-15 08:00:00', 'America/Toronto'));

    for ($seed = 1; $seed <= 25; $seed++) {
        $thursday = $planner->planWindow($planner->windowFor(aDate('2026-01-14')), seed: $seed, replan: true)->nights[0];

        expect($thursday->recipe->healthiness)->not->toBe(Healthiness::Unhealthy);
    }
});

it('counts Thursday’s dinner when Wednesday is re-rolled', function () {
    aMixedVault();
    $planner = new MealPlanner;
    $plan = $planner->planWindow(seed: 1);
    $next = $planner->planWindow($planner->windowFor(aDate('2026-01-14')), seed: 1);
    $planner->chooseMeal(theNight($next, 0), recipeCalled('Nachos'));
    $planner->chooseMeal(theNight($plan, 1), recipeCalled('Omelette'));

    for ($seed = 1; $seed <= 25; $seed++) {
        expect($planner->rerollNight(theNight($plan, 2), seed: $seed)->recipe->healthiness)
            ->not->toBe(Healthiness::Unhealthy);
    }
});

it('looks at both neighbours when the night between them is re-rolled', function () {
    // Two in a row are fine here, so either neighbour alone would let a third dinner
    // through. Together they make it three.
    HouseholdSettings::set(HouseholdSettings::KEY_UNHEALTHY_DINNERS_IN_A_ROW, 2);
    aMixedVault();
    $planner = new MealPlanner;
    $plan = $planner->planWindow(seed: 1);
    $planner->chooseMeal(theNight($plan, 0), recipeCalled('Nachos'));
    $planner->chooseMeal(theNight($plan, 2), recipeCalled('Pizza'));
    $unhealthy = 0;

    for ($seed = 1; $seed <= 25; $seed++) {
        expect($planner->rerollNight(theNight($plan, 1), seed: $seed)->recipe->healthiness)
            ->not->toBe(Healthiness::Unhealthy);
    }

    // With Wednesday on something else, a second unhealthy dinner is allowed again.
    $planner->chooseMeal(theNight($plan, 2), recipeCalled('Omelette'));

    for ($seed = 1; $seed <= 25; $seed++) {
        $unhealthy += $planner->rerollNight(theNight($plan, 1), seed: $seed)
            ->recipe->healthiness === Healthiness::Unhealthy ? 1 : 0;
    }

    expect($unhealthy)->toBeGreaterThan(0);
});

it('keeps a locked dinner and plans the nights around it', function () {
    aMixedVault();
    $planner = new MealPlanner;
    $plan = $planner->planWindow(seed: 1);
    $planner->chooseMeal(theNight($plan, 1), recipeCalled('Nachos'), lock: true);

    for ($seed = 1; $seed <= 25; $seed++) {
        $planner->planWindow(seed: $seed, replan: true);

        expect(healthOfTheNights())->toBe('-U-')
            ->and(theNight($plan, 1)->recipe->name)->toBe('Nachos');
    }
});

it('leaves dinners picked by hand in a row where they are', function () {
    aMixedVault();

    aPlannedWindowOf(recipeCalled('Nachos'), recipeCalled('Pizza'), recipeCalled('Burgers'));
    (new MealPlanner)->planWindow(seed: 1);

    expect(healthOfTheNights())->toBe('UUU');
});

it('does not count the dinners it is about to replace', function () {
    aMixedVault();
    aPlannedWindowOf(recipeCalled('Nachos'), recipeCalled('Pizza'), recipeCalled('Burgers'));
    $mondays = [];

    for ($seed = 1; $seed <= 25; $seed++) {
        (new MealPlanner)->planWindow(seed: $seed, replan: true);
        $mondays[] = healthOfTheNights()[0];
    }

    // Tuesday's old dinner was let go first, so Monday can be unhealthy.
    expect($mondays)->toContain('U')->toContain('-');
});

it('looks at the neighbours when a night is drawn again after its time changed', function () {
    aMixedVault();
    $chili = aRatedDinner('Chili', Healthiness::Healthy, EffortTier::Project60);
    $planner = new MealPlanner;

    // This draw has no seed, so it is done often enough that luck can't pass it:
    // half of what fits is unhealthy, or one in 2^15.
    for ($round = 1; $round <= 15; $round++) {
        $plan = $planner->planWindow(seed: $round);
        $planner->chooseMeal(theNight($plan, 0), recipeCalled('Nachos'));
        $planner->setOverride(theNight($plan, 1), timeBudget: EffortTier::Project60);
        $planner->chooseMeal(theNight($plan, 1), $chili);

        $tuesday = $planner->setOverride(theNight($plan, 1), timeBudget: EffortTier::Workhorse30);

        expect($tuesday->recipe->name)->not->toBe('Chili')
            ->and($tuesday->recipe->healthiness)->not->toBe(Healthiness::Unhealthy);

        $plan->delete();
    }
});

it('gives every night a dinner when the vault is all unhealthy', function () {
    foreach (['Nachos', 'Pizza', 'Burgers'] as $name) {
        aRatedDinner($name, Healthiness::Unhealthy);
    }

    (new MealPlanner)->planWindow(seed: 1);

    expect(healthOfTheNights())->toBe('UUU');
});

it('plans as if nothing were rated when the setting is 0', function () {
    aMixedVault();
    $planner = new MealPlanner;
    $dinners = function () use ($planner): array {
        $windows = [];

        for ($seed = 1; $seed <= 25; $seed++) {
            $windows[] = $planner->planWindow(seed: $seed, replan: true)->nights->pluck('recipe_id')->all();
        }

        return $windows;
    };

    $withTheRule = $dinners();
    HouseholdSettings::set(HouseholdSettings::KEY_UNHEALTHY_DINNERS_IN_A_ROW, 0);
    $turnedOff = $dinners();
    Recipe::query()->update(['healthiness' => null]);
    HouseholdSettings::set(HouseholdSettings::KEY_UNHEALTHY_DINNERS_IN_A_ROW, 1);

    expect($turnedOff)->toBe($dinners())
        ->and($withTheRule)->not->toBe($turnedOff);
});
