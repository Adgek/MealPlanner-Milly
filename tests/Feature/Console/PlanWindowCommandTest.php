<?php

use App\Enums\CookableBy;
use App\Enums\CookAssignment;
use App\Enums\EffortTier;
use App\Enums\NightSelection;
use App\Enums\Weekday;
use App\Models\CookScheduleNight;
use App\Models\FreezerItem;
use App\Models\Plan;
use App\Models\PlanNight;
use App\Models\Recipe;
use App\Planning\MealPlanner;
use App\Settings\HouseholdSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;

/*
 * The command is MM-6's "done when": it prints the next window's plan from the
 * current data. The picking rules themselves are unit-tested (tests/Unit); this is
 * about the command saying what it did, and not saving anything on a dry run.
 *
 * Time is frozen at Sunday 11 January 2026, so the next window is Mon 12 to Wed 14.
 *
 * The whole output is captured and asserted against, rather than Laravel's
 * expectsOutputToContain: several of the things worth checking land on one line of
 * a table, and that matcher only credits one expectation per line written.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-01-11 08:00:00', 'America/Toronto'));
    theWeekIs();
});

afterEach(fn () => Carbon::setTestNow());

/**
 * @return array{0: int, 1: string} the exit code and everything it printed
 */
function plannedWith(string $arguments = ''): array
{
    $status = Artisan::call(trim('milly:plan '.$arguments));

    return [$status, Artisan::output()];
}

it('prints the next window and saves it', function () {
    Recipe::factory()->count(5)->create([
        'cookable_by' => CookableBy::Both,
        'effort_tier' => EffortTier::Workhorse30,
    ]);

    [$status, $output] = plannedWith();

    expect($status)->toBe(0)
        ->and($output)->toContain('Shopping Sun 11 Jan')
        ->and($output)->toContain('3 nights: Mon 12 Jan to Wed 14 Jan')
        ->and($output)->toContain('Mon 12 Jan')
        ->and($output)->toContain('Tue 13 Jan')
        ->and($output)->toContain('Wed 14 Jan')
        ->and($output)->toContain('Together')
        ->and($output)->toContain('30-min workhorse')
        ->and($output)->toContain('Saved.')
        ->and(Plan::count())->toBe(1)
        ->and(PlanNight::whereNotNull('recipe_id')->count())->toBe(3);
});

it('prints the dinners it chose', function () {
    theWeekIs([Weekday::Monday->value => [CookAssignment::Me, EffortTier::Project60]], CookAssignment::Nobody);
    Recipe::factory()->create([
        'name' => 'Chili',
        'cookable_by' => CookableBy::Me,
        'effort_tier' => EffortTier::Project60,
    ]);

    [, $output] = plannedWith();

    expect($output)->toContain('Chili');
});

it('calls the cooks by the household’s own names', function () {
    // MM-4 put the cooks' names in Settings, and decided that anything showing a
    // cook to a person reads them from there. The plan is the first thing that
    // does, so renaming a cook has to rename them in this table.
    HouseholdSettings::set(HouseholdSettings::KEY_COOK_NAMES, ['me' => 'Adrian', 'partner' => 'Milly']);
    theWeekIs([
        Weekday::Monday->value => [CookAssignment::Me, EffortTier::Workhorse30],
        Weekday::Tuesday->value => [CookAssignment::Partner, EffortTier::Chaos15],
    ], CookAssignment::Nobody);
    Recipe::factory()->count(4)->create([
        'cookable_by' => CookableBy::Both,
        'effort_tier' => EffortTier::Chaos15,
    ]);

    [, $output] = plannedWith();

    expect($output)->toContain('Adrian')
        ->and($output)->toContain('Milly')
        ->and($output)->not->toContain('Partner');
});

it('prints a freezer meal as coming out of the freezer', function () {
    theWeekIs([Weekday::Monday->value => [CookAssignment::Partner, EffortTier::Chaos15]], CookAssignment::Nobody);
    FreezerItem::factory()->portions(3)->create(['name' => 'Frozen minestrone']);

    [, $output] = plannedWith();

    expect($output)->toContain('Frozen minestrone (from the freezer)');
});

