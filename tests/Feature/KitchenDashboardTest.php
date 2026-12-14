<?php

use App\Enums\CookableBy;
use App\Enums\CookAssignment;
use App\Enums\EffortTier;
use App\Enums\Weekday;
use App\Kitchen\KitchenProjects;
use App\Livewire\KitchenDashboard;
use App\Livewire\Plan as PlanPage;
use App\Models\FreezerItem;
use App\Models\KitchenProject;
use App\Models\MealHistoryEntry;
use App\Models\Plan;
use App\Models\PlanNight;
use App\Models\PlanProject;
use App\Models\Recipe;
use App\Planning\MealPlanner;
use App\Reminders\PrepReminders;
use App\Settings\HouseholdSettings;
use Database\Seeders\HouseholdDefaultsSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * The kitchen dashboard (MM-14): the tablet by the fridge, which nobody touches.
 *
 * The clock is Monday 12 January 2026, 9:00 am in Toronto, with the starting
 * settings: shops on Sunday 10:00 and Wednesday 5:30 pm, so tonight is the first
 * night of the Sunday shop's window (Mon 12 to Wed 14), and the next shop buys
 * Thu 15 to Sun 18. Dinner is at 6:00 pm, the prep block Monday 8:00–9:00 pm.
 *
 * What a single rule says is in tests/Unit/Reminders; this is the page: what it
 * reads, its empty states, midnight, and what a refresh costs.
 */

beforeEach(function () {
    theKitchenClockSays('2026-01-12 09:00');
    theWeekIs();
});

afterEach(fn () => Carbon::setTestNow());

/**
 * The window being cooked out of, planned, with the dinners given put on its
 * nights in order (a recipe, a freezer meal, or 'off' for a night off).
 * Nights left over keep whatever the planner gave them.
 */
function theKitchenWeekIs(Recipe|FreezerItem|string ...$dinners): Plan
{
    $planner = new MealPlanner;
    $plan = $planner->planWindow($planner->currentWindow());

    foreach ($plan->nights as $index => $night) {
        $dinner = $dinners[$index] ?? null;

        match (true) {
            $dinner === 'off' => $planner->setOverride($night, cook: CookAssignment::Nobody, note: 'Out for dinner'),
            $dinner instanceof Recipe, $dinner instanceof FreezerItem => $planner->chooseMeal($night, $dinner),
            default => null,
        };
    }

    return $plan->refresh();
}

function aKitchenRecipe(string $name, ?string $kidOffRamp = null, array $prep = []): Recipe
{
    $recipe = Recipe::factory()->create([
        'name' => $name,
        'cookable_by' => CookableBy::Both,
        'effort_tier' => EffortTier::Workhorse30,
        'kid_off_ramp' => $kidOffRamp,
    ]);

    foreach ($prep as $position => [$description, $hours]) {
        $recipe->prepSteps()->create([
            'description' => $description,
            'lead_time_hours' => $hours,
            'position' => $position + 1,
        ]);
    }

    return $recipe;
}

/**
 * The page's text with the markup taken out, so a sentence split over tags reads
 * as it does on the screen.
 */
function theDashboardReads(): string
{
    $html = Livewire::test(KitchenDashboard::class)->html();

    return trim(preg_replace('/\s+/', ' ', strip_tags($html)));
}

// ---------------------------------------------------------------------
// The page
// ---------------------------------------------------------------------

it('is a page of its own, with no sign-in, that refreshes itself', function () {
    $this->get('/dashboard')
        ->assertOk()
        ->assertSee('wire:poll.30s.keep-alive', false)
        ->assertSee('data-kiosk-recovery', false)
        ->assertSee('Tonight')
        // The kiosk layout: none of the phone pages' navigation.
        ->assertDontSee('aria-label="Main"', false);
});

it('is in the navigation, as a full page load into its own layout', function () {
    $html = $this->get('/plan')->getContent();

    preg_match('/<a\s[^>]*href="[^"]*\/dashboard"[^>]*>/', $html, $link);

    expect($link)->not->toBeEmpty()
        ->and($link[0])->not->toContain('wire:navigate');
});

