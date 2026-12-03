<?php

use App\Enums\EffortTier;
use App\Enums\NightSelection;
use App\Models\MealHistoryEntry;
use App\Models\Plan;
use App\Models\PlanNight;
use App\Models\Recipe;
use App\Planning\MealPlanner;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/*
 * Catching meal history up (MM-21).
 *
 * Every plan catches history up first, because variety is measured against what
 * the household ate. It used to read every plan night ever written and ask the
 * database about each one in turn, on every plan, so the cost grew for as long as
 * the household used the app. And it ran before the plan's transaction opened, so
 * a plan that then failed still left history behind.
 *
 * Now it asks for the nights with no history row yet and writes them in one
 * statement, inside the transaction that plans the window.
 */

beforeEach(function () {
    // Sunday morning in the kitchen: the shop for Mon 12 to Wed 14.
    Carbon::setTestNow(Carbon::parse('2026-01-11 08:00:00', 'America/Toronto'));
    theWeekIs();
});

afterEach(fn () => Carbon::setTestNow());

/**
 * A household that has been planning for a while: $nights dinners, one a night,
 * in three-night plans ending the night before $before, every one of them already
 * in meal history because earlier plans caught it up. Bulk-written, because a
 * factory call per night would make the test about the factory.
 */
function aHouseholdThatHasCookedFor(int $nights, string $before): void
{
    $recipes = Recipe::factory()->count(12)->create(['effort_tier' => EffortTier::Workhorse30])->pluck('id')->all();
    $first = CarbonImmutable::parse($before, 'UTC')->subDays($nights);
    $stamp = now();
    $planNights = [];
    $history = [];

    for ($offset = 0; $offset < $nights; $offset += 3) {
        $plan = Plan::factory()->window($first->addDays($offset - 1)->toDateString(), min(3, $nights - $offset))->create();

        for ($i = $offset; $i < min($offset + 3, $nights); $i++) {
            $date = $first->addDays($i)->toDateString();
            $recipe = $recipes[$i % count($recipes)];
            $planNights[] = [
                'plan_id' => $plan->id,
                'date' => $date,
                'cook' => 'together',
                'time_budget' => EffortTier::Workhorse30->value,
                'overrides_schedule' => false,
                'selection' => NightSelection::Recipe->value,
                'recipe_id' => $recipe,
                'is_locked' => false,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ];
            $history[] = ['cooked_on' => $date, 'recipe_id' => $recipe, 'created_at' => $stamp, 'updated_at' => $stamp];
        }
    }

    foreach (array_chunk($planNights, 200) as $chunk) {
        DB::table('plan_nights')->insert($chunk);
    }

    foreach (array_chunk($history, 200) as $chunk) {
        DB::table('meal_history')->insert($chunk);
    }
}

/**
 * Every query the callback sends, as SQL.
 *
 * @return array<int, string>
 */
function queriesDuring(callable $callback): array
{
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });

    $callback();

    return $queries;
}

it('catches history up in three queries, however long the household has used the app', function () {
    // A year of dinners already recorded, then last window's three nights
    // (Thu 8 to Sat 10) that have gone by and are not in history yet.
    aHouseholdThatHasCookedFor(360, '2026-01-08');
    $chili = Recipe::factory()->create(['name' => 'Chili']);
    $lastWindow = Plan::factory()->window('2026-01-07', 4)->create();
    foreach (['2026-01-08', '2026-01-09', '2026-01-10', '2026-01-11'] as $date) {
        PlanNight::factory()->for($lastWindow)->on($date)->withRecipe($chili)->create();
    }
    $planner = new MealPlanner;

    expect(MealHistoryEntry::count())->toBe(360);

    $queries = queriesDuring(function () use ($planner, &$recorded) {
        $recorded = $planner->recordPastNightsAsCooked();
    });

    // The kitchen's time zone (which day is today), one question (which past
    // nights have no history row?) and one write. It used to be one
    // firstOrCreate per night ever planned: 363 lookups here, and growing.
    expect($recorded)->toBe(3)
        ->and($queries)->toHaveCount(3)
        ->and($queries[0])->toContain('`settings`')
        ->and($queries[1])->toContain('not exists')
        ->and($queries[2])->toStartWith('insert ignore into `meal_history`')
        ->and(MealHistoryEntry::count())->toBe(363)
        ->and(MealHistoryEntry::where('recipe_id', $chili->id)->pluck('cooked_on')->map->toDateString()->sort()->values()->all())
        ->toBe(['2026-01-08', '2026-01-09', '2026-01-10']);

    // Caught up, it reads the clock, asks once and writes nothing.
    $queries = queriesDuring(function () use ($planner, &$recorded) {
        $recorded = $planner->recordPastNightsAsCooked();
    });

    expect($recorded)->toBe(0)
        ->and($queries)->toHaveCount(2);
});