it('prints a night off with the household’s own reason', function () {
    theWeekIs([Weekday::Monday->value => [CookAssignment::Me, EffortTier::Workhorse30]], CookAssignment::Nobody, EffortTier::Chaos15);
    Recipe::factory()->create(['cookable_by' => CookableBy::Me, 'effort_tier' => EffortTier::Workhorse30]);
    $planner = new MealPlanner;
    $planner->setOverride($planner->planWindow()->nights[1], note: 'At her parents’');

    [, $output] = plannedWith();

    expect($output)->toContain('Nobody cooking — At her parents’');
});

it('warns about the nights nothing fits, and still saves the rest', function () {
    theWeekIs([Weekday::Monday->value => [CookAssignment::Me, EffortTier::Project60]], CookAssignment::Partner);
    // Nothing my partner would make on her own, so Tuesday and Wednesday are stuck.
    Recipe::factory()->create([
        'name' => 'Chili',
        'cookable_by' => CookableBy::Me,
        'effort_tier' => EffortTier::Project60,
    ]);

    [$status, $output] = plannedWith();

    expect($status)->toBe(0)
        ->and($output)->toContain('Nothing fits')
        ->and($output)->toContain('not tagged for Partner')
        ->and($output)->toContain('2 night(s) have nothing that fits')
        ->and($output)->toContain('The rest of the plan stands')
        // Chili still got planned.
        ->and($output)->toContain('Chili')
        ->and(PlanNight::where('selection', NightSelection::NothingFits->value)->count())->toBe(2)
        ->and(PlanNight::whereNotNull('recipe_id')->count())->toBe(1);
});

it('saves nothing on a dry run', function () {
    Recipe::factory()->count(5)->create(['effort_tier' => EffortTier::Workhorse30]);

    [$status, $output] = plannedWith('--dry-run');

    expect($status)->toBe(0)
        ->and($output)->toContain('Dry run: nothing was saved.')
        ->and($output)->not->toContain('Saved.')
        ->and(Plan::count())->toBe(0)
        ->and(PlanNight::count())->toBe(0);
});

it('comes out the same way twice for the same seed', function () {
    Recipe::factory()->count(8)->create(['effort_tier' => EffortTier::Workhorse30]);

    [, $first] = plannedWith('--dry-run --seed=2026');
    [, $again] = plannedWith('--dry-run --seed=2026');
    [, $different] = plannedWith('--dry-run --seed=1999');

    expect($again)->toBe($first)
        ->and($different)->not->toBe($first);
});

it('plans a named shopping day instead of the next one', function () {
    Recipe::factory()->count(6)->create(['effort_tier' => EffortTier::Workhorse30]);

    [$status, $output] = plannedWith('--shopping-date=2026-01-14');

    expect($status)->toBe(0)
        ->and($output)->toContain('Shopping Wed 14 Jan')
        ->and($output)->toContain('4 nights: Thu 15 Jan to Sun 18 Jan')
        ->and(Plan::sole()->shopping_date->toDateString())->toBe('2026-01-14');
});

it('leaves a planned window alone unless it is told to re-plan', function () {
    Recipe::factory()->count(8)->create(['effort_tier' => EffortTier::Workhorse30]);
    $planner = new MealPlanner;
    $before = $planner->planWindow(seed: 1)->nights->pluck('recipe_id')->all();

    plannedWith();

    expect(Plan::sole()->nights->pluck('recipe_id')->all())->toBe($before);

    plannedWith('--replan --seed=77');

    expect(Plan::sole()->nights->pluck('recipe_id')->all())->not->toBe($before);
});

it('keeps a locked night when it re-plans', function () {
    Recipe::factory()->count(8)->create(['effort_tier' => EffortTier::Workhorse30]);
    $planner = new MealPlanner;
    $locked = $planner->lockNight($planner->planWindow(seed: 1)->nights[1]);
    $lockedRecipe = $locked->recipe_id;

    plannedWith('--replan --seed=55');

    expect($locked->refresh()->recipe_id)->toBe($lockedRecipe)
        ->and($locked->is_locked)->toBeTrue();
});

