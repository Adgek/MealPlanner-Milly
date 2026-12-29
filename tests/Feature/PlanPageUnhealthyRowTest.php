<?php

use App\Enums\CookableBy;
use App\Enums\CookAssignment;
use App\Enums\EffortTier;
use App\Enums\Healthiness;
use App\Livewire\KitchenDashboard;
use App\Livewire\Plan;
use App\Models\FreezerItem;
use App\Models\Plan as PlanRecord;
use App\Models\Recipe;
use App\Planning\MealPlanner;
use App\Settings\HouseholdSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The plan page's warning about unhealthy dinners in a row (MM-49): on the night that
 * takes the row past the limit in Settings, and beside those meals in the "Put a dinner
 * on by hand" list. It never refuses or changes a pick.
 *
 * The counting is App\Planning\UnhealthyNights, pinned in tests/Unit/Planning.
 *
 * Time is frozen at Sunday 11 January 2026, 8:00 am in Toronto. Sunday's shop feeds
 * Mon 12 to Wed 14 and Wednesday's feeds Thu 15 to Sun 18. Every night is Together on
 * 30 minutes.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-01-11 08:00:00', 'America/Toronto'));
    theWeekIs();
});

afterEach(fn () => Carbon::setTestNow());

function aDinnerRated(?Healthiness $healthiness, string $name): Recipe
{
    return Recipe::factory()->create([
        'name' => $name,
        'cookable_by' => CookableBy::Both,
        'effort_tier' => EffortTier::Workhorse30,
        'healthiness' => $healthiness,
    ]);
}

function aSavedUnhealthyDinner(string $name): Recipe
{
    return aDinnerRated(Healthiness::Unhealthy, $name);
}

/**
 * The warning on each night of the page that has one, by the night's date.
 *
 * @return array<string, string>
 */
function theWarningsOn(Testable $page): array
{
    $warnings = [];

    foreach (explode('<article', $page->html()) as $card) {
        if (preg_match('/data-testid="unhealthy-row".*?<div[^>]*>(.*?)<\/div>/s', $card, $warning) === 1) {
            preg_match('/<h3[^>]*>(.*?)<\/h3>/s', $card, $date);
            $warnings[trim($date[1])] = trim(html_entity_decode(strip_tags($warning[1])));
        }
    }

    return $warnings;
}

/**
 * Wednesday's shop, planned with these dinners from Thursday 15 on, nobody cooking after.
 */
function theNextShopWith(Recipe ...$dinners): PlanRecord
{
    $planner = new MealPlanner;
    $plan = $planner->planWindow($planner->windowFor(aDate('2026-01-14')));

    foreach ($plan->nights as $index => $night) {
        isset($dinners[$index])
            ? $planner->chooseMeal($night, $dinners[$index])
            : $planner->setOverride($night, cook: CookAssignment::Nobody);
    }

    return $plan->refresh();
}

/*
|--------------------------------------------------------------------------
| The warning on a night
|--------------------------------------------------------------------------
*/

it('puts a second unhealthy dinner in a row on the night, and warns on that night', function () {
    $pupusas = aSavedUnhealthyDinner('Pupusas');
    $plan = aPlannedWindowOf(aSavedUnhealthyDinner('Quick Pasta'), aDinnerRated(Healthiness::Medium, 'Beef Bulgogi'));
    $tuesday = theNight($plan, 1);

    $page = Livewire::test(Plan::class);
    expect(theWarningsOn($page))->toBe([]);

    $page->call('change', $tuesday->id)
        ->set('meal', 'recipe:'.$pupusas->id)
        ->call('choose', $tuesday->id)
        ->assertSet('problem', null);

    expect(theNight($plan, 1)->recipe_id)->toBe($pupusas->id)
        ->and(theWarningsOn($page))->toBe([
            'Tue 13 Jan' => 'Second unhealthy dinner in a row, after Quick Pasta on Mon 12 Jan.',
        ]);
});

it('takes the warning away when either night changes', function (int $changed) {
    $soup = aDinnerRated(Healthiness::Healthy, 'Lentil soup');
    $plan = aPlannedWindowOf(aSavedUnhealthyDinner('Quick Pasta'), aSavedUnhealthyDinner('Pupusas'));

    $page = Livewire::test(Plan::class);
    expect(theWarningsOn($page))->toHaveCount(1);

    $night = theNight($plan, $changed);
    $page->call('change', $night->id)
        ->set('meal', 'recipe:'.$soup->id)
        ->call('choose', $night->id);

    expect(theWarningsOn($page))->toBe([]);
})->with(['the first night' => 0, 'the second night' => 1]);

