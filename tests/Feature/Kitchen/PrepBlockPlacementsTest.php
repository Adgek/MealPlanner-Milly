<?php

use App\Enums\CookAssignment;
use App\Enums\EffortTier;
use App\Enums\ProjectDueReason;
use App\Enums\Weekday;
use App\Models\FreezerItem;
use App\Models\KitchenProject;
use App\Models\Plan;
use App\Models\PlanProject;
use App\Planning\MealPlanner;
use App\Settings\HouseholdSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;

/*
 * A due kitchen project lands on the prep block when the window holding that
 * block is planned (MM-12).
 *
 * The clock is Saturday 10 January 2026, 7:00 pm in Toronto: the evening the plan
 * for Sunday's shop goes out. Starting settings: shops on Sunday and Wednesday,
 * prep block Monday 8:00–9:00 pm, so Sunday's shop (Mon 12 – Wed 14) holds Monday
 * 12 January's prep block and Wednesday's (Thu 15 – Sun 18) holds none.
 *
 * Which block and which window are rules with unit tests of their own
 * (tests/Unit/Kitchen); this is the planner writing them down.
 */

beforeEach(function () {
    theKitchenClockSays('2026-01-10 19:00');
    theWeekIs();
});

afterEach(fn () => Carbon::setTestNow());

function aSoupProject(array $attributes = [], ?FreezerItem $item = null, int $portions = 6): KitchenProject
{
    $item ??= FreezerItem::factory()->create(['name' => 'Frozen minestrone', 'portions_left' => 4]);

    return KitchenProject::factory()->producing($item, $portions)->create([
        'name' => 'Big batch minestrone',
        'every_days' => 21,
        'last_done_on' => '2025-12-22',
        ...$attributes,
    ]);
}

function planTheShopOn(string $shoppingDate, bool $replan = false): Plan
{
    $planner = new MealPlanner;

    return $planner->planWindow($planner->windowFor(aDate($shoppingDate)), replan: $replan);
}

/**
 * @return array<string, string>
 */
function theBlockOf(Plan $plan): array
{
    return $plan->projects()->with('project')->get()
        ->mapWithKeys(fn (PlanProject $row) => [$row->project->name => $row->prep_date->toDateString().' '.$row->reason->value])
        ->all();
}

it('puts a project that comes due on the window’s prep block', function () {
    aSoupProject(); // done 22 Dec, every 21 days: due Mon 12 Jan

    expect(theBlockOf(planTheShopOn('2026-01-11')))->toBe(['Big batch minestrone' => '2026-01-12 due']);
});

it('puts a project that has never been done on the first prep block planned', function () {
    KitchenProject::factory()->neverDone()->create(['name' => 'Hummus', 'every_days' => 14]);

    expect(theBlockOf(planTheShopOn('2026-01-11')))->toBe(['Hummus' => '2026-01-12 never_done']);
});

it('leaves a project off a prep block it is not due by, and puts it on the first one it is', function () {
    // Done Wed 7 Jan, every 7 days: due Wed 14, after Monday's block.
    KitchenProject::factory()->create(['name' => 'Chicken stock', 'every_days' => 7, 'last_done_on' => '2026-01-07']);

    expect(theBlockOf(planTheShopOn('2026-01-11')))->toBe([]);

    theKitchenClockSays('2026-01-17 19:00');

    expect(theBlockOf(planTheShopOn('2026-01-18')))->toBe(['Chicken stock' => '2026-01-19 due']);
});

it('places nothing on a window with no prep block', function () {
    KitchenProject::factory()->neverDone()->create(['name' => 'Hummus']);

    expect(theBlockOf(planTheShopOn('2026-01-14')))->toBe([]);
});

it('pulls a project forward when the freezer meal it restocks is low', function () {
    // Done a week ago, every three weeks — but only two portions left, which is the
    // starting warning level.
    $soup = FreezerItem::factory()->create(['name' => 'Frozen minestrone', 'portions_left' => 2]);
    aSoupProject(['last_done_on' => '2026-01-03'], $soup);

    expect(theBlockOf(planTheShopOn('2026-01-11')))->toBe(['Big batch minestrone' => '2026-01-12 stash_low']);
});

it('reads the stash after the window’s own dinners have taken their portions', function () {
    // Three portions: not low. The plan spends one on a 15-minute night, which
    // leaves two — low — so the soup goes on Monday's block.
    $soup = FreezerItem::factory()->create(['name' => 'Frozen minestrone', 'portions_left' => 3]);
    aSoupProject(['last_done_on' => '2026-01-03'], $soup);
    theWeekIs(cook: CookAssignment::Partner, timeBudget: EffortTier::Chaos15);

    $plan = planTheShopOn('2026-01-11');

    expect($soup->fresh()->portions_left)->toBeLessThan(3)
        ->and(theBlockOf($plan))->toBe(['Big batch minestrone' => '2026-01-12 stash_low']);
});

it('follows the warning level in Settings, and never pulls forward at zero', function () {
    $soup = FreezerItem::factory()->create(['name' => 'Frozen minestrone', 'portions_left' => 0]);
    aSoupProject(['last_done_on' => '2026-01-03'], $soup);
    HouseholdSettings::set(HouseholdSettings::KEY_LOW_FREEZER_STASH_PORTIONS, 0);

    expect(theBlockOf(planTheShopOn('2026-01-11')))->toBe([]);
});

it('does not pull a project forward for a freezer meal the household retired', function () {
    $soup = FreezerItem::factory()->create(['name' => 'Frozen minestrone', 'portions_left' => 0]);
    $soup->retire();
    aSoupProject(['last_done_on' => '2026-01-03'], $soup);

    expect(theBlockOf(planTheShopOn('2026-01-11')))->toBe([]);
});

