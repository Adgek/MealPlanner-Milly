<?php

use App\Enums\CookAssignment;
use App\Enums\EffortTier;
use App\Enums\NightSelection;
use App\Grocery\GroceryList;
use App\Grocery\GroceryListBuilder;
use App\Grocery\IngredientNeed;
use App\Models\Plan;
use App\Models\PlanGroceryItem;
use App\Models\PlanNight;
use App\Models\Recipe;
use App\Planning\MealPlanner;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

/*
 * A failure building the grocery list cannot undo a meal change (MM-24).
 *
 * The planner used to make the list again inside its own transaction, so an
 * exception while the list was written rolled back the dinner the household had
 * just chosen. The list is derived and can be stale for a moment; the dinner is
 * the household's choice and cannot be lost to it.
 *
 * aListThatCannotBeMade() (tests/Pest.php) stands in for any failure while the
 * list is written. The arithmetic that used to fail for real is in
 * GroceryAmountTest.
 *
 * Time is frozen at Sunday 11 January 2026, a shopping day: the next window is
 * Mon 12 to Wed 14.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-01-11 08:00:00', 'America/Toronto'));
    theWeekIs();
});

afterEach(fn () => Carbon::setTestNow());

/**
 * A window planned by a planner whose list works, so the plan and its list are
 * there before the failing change is made.
 */
function aWindowPlannedWithAWorkingList(): Plan
{
    Recipe::factory()->count(4)->create(['effort_tier' => EffortTier::Workhorse30]);

    return (new MealPlanner)->planWindow();
}

/**
 * A dinner with an ingredient of its own, so a list that moved would show it.
 * The name is the factory's, because a recipe's name is unique.
 */
function aDinnerWithAnIngredient(string $ingredient = 'Cumin'): Recipe
{
    $recipe = Recipe::factory()->create(['effort_tier' => EffortTier::Workhorse30]);
    $recipe->ingredients()->create(['name' => $ingredient, 'quantity' => 1, 'unit' => 'tsp', 'store_section' => 'Pantry']);

    return $recipe;
}

/**
 * A planner whose grocery list cannot be made.
 */
function aPlannerWhoseListFails(): MealPlanner
{
    return new MealPlanner(groceries: aListThatCannotBeMade());
}

it('saves a planned window even though its list cannot be made', function () {
    Recipe::factory()->count(4)->create(['effort_tier' => EffortTier::Workhorse30]);

    $plan = aPlannerWhoseListFails()->planWindow();

    expect(Plan::query()->count())->toBe(1)
        ->and($plan->nights)->toHaveCount(3)
        ->and($plan->nights->every(fn (PlanNight $night) => $night->selection === NightSelection::Recipe))
        ->toBeTrue();
});

it('keeps the dinner a re-roll chose when the list cannot be made', function () {
    $plan = aWindowPlannedWithAWorkingList();
    $night = $plan->nights->first();
    $before = $night->recipe_id;

    aPlannerWhoseListFails()->rerollNight($night);

    expect($night->fresh()->recipe_id)->not->toBe($before)
        ->and($night->fresh()->selection)->toBe(NightSelection::Recipe);
});

it('keeps a meal chosen by hand, and its lock, when the list cannot be made', function () {
    $plan = aWindowPlannedWithAWorkingList();
    $night = $plan->nights->first();
    $chosen = aDinnerWithAnIngredient();

    aPlannerWhoseListFails()->chooseMeal($night, $chosen);

    expect($night->fresh()->recipe_id)->toBe($chosen->getKey())
        ->and($night->fresh()->is_locked)->toBeFalse();

    $lockedNight = $plan->nights->last();
    $other = aDinnerWithAnIngredient();

    aPlannerWhoseListFails()->chooseMeal($lockedNight, $other, lock: true);

    expect($lockedNight->fresh()->recipe_id)->toBe($other->getKey())
        ->and($lockedNight->fresh()->is_locked)->toBeTrue();
});

it('keeps a night off when the list cannot be made', function () {
    $plan = aWindowPlannedWithAWorkingList();
    $night = $plan->nights->first();

    aPlannerWhoseListFails()->setOverride($night, cook: CookAssignment::Nobody, note: 'Out for dinner');

    expect($night->fresh()->cook)->toBe(CookAssignment::Nobody)
        ->and($night->fresh()->overrides_schedule)->toBeTrue();
});

it('keeps the week’s cook back on a night when the override is cleared and the list cannot be made', function () {
    $plan = aWindowPlannedWithAWorkingList();
    $night = $plan->nights->first();
    (new MealPlanner)->setOverride($night, cook: CookAssignment::Nobody);

    aPlannerWhoseListFails()->clearOverride($night->fresh());

    expect($night->fresh()->cook)->toBe(CookAssignment::Together)
        ->and($night->fresh()->overrides_schedule)->toBeFalse();
});

it('leaves the stored list as it was last made, not half-written', function () {
    $plan = aWindowPlannedWithAWorkingList();
    $night = $plan->nights->first();
    $lines = fn () => PlanGroceryItem::query()
        ->where('plan_id', $plan->getKey())
        ->orderBy('id')
        ->get(['name', 'quantity', 'unit', 'merge_key'])
        ->toArray();
    $before = $lines();

    aPlannerWhoseListFails()->chooseMeal($night, aDinnerWithAnIngredient());

    expect($lines())->toBe($before);
});