it('shows tonight the way the plan page does: dinner, cook and time, the kid off-ramp', function () {
    HouseholdSettings::set(HouseholdSettings::KEY_COOK_NAMES, ['me' => 'Adrian', 'partner' => 'Milly']);
    theWeekIs([Weekday::Monday->value => [CookAssignment::Partner, EffortTier::Project60]]);

    theKitchenWeekIs(
        aKitchenRecipe('Quick Pasta', kidOffRamp: 'Plain pasta with butter, sauce on the side.'),
        aKitchenRecipe('Beef Bulgogi'),
        aKitchenRecipe('White Boy Tacos'),
    );

    $text = theDashboardReads();

    expect($text)
        ->toContain('Monday 12 January')
        ->toContain('Tonight Quick Pasta')
        // The household's name, and the time the picker allowed rather than the week's hour (MM-20).
        ->toContain('Cooking: Milly · 15-min chaos (capped from 60-min+ project)')
        ->toContain('Kids: Plain pasta with butter, sauce on the side.');

    // And /plan says the same about the same night, as two chips since MM-37.
    Livewire::test(PlanPage::class)
        ->assertSeeInOrder(['Milly', '15-min chaos (capped from 60-min+ project)'])
        ->assertSee('Plain pasta with butter, sauce on the side.');
});

it('lists the rest of the week, marking where the next shop starts', function () {
    theKitchenWeekIs(aKitchenRecipe('Quick Pasta'), aKitchenRecipe('Beef Bulgogi'), 'off');

    $text = theDashboardReads();

    expect($text)->toContain('The rest of the week Tomorrow Beef Bulgogi Together · 30-min workhorse')
        ->toContain('Wed 14 Jan Night off — Out for dinner')
        ->toContain('Shopping Wed 14 Jan, 5:30 pm Thu 15 Jan Not planned yet')
        ->toContain('Sun 18 Jan Not planned yet')
        // A week: tonight and six more, no further.
        ->not->toContain('Mon 19 Jan');
});

it('says when tonight is the last night of its shop', function () {
    theKitchenClockSays('2026-01-14 09:00');

    expect(theDashboardReads())->toContain('Tonight is the last night of this shop.')
        ->toContain('Shopping today, 5:30 pm Tomorrow Not planned yet');
});

it('names the next shop, what it buys for, and the prep block', function () {
    expect(theDashboardReads())
        ->toContain('Next shop Wed 14 Jan, 5:30 pm No plan yet for Thu 15 Jan to Sun 18 Jan.')
        ->toContain('Prep block Today, 8:00–9:00 pm');

    $planner = new MealPlanner;
    $planner->planWindow($planner->windowFor(aDate('2026-01-14')));

    theKitchenClockSays('2026-01-12 20:15');

    expect(theDashboardReads())
        ->toContain('Next shop Wed 14 Jan, 5:30 pm Planned: Thu 15 Jan to Sun 18 Jan.')
        ->toContain('Prep block Now, until 9:00 pm');
});

it('reads the shopping days and prep block from Settings', function () {
    HouseholdSettings::set(HouseholdSettings::KEY_SHOPPING_TIMES, [
        ['weekday' => Weekday::Tuesday->value, 'time' => '08:00'],
        ['weekday' => Weekday::Friday->value, 'time' => '19:00'],
    ]);
    HouseholdSettings::set(HouseholdSettings::KEY_PREP_BLOCK, [
        'weekday' => Weekday::Saturday->value, 'start' => '09:30', 'end' => '11:00',
    ]);

    expect(theDashboardReads())
        ->toContain('Next shop Tomorrow, 8:00 am No plan yet for Wed 14 Jan to Fri 16 Jan.')
        ->toContain('Prep block Sat 17 Jan, 9:30–11:00 am')
        ->toContain('Shopping tomorrow, 8:00 am Wed 14 Jan');
});

// ---------------------------------------------------------------------
// Prep and thaw
// ---------------------------------------------------------------------