it('takes the warning away when the earlier recipe is rated something else', function () {
    $pasta = aSavedUnhealthyDinner('Quick Pasta');
    aPlannedWindowOf($pasta, aSavedUnhealthyDinner('Pupusas'));

    $page = Livewire::test(Plan::class);
    expect(theWarningsOn($page))->toHaveCount(1);

    $pasta->update(['healthiness' => null]);

    expect(theWarningsOn($page->call('$refresh')))->toBe([]);
});

it('warns the same way when Milly had nothing else that fits', function () {
    $names = ['Nachos', 'Pizza', 'Burgers'];
    array_map(aSavedUnhealthyDinner(...), $names);

    $plan = (new MealPlanner)->planWindow(seed: 1);
    [$monday, $tuesday] = [theNight($plan, 0)->recipe->name, theNight($plan, 1)->recipe->name];

    expect(theWarningsOn(Livewire::test(Plan::class)))->toBe([
        'Tue 13 Jan' => "Second unhealthy dinner in a row, after {$monday} on Mon 12 Jan.",
        'Wed 14 Jan' => "Third unhealthy dinner in a row, after {$tuesday} on Tue 13 Jan.",
    ]);
});

it('counts across the shopping day, from the dinner on the shop before', function () {
    $free = aDinnerRated(null, 'Omelette');
    $first = aPlannedWindowOf($free, $free, aSavedUnhealthyDinner('Quick Pasta'));
    theNextShopWith(aSavedUnhealthyDinner('Pupusas'));

    // Monday, so Sunday's shop is "Cooking now" and Wednesday's is the next one.
    Carbon::setTestNow(Carbon::parse('2026-01-12 08:00:00', 'America/Toronto'));
    $page = Livewire::test(Plan::class);

    expect(theWarningsOn($page->call('show', '2026-01-14')))->toBe([
        'Thu 15 Jan' => 'Second unhealthy dinner in a row, after Quick Pasta on Wed 14 Jan.',
    ])
        // The night before it is within the limit, on its own page.
        ->and(theWarningsOn($page->call('show', '2026-01-11')))->toBe([]);

    (new MealPlanner)->chooseMeal(theNight($first, 2), $free);

    expect(theWarningsOn($page->call('show', '2026-01-14')))->toBe([]);
});

it('counts a dinner already eaten, and leaves a night that has gone by alone', function () {
    aPlannedWindowOf(aSavedUnhealthyDinner('Quick Pasta'), aSavedUnhealthyDinner('Pupusas'), aSavedUnhealthyDinner('Nachos'));

    // Wednesday: Monday's and Tuesday's dinners are history, and nobody can change them.
    Carbon::setTestNow(Carbon::parse('2026-01-14 08:00:00', 'America/Toronto'));
    $page = Livewire::test(Plan::class)->call('show', '2026-01-11');

    expect(theWarningsOn($page))->toBe([
        'Wed 14 Jan' => 'Third unhealthy dinner in a row, after Pupusas on Tue 13 Jan.',
    ]);
});

it('names an earlier dinner that has since left the vault', function () {
    $pasta = aSavedUnhealthyDinner('Quick Pasta');
    $plan = aPlannedWindowOf($pasta, aSavedUnhealthyDinner('Pupusas'));
    (new MealPlanner)->lockNight(theNight($plan, 0));
    $pasta->retire();

    expect(theWarningsOn(Livewire::test(Plan::class)))->toBe([
        'Tue 13 Jan' => 'Second unhealthy dinner in a row, after Quick Pasta on Mon 12 Jan.',
    ]);
});

it('warns only past the number in Settings', function (int $allowed, array $nights) {
    HouseholdSettings::set(HouseholdSettings::KEY_UNHEALTHY_DINNERS_IN_A_ROW, $allowed);
    aPlannedWindowOf(aSavedUnhealthyDinner('Quick Pasta'), aSavedUnhealthyDinner('Pupusas'), aSavedUnhealthyDinner('Nachos'));

    expect(array_keys(theWarningsOn(Livewire::test(Plan::class))))->toBe($nights);
})->with([
    'off' => [0, []],
    'one' => [1, ['Tue 13 Jan', 'Wed 14 Jan']],
    'two' => [2, ['Wed 14 Jan']],
    'three' => [3, []],
]);

it('does not warn about a night off or a freezer meal between two unhealthy dinners', function () {
    $stew = FreezerItem::factory()->portions(2)->create(['name' => 'Frozen stew']);
    $plan = aPlannedWindowOf(aSavedUnhealthyDinner('Quick Pasta'), $stew, aSavedUnhealthyDinner('Pupusas'));

    expect(theWarningsOn(Livewire::test(Plan::class)))->toBe([]);

    (new MealPlanner)->setOverride(theNight($plan, 1), cook: CookAssignment::Nobody);

    expect(theWarningsOn(Livewire::test(Plan::class)))->toBe([]);
});