it('makes the list again for the next reader once it can be made', function () {
    $plan = aWindowPlannedWithAWorkingList();
    $night = $plan->nights->first();

    aPlannerWhoseListFails()->chooseMeal($night, aDinnerWithAnIngredient());

    $groceries = new GroceryListBuilder;

    expect($groceries->isStale($plan->fresh()))->toBeTrue();

    $groceries->currentFor($plan->fresh());

    expect($groceries->isStale($plan->fresh()))->toBeFalse();
});

it('keeps a dinner change made inside the caller’s own transaction when the list cannot be made', function () {
    // Retirement (MM-15) re-picks inside its own transaction, so the planner's
    // list step runs nested in it. The dinner must survive that too.
    $plan = aWindowPlannedWithAWorkingList();
    $night = $plan->nights->first();
    $chosen = aDinnerWithAnIngredient();

    DB::transaction(fn () => aPlannerWhoseListFails()->chooseMeal($night, $chosen));

    expect($night->fresh()->recipe_id)->toBe($chosen->getKey());
});

/**
 * A list whose write fails part way: its first line goes in, and the second
 * cannot be stored (100 billion pounds is past decimal(12,2)). Nothing else about
 * the list is changed, so the only thing under test is the real rebuild's write.
 */
function aListThatFailsPartWayThroughItsWrite(): GroceryListBuilder
{
    return new class extends GroceryListBuilder
    {
        public function previewFor(Plan $plan): GroceryList
        {
            return $this->merge()->merge([
                new IngredientNeed('Cumin', 1, 'tsp', 'Meat'),
                new IngredientNeed('Overflow', 100000000000, 'lb', 'Pantry'),
            ]);
        }
    };
}

it('leaves the stored rows exactly as they were when the list fails part way through its write', function () {
    // Not the stand-in that throws before any write: this is the real rebuild,
    // which has already inserted one line when the second one fails.
    $plan = aPlannedWindowOf(
        aDinnerWithAnIngredient('Garlic'),
        aDinnerWithAnIngredient('Lemon'),
        aDinnerWithAnIngredient('Rice'),
    );
    PlanGroceryItem::query()->where('plan_id', $plan->getKey())->orderBy('id')->first()
        ->update(['checked' => true, 'checked_at' => now()]);

    $stored = fn () => PlanGroceryItem::query()
        ->where('plan_id', $plan->getKey())
        ->orderBy('id')
        ->get(['id', 'name', 'quantity', 'unit', 'merge_key', 'checked', 'meals'])
        ->toArray();
    $before = $stored();
    $night = $plan->nights->first();
    $chosen = aDinnerWithAnIngredient('Mint');

    // Count the writes the rebuild attempts, so the test shows the failure really
    // came after a write rather than before any. Counted before each statement
    // runs: DB::listen only hears the statements that succeed.
    $writes = 0;
    DB::beforeExecuting(function (string $sql) use (&$writes) {
        if (str_starts_with(strtolower($sql), 'insert into `plan_grocery_items`')) {
            $writes++;
        }
    });

    (new MealPlanner(groceries: aListThatFailsPartWayThroughItsWrite()))->chooseMeal($night, $chosen);

    expect($writes)->toBeGreaterThanOrEqual(2)
        ->and($stored())->toBe($before)
        ->and($night->fresh()->recipe_id)->toBe($chosen->getKey());
});

it('rethrows a true deadlock inside the caller’s transaction, so the caller rolls the whole change back', function () {
    // MySQL 1213: the database has already rolled the caller's transaction back.
    // Carrying on would commit the caller without the rest of its work.
    $plan = aWindowPlannedWithAWorkingList();
    $night = $plan->nights->first();
    $chosen = aDinnerWithAnIngredient();
    $deadlocked = new MealPlanner(groceries: aListWhoseWriteFails(aMysqlError(
        1213,
        '40001',
        'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction',
    )));

    expect(fn () => DB::transaction(fn () => $deadlocked->chooseMeal($night, $chosen)))
        ->toThrow(DeadlockException::class)
        ->and($night->fresh()->recipe_id)->not->toBe($chosen->getKey());
});

it('reports a lock-wait timeout inside the caller’s transaction and keeps the change (1205 is not a deadlock)', function () {
    // MySQL 1205 rolls back only the statement, and innodb_rollback_on_timeout is
    // off here, so the caller's transaction is still good and must be kept. Laravel
    // nonetheless classes 1205 as a concurrency error and rethrows it as a
    // DeadlockException when the rebuild is nested.
    Exceptions::fake();

    $plan = aWindowPlannedWithAWorkingList();
    $night = $plan->nights->first();
    $chosen = aDinnerWithAnIngredient();
    $timedOut = new MealPlanner(groceries: aListWhoseWriteFails(aMysqlError(
        1205,
        'HY000',
        'SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction',
    )));

    DB::transaction(fn () => $timedOut->chooseMeal($night, $chosen));

    expect($night->fresh()->recipe_id)->toBe($chosen->getKey());
    Exceptions::assertReported(fn (DeadlockException $failure) => str_contains($failure->getMessage(), 'Lock wait timeout'));
});