it('shows what to prep or thaw today and tomorrow, from the plan', function () {
    $minestrone = FreezerItem::factory()->create(['name' => 'Frozen minestrone', 'portions_left' => 3, 'thaw_lead_time_hours' => 24]);

    theKitchenWeekIs(
        aKitchenRecipe('Beef Bulgogi', prep: [['Marinate the beef', 2], ['Rinse the rice', 0]]),
        aKitchenRecipe('Chili', prep: [['Soak the beans', 24], ['Dice the onions', 0]]),
        $minestrone,
    );

    $text = theDashboardReads();

    expect($text)
        ->toContain('Prep today Marinate the beef Start by 4:00 pm · for Beef Bulgogi tonight Soak the beans Start by 6:00 pm · for Chili tomorrow Prep tomorrow')
        ->toContain('Prep tomorrow Move Frozen minestrone from the freezer to the fridge Start by 6:00 pm · for dinner on Wed 14 Jan')
        ->not->toContain('Rinse the rice')
        ->not->toContain('Dice the onions');

    // The door MM-13 will use says the same.
    $due = PrepReminders::fromSettings()->dueOn(aDate('2026-01-12'), aDate('2026-01-13'));

    expect(array_map(fn ($item) => $item->what(), $due['2026-01-12']))->toBe(['Marinate the beef', 'Soak the beans'])
        ->and(array_map(fn ($item) => $item->what(), $due['2026-01-13']))
        ->toBe(['Move Frozen minestrone from the freezer to the fridge']);
});

it('works prep times out from the dinner time in Settings', function () {
    HouseholdSettings::set(HouseholdSettings::KEY_DINNER_TIME, '19:30');

    theKitchenWeekIs(aKitchenRecipe('Quick Pasta'), aKitchenRecipe('Chili', prep: [['Soak the beans', 24]]));

    expect(theDashboardReads())->toContain('Soak the beans Start by 7:30 pm · for Chili tomorrow');
});

// ---------------------------------------------------------------------
// Projects and the stash
// ---------------------------------------------------------------------

it('shows what is due on the next prep block before its shop is planned, and the stash counts', function () {
    // Monday 9:00 am, tonight's prep block, and no plan for the Sunday shop that
    // buys for it: the board says what that plan will put on the block (MM-12).
    HouseholdSettings::set(HouseholdSettings::KEY_LOW_FREEZER_STASH_PORTIONS, 2);

    KitchenProject::factory()->create(['name' => 'Big batch minestrone', 'every_days' => 21, 'last_done_on' => null]);
    KitchenProject::factory()->create(['name' => 'Chicken stock', 'every_days' => 7, 'last_done_on' => '2026-01-02']);
    KitchenProject::factory()->create(['name' => 'Hummus', 'every_days' => 7, 'last_done_on' => '2026-01-11']);

    FreezerItem::factory()->create(['name' => 'Frozen minestrone', 'portions_left' => 4]);
    FreezerItem::factory()->create(['name' => 'Frozen dumplings', 'portions_left' => 1]);
    FreezerItem::factory()->create(['name' => 'Frozen lasagne', 'portions_left' => 5])->retire();

    $text = theDashboardReads();

    expect($text)
        ->toContain('On the prep block Big batch minestrone Never done before Chicken stock Due since Fri 9 Jan')
        ->toContain('On the list once the Sun 11 Jan shop is planned.')
        ->not->toContain('Hummus')
        ->toContain('Freezer stash Frozen dumplings 1 low Frozen minestrone 4')
        // A meal taken out of the stash is not counted on the board.
        ->not->toContain('Frozen lasagne');
});

it('shows the projects the plan put on the prep block, and the ones that are done (MM-12)', function () {
    $soup = FreezerItem::factory()->create(['name' => 'Frozen minestrone', 'portions_left' => 1]);
    KitchenProject::factory()->producing($soup, 6)
        ->create(['name' => 'Big batch minestrone', 'every_days' => 21, 'last_done_on' => '2025-12-01']);
    KitchenProject::factory()->create(['name' => 'Chicken stock', 'every_days' => 7, 'last_done_on' => null]);
    theKitchenWeekIs();

    expect(theDashboardReads())
        ->toContain('On the prep block Big batch minestrone Due since Mon 22 Dec Chicken stock Never done before')
        ->not->toContain('On the list once')
        ->toContain('Frozen minestrone 1 low');

    theKitchenClockSays('2026-01-12 20:40');
    (new KitchenProjects)->markDone(PlanProject::query()->whereHas('project', fn ($q) => $q->where('name', 'Big batch minestrone'))->firstOrFail());

    expect(theDashboardReads())
        ->toContain('Big batch minestrone Done Mon 12 Jan')
        ->toContain('Frozen minestrone 7')
        ->not->toContain('Frozen minestrone 7 low');
});