it('marks the nights that depart from the normal week', function () {
    Recipe::factory()->count(6)->create(['effort_tier' => EffortTier::Chaos15]);
    $planner = new MealPlanner;
    $planner->setOverride($planner->planWindow()->nights[0], cook: CookAssignment::Nobody, note: 'Out for dinner');

    [, $output] = plannedWith();

    // MM-20 review: the reason is the household's, and the Dinner column
    // already says it ("Nobody cooking — Out for dinner"). Printed in the Note
    // column too, it read twice on one row.
    expect($output)->toContain('Nobody *')
        ->and($output)->toContain('Nobody cooking — Out for dinner')
        ->and(substr_count($output, 'Out for dinner'))->toBe(1);
});

it('still stars the reason for a one-off change on a night somebody cooks', function () {
    Recipe::factory()->count(6)->create(['effort_tier' => EffortTier::Workhorse30]);
    $planner = new MealPlanner;
    $planner->setOverride($planner->planWindow()->nights[0], note: 'Kids at their grandparents’');

    [, $output] = plannedWith();

    expect($output)->toContain('* Kids at their grandparents’');
});

it('counts one night as one night', function () {
    // MM-20 review: a window of one night printed "1 nights".
    HouseholdSettings::set(HouseholdSettings::KEY_SHOPPING_TIMES, [
        ['weekday' => 'sunday', 'time' => '10:00'],
        ['weekday' => 'monday', 'time' => '17:30'],
    ]);
    Recipe::factory()->count(3)->create(['effort_tier' => EffortTier::Workhorse30]);

    [, $output] = plannedWith();

    expect($output)->toContain('Shopping Sun 11 Jan — 1 night: Mon 12 Jan')
        ->and($output)->not->toContain('1 nights')
        ->and($output)->not->toContain('to Mon 12 Jan');
});

it('fails with a readable message when the weekly schedule is incomplete', function () {
    CookScheduleNight::query()->where('weekday', Weekday::Sunday->value)->delete();
    Recipe::factory()->count(3)->create();

    [$status, $output] = plannedWith();

    expect($status)->toBe(1)
        ->and($output)->toContain('The weekly cook schedule has no Sunday')
        ->and(Plan::count())->toBe(0);
});

it('refuses a shopping date that is not written YYYY-MM-DD, and says how to write one', function (string $option, string $named) {
    // MM-20: "tomorrow" was accepted, and "05/01/2026" planned the 1st of May —
    // PHP reads slashes US-style. Only a string it could not read at all was
    // refused. Now anything but a real calendar date is refused, out loud, and
    // nothing is planned.
    Recipe::factory()->count(3)->create();

    //
    // The flag with no date at all is refused too (MM-20 review): it used to
    // read as "no flag" and plan the next window.
    [$status, $output] = plannedWith($option);

    expect($status)->toBe(1)
        ->and($output)->toContain('--shopping-date takes a date written YYYY-MM-DD, like 2026-01-14')
        ->and($output)->toContain($named)
        ->and($output)->not->toContain('Shopping ')
        ->and(Plan::count())->toBe(0);
})->with([
    'a word' => ['--shopping-date=tomorrow', '"tomorrow" is not one'],
    'US-style slashes' => ['--shopping-date=05/01/2026', '"05/01/2026" is not one'],
    'a day the month does not have' => ['--shopping-date=2026-02-30', '"2026-02-30" is not one'],
    'not a date at all' => ['--shopping-date=not-a-date', '"not-a-date" is not one'],
    'the flag with no date' => ['--dry-run --shopping-date', 'and none was given'],
    'the flag with an empty date' => ['--shopping-date=', 'and none was given'],
]);

