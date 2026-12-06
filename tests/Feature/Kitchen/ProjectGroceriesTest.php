<?php

use App\Enums\CookableBy;
use App\Enums\EffortTier;
use App\Grocery\GroceryListBuilder;
use App\Kitchen\KitchenProjects;
use App\Models\FreezerItem;
use App\Models\KitchenProject;
use App\Models\PlanGroceryItem;
use App\Models\Recipe;
use App\Planning\MealPlanner;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;

/*
 * A project on the prep block puts its ingredients on the grocery list of the
 * window that holds the block (MM-12), merged with the dinners' by MM-7's key.
 *
 * Saturday 10 January 2026, 7:00 pm in Toronto, starting settings: Sunday's shop
 * buys Mon 12 – Wed 14 and Monday's prep block.
 */

beforeEach(function () {
    theKitchenClockSays('2026-01-10 19:00');
    theWeekIs();
});

afterEach(fn () => Carbon::setTestNow());

function theMinestroneProject(array $attributes = []): KitchenProject
{
    $project = KitchenProject::factory()
        ->producing(FreezerItem::factory()->create(['name' => 'Frozen minestrone', 'portions_left' => 4]), 6)
        ->create(['name' => 'Big batch minestrone', 'every_days' => 21, 'last_done_on' => null, ...$attributes]);

    foreach ([['Carrots', 4, null, 'Produce'], ['Cannellini beans', 2, 'can', 'Canned'], ['Garlic', 2, 'clove', 'Produce']] as [$name, $quantity, $unit, $section]) {
        $project->ingredients()->create(['name' => $name, 'quantity' => $quantity, 'unit' => $unit, 'store_section' => $section]);
    }

    return $project;
}

function aDinnerWithGarlic(): Recipe
{
    $recipe = Recipe::factory()->create(['name' => 'Beef Bulgogi', 'cookable_by' => CookableBy::Both, 'effort_tier' => EffortTier::Workhorse30]);
    $recipe->ingredients()->create(['name' => 'Garlic', 'quantity' => 3, 'unit' => 'clove', 'store_section' => 'Produce']);

    return $recipe;
}

function theLine(string $name): ?PlanGroceryItem
{
    return PlanGroceryItem::query()->firstWhere('name', $name);
}

it('puts a project’s ingredients on the list for the shop that buys its prep block', function () {
    theMinestroneProject();

    $plan = aPlannedWindowOf(aDinnerWithGarlic());

    expect(theLine('Carrots')?->plan_id)->toBe($plan->id)
        ->and(theLine('Carrots')->meals)->toBe(['Mon prep: Big batch minestrone'])
        ->and(theLine('Cannellini beans')->quantity)->toBe(2.0)
        // Merged with the dinner's garlic by name and unit, amounts added (MM-7).
        ->and(theLine('Garlic')->quantity)->toBe(5.0)
        ->and(theLine('Garlic')->meals)->toBe(['Beef Bulgogi', 'Mon prep: Big batch minestrone']);
});

it('leaves a project’s ingredients off a window with no prep block', function () {
    theMinestroneProject();
    $planner = new MealPlanner;

    $planner->planWindow($planner->windowFor(aDate('2026-01-14')));

    expect(PlanGroceryItem::query()->where('name', 'Carrots')->exists())->toBeFalse();
});

it('leaves a project that is not due off the list', function () {
    theMinestroneProject(['last_done_on' => '2026-01-05']);

    aPlannedWindowOf(aDinnerWithGarlic());

    expect(theLine('Carrots'))->toBeNull()
        ->and(theLine('Garlic')->quantity)->toBe(3.0);
});

it('keeps the ingredients on the list once the project is done: they were bought for it', function () {
    theMinestroneProject();
    $plan = aPlannedWindowOf(aDinnerWithGarlic());
    $stamped = $plan->fresh()->grocery_list_changed_at;

    theKitchenClockSays('2026-01-12 20:30');
    (new KitchenProjects)->markDone($plan->projects()->first());

    $list = (new GroceryListBuilder)->currentFor($plan->fresh());

    expect($list->lineFor('Carrots', null))->not->toBeNull()
        ->and((new GroceryListBuilder)->isStale($plan->fresh()))->toBeFalse()
        // Nothing moved, so no "the plan changed after the shop" warning.
        ->and($plan->fresh()->grocery_list_changed_at?->toIso8601String())->toBe($stamped?->toIso8601String());
});

it('brings the list up to date when a project’s ingredients are edited', function () {
    $project = theMinestroneProject();
    $plan = aPlannedWindowOf(aDinnerWithGarlic());

    $project->ingredients()->create(['name' => 'Small pasta', 'quantity' => 200, 'unit' => 'g', 'store_section' => 'Dry goods']);

    expect((new GroceryListBuilder)->isStale($plan->fresh()))->toBeTrue()
        ->and((new GroceryListBuilder)->currentFor($plan->fresh())->lineFor('Small pasta', 'g'))->not->toBeNull();
});

it('keeps a tick on a project’s line through a re-roll', function () {
    theMinestroneProject();
    $plan = aPlannedWindowOf(aDinnerWithGarlic());
    theLine('Carrots')->check();

    (new MealPlanner)->rerollNight(theNight($plan, 1));

    expect(theLine('Carrots')->checked)->toBeTrue();
});

it('takes a removed project’s ingredients off the list', function () {
    $project = theMinestroneProject();
    $plan = aPlannedWindowOf(aDinnerWithGarlic());

    $project->delete();

    expect((new GroceryListBuilder)->currentFor($plan->fresh())->lineFor('Carrots', null))->toBeNull();
});

it('prints the project’s ingredients in milly:groceries, with the prep block they are for', function () {
    theMinestroneProject();
    aPlannedWindowOf(aDinnerWithGarlic());

    Artisan::call('milly:groceries');
    $output = Artisan::output();

    expect($output)->toContain('[ ] Carrots — 4 (Mon prep: Big batch minestrone)')
        ->toContain('[ ] Cannellini beans — 2 can (Mon prep: Big batch minestrone)')
        ->toContain('[ ] Garlic — 5 clove (Beef Bulgogi, Mon prep: Big batch minestrone)');
});

it('carries the project’s ingredients in the plain text the Slack post uses', function () {
    theMinestroneProject();
    $plan = aPlannedWindowOf(aDinnerWithGarlic());

    expect((new GroceryListBuilder)->textFor($plan->fresh()))->toContain('Carrots — 4 (Mon prep: Big batch minestrone)');
});