it('says when nothing is on the prep block, and which project comes next', function () {
    KitchenProject::factory()->create(['name' => 'Hummus', 'every_days' => 7, 'last_done_on' => '2026-01-11']);

    expect(theDashboardReads())->toContain('Nothing due on the prep block. Next: Hummus, due Sun 18 Jan.');
});

it('marks nothing low when the warning level is zero', function () {
    HouseholdSettings::set(HouseholdSettings::KEY_LOW_FREEZER_STASH_PORTIONS, 0);
    FreezerItem::factory()->create(['name' => 'Frozen dumplings', 'portions_left' => 1]);

    expect(theDashboardReads())->toContain('Frozen dumplings 1')->not->toContain('Frozen dumplings 1 low');
});

// ---------------------------------------------------------------------
// Empty states
// ---------------------------------------------------------------------

it('says plainly when nothing is planned at all', function () {
    $text = theDashboardReads();

    expect($text)
        ->toContain('Tonight No plan yet Nothing is planned for tonight.')
        ->toContain('Tomorrow Not planned yet')
        ->toContain('Nothing to prep or thaw today.')
        ->toContain('Nothing to prep or thaw tomorrow.')
        ->toContain('Nothing due on the prep block.')
        ->toContain('The freezer stash is empty.');
});

it('shows a night off as a night off', function () {
    theKitchenWeekIs('off', aKitchenRecipe('Chili', prep: [['Soak the beans', 24]]));

    expect(theDashboardReads())
        ->toContain('Tonight Night off Nobody cooking — Out for dinner')
        ->not->toContain('Cooking:');
});

it('shows a night nothing fitted, with why and what to do', function () {
    // An empty vault: the planner has nothing to put on any night.
    theKitchenWeekIs();

    expect(theDashboardReads())
        ->toContain('Tonight Nothing fits')
        ->toContain('Add something that fits, or put a dinner on by hand.')
        ->toContain('Tomorrow Nothing fits');
});

it('calls a stash with nothing left in it empty', function () {
    FreezerItem::factory()->create(['name' => 'Frozen minestrone', 'portions_left' => 0]);

    expect(theDashboardReads())->toContain('The freezer stash is empty.')
        ->toContain('Nothing to prep or thaw today.');
});

// ---------------------------------------------------------------------
// Midnight
// ---------------------------------------------------------------------

it('moves tonight on at midnight in the kitchen, with nobody touching it', function () {
    theKitchenWeekIs(
        aKitchenRecipe('Beef Bulgogi'),
        aKitchenRecipe('White Boy Tacos'),
        aKitchenRecipe('Chili', prep: [['Soak the beans', 24]]),
    );

    // 7:30 pm in Toronto is already Tuesday in UTC. Still Monday in the kitchen.
    theKitchenClockSays('2026-01-12 19:30');
    $page = Livewire::test(KitchenDashboard::class);
    $page->assertSeeInOrder(['Monday 12 January', 'Tonight', 'Beef Bulgogi', 'The rest of the week', 'White Boy Tacos']);

    theKitchenClockSays('2026-01-12 23:59:30');
    $page->call('$refresh')
        ->assertSeeInOrder(['Monday 12 January', 'Tonight', 'Beef Bulgogi', 'The rest of the week', 'Tomorrow', 'White Boy Tacos'])
        ->assertSeeInOrder(['Prep tomorrow', 'Soak the beans', 'for Chili on Wed 14 Jan']);

    // The next poll, a minute later: the same component, a new day.
    theKitchenClockSays('2026-01-13 00:00:30');
    $page->call('$refresh')
        ->assertSeeInOrder(['Tuesday 13 January', 'Tonight', 'White Boy Tacos', 'The rest of the week', 'Tomorrow', 'Chili'])
        ->assertDontSee('Beef Bulgogi')
        ->assertSeeInOrder(['Prep today', 'Soak the beans', 'for Chili tomorrow', 'Prep tomorrow']);
});