it('prints the time the picker allowed on a capped solo night, and the time it was capped from', function () {
    // MM-20: a 60-minute Monday my partner is on her own for printed as
    // "60-min+ project" — while the picker only allowed 15 minutes, which is the
    // only reason the freezer meal could land on it.
    theWeekIs([Weekday::Monday->value => [CookAssignment::Partner, EffortTier::Project60]], CookAssignment::Nobody);
    FreezerItem::factory()->portions(3)->create(['name' => 'Frozen minestrone']);

    [, $output] = plannedWith();

    expect($output)->toContain('Frozen minestrone (from the freezer)')
        ->and($output)->toContain('15-min chaos (capped from 60-min+ project)')
        // The week's hour appears only as what it was capped from.
        ->and(substr_count($output, '60-min+ project'))->toBe(1);
});

it('prints no time for a night nobody cooks', function () {
    theWeekIs([Weekday::Monday->value => [CookAssignment::Me, EffortTier::Workhorse30]], CookAssignment::Nobody, EffortTier::Project60);
    Recipe::factory()->create(['cookable_by' => CookableBy::Me, 'effort_tier' => EffortTier::Workhorse30]);

    [, $output] = plannedWith();

    expect($output)->toContain('30-min workhorse')
        ->and($output)->not->toContain('60-min+ project');
});

it('prints the planner’s note on a night that also has the household’s reason', function () {
    // MM-20: the household's override note was printed instead of the
    // planner's, so "Kept Quick pasta: nothing else fits." vanished on exactly
    // the night the household had changed.
    theWeekIs([], CookAssignment::Partner, EffortTier::Chaos15);
    Recipe::factory()->count(3)->sequence(
        ['name' => 'Quick pasta'],
        ['name' => 'Pupusas'],
        ['name' => 'Rice and beans'],
    )->create([
        'cookable_by' => CookableBy::Partner,
        'effort_tier' => EffortTier::Chaos15,
    ]);
    $planner = new MealPlanner;
    $plan = $planner->planWindow(seed: 1);
    $planner->setOverride(theNight($plan, 0), note: 'Adrian at football');
    $planner->rerollNight(theNight($plan, 0));
    $kept = theNight($plan, 0)->load('recipe')->recipe->name;

    [, $output] = plannedWith();

    expect($output)->toContain('* Adrian at football')
        ->and($output)->toContain("Kept {$kept}: nothing else fits.");
});

it('gives the reason nothing fits in the household’s own words', function () {
    // MM-4's rule reaches the reason too, not just the Cook column: the stored
    // reason must not bake "Partner" in, because a rename could never repair it.
    HouseholdSettings::set(HouseholdSettings::KEY_COOK_NAMES, ['me' => 'Adrian', 'partner' => 'Milly']);
    theWeekIs([Weekday::Monday->value => [CookAssignment::Me, EffortTier::Project60]], CookAssignment::Partner);
    Recipe::factory()->create([
        'name' => 'Chili',
        'cookable_by' => CookableBy::Me,
        'effort_tier' => EffortTier::Project60,
    ]);

    [, $output] = plannedWith();

    expect($output)->toContain('not tagged for Milly')
        ->and($output)->toContain('with Milly cooking')
        ->and($output)->not->toContain('Partner');
});

it('renames the cook in a reason that was already saved', function () {
    // The reason was stored under the placeholder names, and renaming the cooks
    // has to rename them in the rows already on the plan. The night is locked on
    // purpose: a dead end the household has not locked is picked again on the next
    // run (and gets a fresh reason), so a locked one is the only way to be sure
    // the words came off the stored row rather than out of a new pick.
    theWeekIs([], CookAssignment::Partner, EffortTier::Chaos15);
    Recipe::factory()->create([
        'name' => 'Chili',
        'cookable_by' => CookableBy::Me,
        'effort_tier' => EffortTier::Chaos15,
    ]);
    $planner = new MealPlanner;
    $locked = $planner->lockNight($planner->planWindow()->nights[0]);
    $stored = $locked->refresh()->pick_reason;

    expect($locked->nothingFits())->toBeTrue()
        ->and($stored['cook'])->toBe('partner');

    HouseholdSettings::set(HouseholdSettings::KEY_COOK_NAMES, ['me' => 'Adrian', 'partner' => 'Milly']);

    [, $output] = plannedWith();

    expect($output)->toContain('not tagged for Milly')
        ->and($output)->not->toContain('Partner')
        // The row was not rewritten: the same counts now read as Milly.
        ->and($locked->refresh()->pick_reason)->toBe($stored);
});