it('plans a window in the same number of queries after a year of history as after a week', function () {
    // The same vault and the same last window, with and without a year of
    // recorded history behind them. The plan's cost cannot depend on how long
    // the household has been cooking.
    Recipe::factory()->count(8)->create(['effort_tier' => EffortTier::Workhorse30]);
    $chili = Recipe::factory()->create(['name' => 'Chili', 'effort_tier' => EffortTier::Workhorse30]);
    $lastWindow = Plan::factory()->window('2026-01-07', 4)->create();
    foreach (['2026-01-08', '2026-01-09', '2026-01-10', '2026-01-11'] as $date) {
        PlanNight::factory()->for($lastWindow)->on($date)->withRecipe($chili)->create();
    }
    $planner = new MealPlanner;

    $aWeekIn = count(queriesDuring(fn () => $planner->previewWindow(seed: 5)));

    aHouseholdThatHasCookedFor(360, '2026-01-08');
    $aYearIn = queriesDuring(fn () => $planner->previewWindow(seed: 5));

    expect($aYearIn)->toHaveCount($aWeekIn)
        ->and(collect($aYearIn)->filter(fn (string $sql) => str_contains($sql, 'meal_history')))
        // The catch-up's question and its write, and the variety read.
        ->toHaveCount(3);
});

it('leaves no history behind when the plan fails to save', function () {
    Recipe::factory()->count(8)->create(['effort_tier' => EffortTier::Workhorse30]);
    $planner = new MealPlanner;
    $window = $planner->windowFor(aDate('2026-01-11'));
    $planned = $planner->planWindow($window, seed: 1)->nights->mapWithKeys(fn (PlanNight $night) => [
        $night->date->toDateString() => $night->recipe_id,
    ])->all();

    // Wednesday morning: Monday and Tuesday have gone by and are not in history
    // yet. The household re-plans, and writing Wednesday's night fails in MySQL
    // (a foreign key that is not there), partway through the transaction.
    Carbon::setTestNow(Carbon::parse('2026-01-14 08:00:00', 'America/Toronto'));
    $failing = true;
    PlanNight::saving(function (PlanNight $night) use (&$failing) {
        if ($failing && $night->date->toDateString() === '2026-01-14') {
            $night->plan_id = 999_999;
        }
    });

    expect(fn () => $planner->planWindow($window, seed: 99, replan: true))
        ->toThrow(QueryException::class);

    // Nothing from the failed plan survives: not the history it caught up, and
    // not the night it was writing.
    expect(MealHistoryEntry::count())->toBe(0)
        ->and(PlanNight::query()->orderBy('date')->get()->mapWithKeys(fn (PlanNight $night) => [
            $night->date->toDateString() => $night->recipe_id,
        ])->all())->toBe($planned);

    // The next plan that does save catches the two nights up.
    $failing = false;
    $planner->planWindow($window, seed: 99, replan: true);

    expect(MealHistoryEntry::pluck('cooked_on')->map->toDateString()->sort()->values()->all())
        ->toBe(['2026-01-12', '2026-01-13']);
});