it('follows the prep day in Settings', function () {
    HouseholdSettings::set(HouseholdSettings::KEY_PREP_BLOCK, ['weekday' => Weekday::Friday->value, 'start' => '18:00', 'end' => '19:00']);
    KitchenProject::factory()->neverDone()->create(['name' => 'Hummus']);

    // Friday is in the Wednesday shop's window now, not Sunday's.
    expect(theBlockOf(planTheShopOn('2026-01-11')))->toBe([])
        ->and(theBlockOf(planTheShopOn('2026-01-14')))->toBe(['Hummus' => '2026-01-16 never_done']);
});

it('places nothing on a prep block that has already gone by', function () {
    // Tuesday 13th: the window being cooked out of is planned late, after Monday's block.
    theKitchenClockSays('2026-01-13 09:00');
    KitchenProject::factory()->neverDone()->create(['name' => 'Hummus']);

    expect(theBlockOf(planTheShopOn('2026-01-11')))->toBe([]);
});

it('keeps a project on its block through a re-plan, and takes off one no longer due', function () {
    $hummus = KitchenProject::factory()->neverDone()->create(['name' => 'Hummus']);
    $stock = KitchenProject::factory()->neverDone()->create(['name' => 'Chicken stock']);

    $plan = planTheShopOn('2026-01-11');
    expect(array_keys(theBlockOf($plan)))->toBe(['Chicken stock', 'Hummus']);

    // The household types in that they made stock yesterday.
    $stock->update(['last_done_on' => '2026-01-09', 'every_days' => 7]);

    $plan = planTheShopOn('2026-01-11', replan: true);

    expect(theBlockOf($plan))->toBe(['Hummus' => '2026-01-12 never_done'])
        ->and($hummus->placements()->count())->toBe(1);
});

it('adds a project that became due to a plan already out when it is planned again', function () {
    $plan = planTheShopOn('2026-01-11');
    KitchenProject::factory()->neverDone()->create(['name' => 'Hummus']);

    expect(theBlockOf($plan))->toBe([])
        ->and(theBlockOf(planTheShopOn('2026-01-11')))->toBe(['Hummus' => '2026-01-12 never_done']);
});

it('keeps a project that is done on its block through a re-plan', function () {
    $project = KitchenProject::factory()->neverDone()->create(['name' => 'Hummus']);
    $plan = planTheShopOn('2026-01-11');

    $placement = $plan->projects()->first();
    $placement->update(['done_on' => '2026-01-12']);
    $project->update(['last_done_on' => '2026-01-12']);

    expect(theBlockOf(planTheShopOn('2026-01-11', replan: true)))->toBe(['Hummus' => '2026-01-12 never_done'])
        ->and($plan->projects()->first()->done_on->toDateString())->toBe('2026-01-12');
});

it('puts a project on one upcoming prep block at a time', function () {
    // One shop a week, on Monday: each window is Tue–Mon and holds a Monday — its
    // last night. The next window is planned the evening before its shop, while
    // this Monday's block is still ahead.
    HouseholdSettings::set(HouseholdSettings::KEY_SHOPPING_TIMES, [['weekday' => Weekday::Monday->value, 'time' => '10:00']]);
    KitchenProject::factory()->neverDone()->create(['name' => 'Hummus']);

    $thisWeek = planTheShopOn('2026-01-05'); // Tue 6 – Mon 12
    $nextWeek = planTheShopOn('2026-01-12'); // Tue 13 – Mon 19

    expect(theBlockOf($thisWeek))->toBe(['Hummus' => '2026-01-12 never_done'])
        ->and(theBlockOf($nextWeek))->toBe([]);
});

it('takes a project off the plan when the project is removed', function () {
    $project = KitchenProject::factory()->neverDone()->create(['name' => 'Hummus']);
    $plan = planTheShopOn('2026-01-11');

    $project->delete();

    expect($plan->projects()->count())->toBe(0);
});

it('stores why each project is on the block, as the enum', function () {
    KitchenProject::factory()->neverDone()->create(['name' => 'Hummus']);

    expect(planTheShopOn('2026-01-11')->projects()->first()->reason)->toBe(ProjectDueReason::NeverDone);
});

it('does not keep what a dry run placed', function () {
    KitchenProject::factory()->neverDone()->create(['name' => 'Hummus']);
    $planner = new MealPlanner;

    $planner->previewWindow($planner->windowFor(aDate('2026-01-11')));

    expect(PlanProject::count())->toBe(0);
});

it('says in milly:plan which projects went on the prep block', function () {
    aSoupProject();
    KitchenProject::factory()->neverDone()->create(['name' => 'Hummus']);

    Artisan::call('milly:plan');
    $output = Artisan::output();

    expect($output)->toContain('Prep block Mon 12 Jan: Big batch minestrone (Due Mon 12 Jan), Hummus (Never done before). Their ingredients are on the list.');
});

it('says nothing about a prep block in milly:plan when the window has none', function () {
    KitchenProject::factory()->neverDone()->create(['name' => 'Hummus']);

    Artisan::call('milly:plan --shopping-date=2026-01-14');

    expect(Artisan::output())->not->toContain('Prep block');
});

it('shows in a milly:plan dry run which projects would go on the prep block, and keeps none of them', function () {
    aSoupProject();

    Artisan::call('milly:plan --dry-run');

    expect(Artisan::output())
        ->toContain('Prep block Mon 12 Jan: Big batch minestrone (Due Mon 12 Jan). Their ingredients would be on the list.')
        ->toContain('Dry run: nothing was saved.')
        ->and(PlanProject::count())->toBe(0);
});