it('fills a night nothing fitted once the vault has what it asked for', function () {
    // The note the first run printed is advice. Taking it has to work from the
    // same command the household just ran — not only from --replan, which would
    // re-roll the nights that were already fine.
    theWeekIs([], CookAssignment::Partner, EffortTier::Chaos15);

    [, $output] = plannedWith();

    expect($output)->toContain('Nothing fits')
        ->and(PlanNight::where('selection', NightSelection::NothingFits->value)->count())->toBe(3);

    Recipe::factory()->count(3)->sequence(
        ['name' => 'Quick pasta'],
        ['name' => 'Pupusas'],
        ['name' => 'Rice and beans'],
    )->create([
        'cookable_by' => CookableBy::Partner,
        'effort_tier' => EffortTier::Chaos15,
    ]);

    [, $output] = plannedWith();

    expect($output)->not->toContain('Nothing fits')
        ->and($output)->toContain('Quick pasta')
        ->and(PlanNight::where('selection', NightSelection::NothingFits->value)->count())->toBe(0);
});

it('says so when the shopping list could not be made, and that the plan page will try again', function () {
    // The dinners are saved (MM-24); the list is what could not be made. The
    // command still succeeds, because the plan it printed is saved and right.
    $recipes = Recipe::factory()->count(5)->create([
        'cookable_by' => CookableBy::Both,
        'effort_tier' => EffortTier::Workhorse30,
    ]);

    // With something to buy: a list with nothing in it cannot fail to be made.
    foreach ($recipes as $index => $recipe) {
        $recipe->ingredients()->create(['name' => "Ingredient {$index}", 'quantity' => 1, 'unit' => 'tin', 'store_section' => 'Pantry']);
    }
    app()->instance(MealPlanner::class, new MealPlanner(groceries: aListThatCannotBeMade()));

    [$status, $output] = plannedWith();

    expect($status)->toBe(0)
        ->and($output)->toContain('could not be made just now')
        ->and($output)->toContain('/plan will try again')
        ->and(Plan::query()->count())->toBe(1);
});

it('says nothing about the list when it was made', function () {
    $recipes = Recipe::factory()->count(5)->create([
        'cookable_by' => CookableBy::Both,
        'effort_tier' => EffortTier::Workhorse30,
    ]);

    // With something to buy: a list with nothing in it cannot fail to be made.
    foreach ($recipes as $index => $recipe) {
        $recipe->ingredients()->create(['name' => "Ingredient {$index}", 'quantity' => 1, 'unit' => 'tin', 'store_section' => 'Pantry']);
    }

    [$status, $output] = plannedWith();

    expect($status)->toBe(0)
        ->and($output)->not->toContain('could not be made');
});

it('prints the same capped time for a freezer meal once the solo cap is raised', function () {
    // MM-18 + MM-20: raising the cap keeps the stash open, and milly:plan says what
    // the picker allowed the night, not the hour the week gave it.
    HouseholdSettings::set(HouseholdSettings::KEY_PARTNER_SOLO_EFFORT_CAP, EffortTier::Workhorse30->value);
    theWeekIs([Weekday::Monday->value => [CookAssignment::Partner, EffortTier::Project60]], CookAssignment::Nobody);
    FreezerItem::factory()->portions(3)->create(['name' => 'Frozen minestrone']);

    [, $output] = plannedWith();

    expect($output)->toContain('Frozen minestrone (from the freezer)')
        ->and($output)->toContain('30-min workhorse (capped from 60-min+ project)')
        ->and($output)->not->toContain('nothing fits');
});