/*
|--------------------------------------------------------------------------
| The mark in the Choose list
|--------------------------------------------------------------------------
*/

it('marks the meals that would go over the limit in the Choose list', function (int $open) {
    $pasta = aSavedUnhealthyDinner('Quick Pasta');
    aSavedUnhealthyDinner('Pupusas');
    aDinnerRated(Healthiness::Medium, 'Beef Bulgogi');
    aDinnerRated(null, 'Omelette');
    FreezerItem::factory()->portions(2)->create(['name' => 'Frozen stew']);
    $soup = aDinnerRated(Healthiness::Healthy, 'Lentil soup');
    $plan = aPlannedWindowOf(...($open === 1 ? [$pasta, $soup] : [$soup, $pasta]));

    $html = Livewire::test(Plan::class)->call('change', theNight($plan, $open)->id)->html();

    expect($html)->toContain('>Pupusas — 30-min workhorse (makes 2 unhealthy in a row)<')
        ->toContain('>Beef Bulgogi — 30-min workhorse<')
        ->toContain('>Omelette — 30-min workhorse<')
        ->toContain('>Lentil soup — 30-min workhorse<')
        ->toContain('>Frozen stew — 2 portions left<')
        // Both marks, when the meal is on the night beside it.
        ->toMatch('/>Quick Pasta — 30-min workhorse \(already on \w+ \d+ Jan\) \(makes 2 unhealthy in a row\)</');
})->with(['the night after an unhealthy one' => 1, 'the night before one' => 0]);

it('marks nothing in the Choose list with the setting at 0, or inside the limit', function (int $allowed) {
    HouseholdSettings::set(HouseholdSettings::KEY_UNHEALTHY_DINNERS_IN_A_ROW, $allowed);
    aSavedUnhealthyDinner('Pupusas');
    $plan = aPlannedWindowOf(aSavedUnhealthyDinner('Quick Pasta'));

    Livewire::test(Plan::class)
        ->call('change', theNight($plan, 1)->id)
        ->assertSee('Pupusas — 30-min workhorse')
        ->assertDontSee('unhealthy in a row');
})->with([0, 2]);

it('counts the shop after in the Choose list', function () {
    aSavedUnhealthyDinner('Pupusas');
    $free = aDinnerRated(null, 'Omelette');
    $plan = aPlannedWindowOf($free, $free, $free);
    theNextShopWith(aSavedUnhealthyDinner('Quick Pasta'));

    Livewire::test(Plan::class)
        ->call('show', '2026-01-11')
        ->call('change', theNight($plan, 2)->id)
        ->assertSee('Pupusas — 30-min workhorse (makes 2 unhealthy in a row)');
});

/*
|--------------------------------------------------------------------------
| What it costs, and where it stays
|--------------------------------------------------------------------------
*/

it('asks no more questions of the database for more warnings or more choices', function () {
    $dinners = array_map(aSavedUnhealthyDinner(...), ['Quick Pasta', 'Pupusas', 'Nachos']);
    $plan = aPlannedWindowOf($dinners[0], $dinners[1]);
    $page = Livewire::test(Plan::class)->call('change', theNight($plan, 1)->id);

    $poll = function () use ($page): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $page->call('$refresh');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $oneWarning = $poll();
    (new MealPlanner)->chooseMeal(theNight($plan, 2), $dinners[2]);
    array_map(aSavedUnhealthyDinner(...), ['Pizza', 'Burgers', 'Fried chicken', 'Hot dogs']);
    $twoWarnings = $poll();

    expect(theWarningsOn($page))->toHaveCount(2)
        ->and($twoWarnings)->toBe($oneWarning);
});

it('keeps the warning off the kitchen dashboard and out of Slack', function () {
    slackIsSetUp();
    aPlannedWindowOf(aSavedUnhealthyDinner('Quick Pasta'), aSavedUnhealthyDinner('Pupusas'), aSavedUnhealthyDinner('Nachos'));
    expect(theWarningsOn(Livewire::test(Plan::class)))->toHaveCount(2);

    [, $post] = postPlanRun('--now --dry-run');

    // Tuesday, so a night with the warning is tonight's dinner and another is on the strip.
    Carbon::setTestNow(Carbon::parse('2026-01-13 08:00:00', 'America/Toronto'));
    $dashboard = Livewire::test(KitchenDashboard::class)->html();
    Artisan::call('milly:reminders');
    $reminders = Artisan::output();

    foreach ([$post, $dashboard, $reminders] as $words) {
        expect($words)->toContain('Pupusas')
            ->and(strtolower($words))->not->toContain('unhealthy');
    }
});