it('counts a night as history from midnight on the kitchen clock, not before', function () {
    $chili = Recipe::factory()->create(['name' => 'Chili']);
    $plan = Plan::factory()->window('2026-01-13')->create();
    PlanNight::factory()->for($plan)->on('2026-01-14')->withRecipe($chili)->create();
    $planner = new MealPlanner;

    // A second before midnight in Toronto, which is 04:59:59 on the 15th in UTC.
    // Tonight can still be swapped, so it is not history yet.
    Carbon::setTestNow(Carbon::parse('2026-01-14 23:59:59', 'America/Toronto'));

    expect($planner->recordPastNightsAsCooked())->toBe(0)
        ->and($planner->recordPastNightsAsCooked(Carbon::parse('2026-01-15 04:59:59', 'UTC')))->toBe(0)
        ->and(MealHistoryEntry::count())->toBe(0);

    // Midnight in Toronto: the 14th has gone by.
    Carbon::setTestNow(Carbon::parse('2026-01-15 00:00:00', 'America/Toronto'));

    expect($planner->recordPastNightsAsCooked())->toBe(1)
        ->and(MealHistoryEntry::sole()->cooked_on->toDateString())->toBe('2026-01-14');
});

it('records both nights when a hand-pick put one recipe on two nights of a window', function () {
    // MM-19: a hand-pick may repeat a meal in a window. History is one row per
    // recipe per night, so two nights are two rows.
    Recipe::factory()->count(6)->create(['effort_tier' => EffortTier::Workhorse30]);
    $chili = Recipe::factory()->create(['name' => 'Chili', 'effort_tier' => EffortTier::Workhorse30]);
    $pasta = Recipe::factory()->create(['name' => 'Pasta', 'effort_tier' => EffortTier::Workhorse30]);
    $planner = new MealPlanner;
    $nights = $planner->planWindow(seed: 1)->nights;
    $planner->chooseMeal($nights[0], $chili, lock: true);
    $planner->chooseMeal($nights[1], $chili, lock: true);
    $planner->chooseMeal($nights[2], $pasta, lock: true);

    Carbon::setTestNow(Carbon::parse('2026-01-15 08:00:00', 'America/Toronto'));

    expect($planner->recordPastNightsAsCooked())->toBe(3)
        ->and(MealHistoryEntry::where('recipe_id', $chili->id)->pluck('cooked_on')->map->toDateString()->sort()->values()->all())
        ->toBe(['2026-01-12', '2026-01-13']);
});

it('writes one row when two plans hold the same dinner on the same night', function () {
    // Older data can have two rows for a date (MM-6 stopped new ones). One
    // dinner is one history row, and the duplicate does not fail the write.
    $chili = Recipe::factory()->create(['name' => 'Chili']);
    PlanNight::factory()->for(Plan::factory()->window('2026-01-07'))->on('2026-01-09')->withRecipe($chili)->create();
    PlanNight::factory()->for(Plan::factory()->window('2026-01-08'))->on('2026-01-09')->withRecipe($chili)->create();

    expect((new MealPlanner)->recordPastNightsAsCooked())->toBe(1)
        ->and(MealHistoryEntry::sole()->cooked_on->toDateString())->toBe('2026-01-09');
});

it('still leaves freezer nights and nights off out of history', function () {
    // MM-18 reads the stash's recency from the nights holding portions, so a
    // freezer night is not a history row. A night off has no dinner to record.
    $plan = Plan::factory()->window('2026-01-07')->create();
    PlanNight::factory()->for($plan)->on('2026-01-08')->withFreezerItem()->create();
    PlanNight::factory()->for($plan)->on('2026-01-09')->nightOff()->create();
    PlanNight::factory()->for($plan)->on('2026-01-10')->withRecipe()->create();

    expect((new MealPlanner)->recordPastNightsAsCooked())->toBe(1)
        ->and(MealHistoryEntry::sole()->cooked_on->toDateString())->toBe('2026-01-10');
});