// ---------------------------------------------------------------------
// What a refresh costs
// ---------------------------------------------------------------------

/**
 * The statements one poll sends to the database.
 *
 * @return array<int, string>
 */
function theQueriesOneRefreshSends(): array
{
    $page = Livewire::test(KitchenDashboard::class);
    $statements = [];

    DB::listen(function (QueryExecuted $query) use (&$statements) {
        $statements[] = $query->sql;
    });

    $page->call('$refresh');

    return $statements;
}

it('asks the database the same few questions on every refresh, however much data there is', function () {
    (new HouseholdDefaultsSeeder)->run();
    $planner = new MealPlanner;

    $nothing = theQueriesOneRefreshSends();

    // A small week: one recipe with prep, one freezer meal, both windows planned,
    // one project. Every part of the board has something to read.
    $minestrone = FreezerItem::factory()->create(['portions_left' => 4]);
    theKitchenWeekIs(aKitchenRecipe('Chili', prep: [['Soak the beans', 24]]), $minestrone);
    $planner->planWindow($planner->windowFor(aDate('2026-01-14')));
    KitchenProject::factory()->create();

    $small = theQueriesOneRefreshSends();

    // A household a year in: a big vault with prep steps, a bigger stash, more
    // projects, a year of plans and history behind it.
    Recipe::factory()->count(40)->create(['cookable_by' => CookableBy::Both, 'effort_tier' => EffortTier::Workhorse30])
        ->each(fn (Recipe $recipe) => $recipe->prepSteps()->createMany([
            ['description' => 'Marinate', 'lead_time_hours' => 4, 'position' => 1],
            ['description' => 'Soak', 'lead_time_hours' => 24, 'position' => 2],
        ]));
    FreezerItem::factory()->count(12)->create(['portions_left' => 6]);
    KitchenProject::factory()->count(10)->create();

    foreach (range(0, 51) as $week) {
        $shop = aDate('2025-01-05')->addWeeks($week);
        $plan = Plan::factory()->create([
            'shopping_date' => $shop->toDateString(),
            'first_night' => $shop->addDay()->toDateString(),
            'last_night' => $shop->addDays(3)->toDateString(),
        ]);

        foreach (range(1, 3) as $day) {
            $recipe = Recipe::query()->inRandomOrder()->first();
            PlanNight::factory()->for($plan)->withRecipe($recipe)->create(['date' => $shop->addDays($day)->toDateString()]);
            MealHistoryEntry::query()->create(['cooked_on' => $shop->addDays($day)->toDateString(), 'recipe_id' => $recipe->id]);
        }
    }

    // Every night of the week shown re-rolled from the big vault, so the board
    // draws seven dinners with prep steps instead of two, and a freezer meal
    // tomorrow as before. (What kinds of dinner there are decides whether an
    // eager load runs at all; how many there are never adds a query.)
    foreach ([$planner->currentWindow(), $planner->windowFor(aDate('2026-01-14'))] as $window) {
        $planner->planWindow($window, replan: true);
    }
    $planner->chooseMeal(PlanNight::query()->firstWhere('date', '2026-01-13'), $minestrone);

    $loaded = theQueriesOneRefreshSends();

    expect(count($loaded))->toBe(count($small))
        ->and(count($nothing))->toBeLessThanOrEqual(count($small))
        ->and(count($loaded))->toBeLessThanOrEqual(10)
        // One question about settings, however many cooks' names the board draws.
        ->and(array_filter($loaded, fn (string $sql) => str_contains($sql, '`settings`')))->toHaveCount(1);

    // And what it drew is the full board, not an empty one.
    expect(theDashboardReads())->toContain('Prep today')->toContain('Start by')->not->toContain('No plan yet');
});

it('writes a prep block across noon so the morning cannot be mistaken for the evening (MM-12 review)', function () {
    HouseholdSettings::set(HouseholdSettings::KEY_PREP_BLOCK, ['weekday' => 'tuesday', 'start' => '10:00', 'end' => '13:00']);

    expect(theDashboardReads())->toContain('Prep block Tomorrow, 10:00 am–1:00 pm');
});

// ---------------------------------------------------------------------
// MM-27, from the MM-14 review
// ---------------------------------------------------------------------

it('carries a hidden "last updated" marker the kiosk shows after a few failed polls', function () {
    // The script cannot be run here; what it shows and when is walked in a browser
    // (docs/demos/MM-27.md). This pins that the marker is drawn, hidden, with the
    // time of the board it sits on, and that the kiosk layout looks after it.
    $html = $this->get('/dashboard')->assertOk()->getContent();

    expect($html)
        ->toMatch('/<p[^>]*data-stale-marker[^>]*hidden[^>]*>\s*Last updated 9:00 am\./')
        ->toContain('The app could not be reached since, so this may be out of date.')
        ->toContain('data-stale-after-polls="3"');
});

it('labels a retired dinner on a locked night "Out of the vault", as the plan page does', function () {
    $chili = aKitchenRecipe('Chili');
    $plan = theKitchenWeekIs(aKitchenRecipe('Beef Bulgogi'), $chili);
    $planner = new MealPlanner;
    $planner->lockNight(theNight($plan, 0));
    $planner->lockNight(theNight($plan, 1));
    Recipe::query()->where('name', 'Beef Bulgogi')->sole()->retire();
    $chili->retire();

    expect(theDashboardReads())
        ->toContain('Tonight Beef Bulgogi Out of the vault')
        ->toContain('Tomorrow Chili Out of the vault');
});

it('dims a start that has gone by and says it is overdue, in Slack’s words', function () {
    theKitchenWeekIs(
        aKitchenRecipe('Beef Bulgogi', prep: [['Marinate the beef', 2]]),
        aKitchenRecipe('Chili', prep: [['Soak the beans', 24]]),
    );

    theKitchenClockSays('2026-01-12 17:00');

    expect(theDashboardReads())
        ->toContain('Marinate the beef Overdue: it should have started by 4:00 pm · for Beef Bulgogi tonight')
        ->toContain('Soak the beans Start by 6:00 pm · for Chili tomorrow');

    $html = Livewire::test(KitchenDashboard::class)->html();

    expect($html)->toMatch('/<li[^>]*data-overdue[^>]*>\s*<p class="[^"]*text-ink-soft[^"]*">Marinate the beef/')
        ->and(substr_count($html, 'data-overdue'))->toBe(1);
});

it('shows a lead time longer than a week a week ahead, rather than dropping it', function () {
    // The editors refuse more than 168 hours; only SQL or an import (MM-5) can store
    // it. Read as a week, like MM-25 reads an out-of-range fridge life: on the board,
    // not lost off it.
    $planner = new MealPlanner;
    $planner->planWindow($planner->currentWindow());
    $planner->planWindow($planner->windowFor(aDate('2026-01-14')));
    $next = $planner->planWindow($planner->windowFor(aDate('2026-01-18')));
    $ham = aKitchenRecipe('Brined ham', prep: [['Start the brine', 10]]);
    $ham->prepSteps()->update(['lead_time_hours' => 400]);
    $planner->chooseMeal($next->nights()->where('date', '2026-01-19')->sole(), $ham);

    expect(theDashboardReads())->toContain('Prep today Start the brine Start by 6:00 pm · for Brined ham on Mon 19 Jan');
});

it('gives the tablet a page that recovers by itself when it reloads during an outage', function () {
    // MM-14's recovery script lives on the board, so a reload while the database is
    // down used to land on Laravel's error page and stay there.
    config(['app.debug' => false]);
    DB::beforeExecuting(fn () => throw new RuntimeException('The database has gone away.'));

    $this->get('/dashboard')
        ->assertStatus(500)
        ->assertSee('The kitchen board cannot reach the app just now.')
        ->assertSee('data-kiosk-recovery', false)
        ->assertDontSee('The database has gone away.');

    // The phone pages keep Laravel's own error page: a person is there to reload it.
    $this->get('/plan')
        ->assertStatus(500)
        ->assertSee('Server Error')
        ->assertDontSee('data-kiosk-recovery', false);
});
