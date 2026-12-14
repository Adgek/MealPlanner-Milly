<?php

use App\Enums\CookableBy;
use App\Enums\CookAssignment;
use App\Enums\EffortTier;
use App\Enums\Weekday;
use App\Grocery\GroceryListBuilder;
use App\Livewire\Plan;
use App\Models\BulkIngredient;
use App\Models\FreezerItem;
use App\Models\KidBackupFood;
use App\Models\PlanGroceryItem;
use App\Models\Recipe;
use App\Photos\PhotoImage;
use App\Photos\PhotoStore;
use App\Planning\MealPlanner;
use App\Settings\HouseholdSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * The plan page (MM-8): what it shows, and the fridge half of it.
 *
 * The changes the household can make to a night are in PlanChangesTest; the
 * structure that has to hold on a phone is in PhoneLayoutTest.
 *
 * Time is frozen at Sunday 11 January 2026 at 8:00 am, which is a shopping day:
 * the next shop is that morning at 10:00 and the window it buys for is Monday
 * the 12th to Wednesday the 14th. So the page opens on a window whose nights are
 * all still ahead, and the shop has not happened yet.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-01-11 08:00:00', 'America/Toronto'));
    theWeekIs();
});

afterEach(fn () => Carbon::setTestNow());

/**
 * A recipe with one ingredient, which is all most of these need.
 */
function aDinnerForThePage(
    string $name,
    string $ingredient = 'Ground beef',
    ?float $quantity = 1,
    ?string $unit = 'lb',
    ?string $kidOffRamp = null,
    EffortTier $effort = EffortTier::Workhorse30,
): Recipe {
    $recipe = Recipe::factory()->create([
        'name' => $name,
        'cookable_by' => CookableBy::Both,
        'effort_tier' => $effort,
        'kid_off_ramp' => $kidOffRamp,
    ]);

    $recipe->ingredients()->create([
        'name' => $ingredient,
        'quantity' => $quantity,
        'unit' => $unit,
        'store_section' => 'Meat',
    ]);

    return $recipe;
}

/**
 * The grocery list's section headings, in the order the page prints them.
 *
 * @return array<int, string>
 */
function theSectionHeadingsOn(string $html): array
{
    preg_match_all('/<span data-grocery-section>\s*([^<\n]+)/', $html, $matches);

    return array_map('trim', $matches[1]);
}

/**
 * The checkbox for one line, as its opening tag.
 */
function theCheckboxFor(string $html, int $line): string
{
    preg_match('/<input[^>]*id="line-'.$line.'"[^>]*>/', $html, $matches);

    return $matches[0] ?? '';
}

/*
|--------------------------------------------------------------------------
| The nights
|--------------------------------------------------------------------------
*/

it('shows every night of the window with the date, the cook, the time and the dinner', function () {
    HouseholdSettings::set(HouseholdSettings::KEY_COOK_NAMES, ['me' => 'Adrian', 'partner' => 'Milly']);
    theWeekIs(cook: CookAssignment::Partner, timeBudget: EffortTier::Chaos15);

    $pupusas = aDinnerForThePage('Pupusas', effort: EffortTier::Chaos15);
    aPlannedWindowOf($pupusas);

    Livewire::test(Plan::class)
        ->assertOk()
        // The nights of the Sunday shop: Monday to Wednesday.
        ->assertSee('Mon 12 Jan')
        ->assertSee('Tue 13 Jan')
        ->assertSee('Wed 14 Jan')
        // The household's own name for the cook, not the enum's (MM-4).
        ->assertSee('Milly')
        ->assertDontSee('Partner')
        ->assertSee('15-min chaos')
        ->assertSee('Pupusas');
});

it('shows the kid off-ramp with the dinner', function () {
    $tacos = aDinnerForThePage('White Boy Tacos', kidOffRamp: 'Plain shells and cheese, pulled out before the sauce.');
    aPlannedWindowOf($tacos);

    Livewire::test(Plan::class)
        ->assertSee('Kids:')
        ->assertSee('Plain shells and cheese, pulled out before the sauce.');
});

it('says what the planner had to say about a night', function () {
    // A night nothing fitted is a stored decision, and the reason it carries is
    // advice the household can act on (MM-6).
    theWeekIs(cook: CookAssignment::Me, timeBudget: EffortTier::Chaos15);
    Recipe::factory()->create([
        'name' => 'Beef Bulgogi',
        'cookable_by' => CookableBy::Partner,
        'effort_tier' => EffortTier::Project60,
    ]);

    (new MealPlanner)->planWindow();

    Livewire::test(Plan::class)
        ->assertSee('Nothing fits')
        ->assertSee('put a dinner on by hand');
});

it('shows the time the picker allowed on a capped solo night, and the time it was capped from', function () {
    // MM-20: a 60-minute Monday she is on her own for is a 15-minute night to
    // the picker. The card said "60-min+ project" over the 15-minute dinner.
    HouseholdSettings::set(HouseholdSettings::KEY_COOK_NAMES, ['me' => 'Adrian', 'partner' => 'Milly']);
    theWeekIs([Weekday::Monday->value => [CookAssignment::Partner, EffortTier::Project60]], CookAssignment::Nobody);
    Recipe::factory()->create([
        'name' => 'Quick pasta',
        'cookable_by' => CookableBy::Partner,
        'effort_tier' => EffortTier::Chaos15,
    ]);

    (new MealPlanner)->planWindow();

    Livewire::test(Plan::class)
        ->assertSee('Quick pasta')
        // Two chips since MM-37: the cook, then the time.
        ->assertSeeInOrder(['Milly', '15-min chaos (capped from 60-min+ project)']);
});

it('shows the planner’s note and the household’s reason on one night, as two things', function () {
    // MM-20: Friday was changed by the household and then re-rolled into a dead
    // end, so the planner kept its dinner and said so. Both are true.
    theWeekIs(cook: CookAssignment::Partner, timeBudget: EffortTier::Chaos15);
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

    Livewire::test(Plan::class)
        ->assertSee("Kept {$kept}: nothing else fits.")
        ->assertSee('Just this date: Adrian at football');
});

it('says the household’s reason for a night off once', function () {
    // MM-20: the reason was copied into the planner's note too, so the card read
    // "Nobody cooking — Out for dinner" and then "Out for dinner" again.
    aPlannedWindowOf(aDinnerForThePage('Chili'));
    $planner = new MealPlanner;
    $planner->setOverride(theNight($planner->planFor($planner->nextWindow()), 0), cook: CookAssignment::Nobody, note: 'Out for dinner');

    $html = Livewire::test(Plan::class)->html();

    expect(substr_count($html, 'Out for dinner'))->toBe(1)
        ->and($html)->toContain('Nobody cooking — Out for dinner')
        // No time on a night nobody cooks.
        ->and($html)->not->toContain('Nobody &middot;')
        ->and($html)->not->toContain('Nobody ·');
});

it('names both windows and moves between them', function () {
    $chili = aDinnerForThePage('Chili');
    aPlannedWindowOf($chili);

    // Sunday's shop buys Mon-Wed; the window in force is the one the Wednesday
    // before bought, which is Thursday to Sunday.
    Livewire::test(Plan::class)
        ->assertSee('Next shop')
        ->assertSee('Mon 12 Jan to Wed 14 Jan')
        ->assertSee('Cooking now')
        ->assertSee('Thu 8 Jan to Sun 11 Jan')
        ->assertSee('Chili')
        ->call('show', '2026-01-07')
        ->assertSee('No dinners for the Wed 7 Jan shop yet')
        ->assertDontSee('Chili');
});

it('offers to plan a window nobody has planned yet', function () {
    aDinnerForThePage('Chili');

    Livewire::test(Plan::class)
        ->assertSee('No dinners for the Sun 11 Jan shop yet')
        ->call('planTheWindow')
        ->assertSee('Planned Mon 12 Jan to Wed 14 Jan')
        ->assertSee('Chili');

    expect((new MealPlanner)->planFor((new MealPlanner)->nextWindow()))->not->toBeNull();
});

/*
|--------------------------------------------------------------------------
| A night that has gone by
|--------------------------------------------------------------------------
*/

it('shows a night that has gone by read-only, with none of the controls on it', function () {
    // Planned on the Wednesday for Thursday to Sunday, then read on the Saturday:
    // Thursday and Friday have been cooked, Saturday and Sunday have not.
    Carbon::setTestNow(Carbon::parse('2026-01-07 08:00:00', 'America/Toronto'));
    $chili = aDinnerForThePage('Chili');
    $plan = aPlannedWindowOf($chili, $chili, $chili, $chili);

    Carbon::setTestNow(Carbon::parse('2026-01-10 08:00:00', 'America/Toronto'));

    $thursday = theNight($plan, 0);
    $saturday = theNight($plan, 2);

    Livewire::test(Plan::class)
        // The page opens on the window being cooked out of, because the next shop
        // has nothing planned yet.
        ->assertSee('Thu 8 Jan')
        ->assertSee('Cooked')
        ->assertSee('it is the record of what was cooked')
        // Nothing on a past night, and everything on a night still to come.
        ->assertDontSee('reroll('.$thursday->id.')', escape: false)
        ->assertDontSee('lock('.$thursday->id.')', escape: false)
        ->assertDontSee('change('.$thursday->id.')', escape: false)
        ->assertSee('reroll('.$saturday->id.')', escape: false)
        ->assertSee('change('.$saturday->id.')', escape: false);
});

/*
|--------------------------------------------------------------------------
| A dinner the household removed from the vault
|--------------------------------------------------------------------------
*/

it('shows a retired dinner on a locked night as out of the vault, and offers the unlock', function () {
    // Retiring keeps a locked night's meal on purpose (MM-15), and MM-15's own
    // warning sends the household here to unlock it.
    $chili = aDinnerForThePage('Chili');
    $plan = aPlannedWindowOf($chili);

    $planner = new MealPlanner;
    $monday = theNight($plan, 0);
    $planner->lockNight($monday);
    $chili->retire();

    Livewire::test(Plan::class)
        ->assertSee('Chili')
        ->assertSee('Out of the vault')
        ->assertSee('unlock it and the picker chooses again')
        ->assertSee('unlock('.$monday->id.')', escape: false);
});

it('shows a retired freezer meal as out of the stash', function () {
    $soup = FreezerItem::factory()->portions(2)->create(['name' => 'Frozen minestrone']);
    $plan = aPlannedWindowOf($soup);

    (new MealPlanner)->lockNight(theNight($plan, 0));
    $soup->retire();

    Livewire::test(Plan::class)
        ->assertSee('Frozen minestrone')
        ->assertSee('Out of the stash');
});

/*
|--------------------------------------------------------------------------
| The grocery list
|--------------------------------------------------------------------------
*/

it('shows the list under the meals, with what each line is for', function () {
    $chili = aDinnerForThePage('Chili', 'Ground beef', 2, 'lb');
    KidBackupFood::factory()->create(['name' => 'Chicken nuggets', 'quantity' => 1, 'unit' => 'bag']);

    aPlannedWindowOf($chili);

    Livewire::test(Plan::class)
        ->assertSeeInOrder(['The nights', 'Chili', 'Grocery list', 'Ground beef'])
        ->assertSee('Ground beef — 2 lb')
        ->assertSee('Chicken nuggets — 1 bag')
        // The kid off-ramp inventory goes on every list whatever is cooking (MM-7).
        ->assertSee('Kid backup')
        ->assertSee('0 of 2 crossed off');
});

it('reads the stored list through currentFor, so an edited off-ramp reaches the fridge', function () {
    // Editing the kid off-ramp inventory touches no plan at all (MM-15), so a page
    // that read the list exactly as stored would show yesterday's list with
    // nothing to warn about. currentFor() is what corrects it.
    $chili = aDinnerForThePage('Chili');
    $nuggets = KidBackupFood::factory()->create(['name' => 'Chicken nuggets', 'quantity' => 1, 'unit' => 'bag']);

    aPlannedWindowOf($chili);

    $nuggets->update(['name' => 'Fish fingers']);

    Livewire::test(Plan::class)
        ->assertSee('Fish fingers — 1 bag')
        ->assertDontSee('Chicken nuggets');
});

it('keeps two lines for one ingredient side by side under one heading', function () {
    // A bag of tortillas from the off-ramp and the eight the tacos want: nothing
    // converts between units, so they are two lines read together (MM-7).
    $tacos = aDinnerForThePage('White Boy Tacos', 'Tortillas', 8, 'count');
    KidBackupFood::factory()->create(['name' => 'Tortillas', 'quantity' => 1, 'unit' => 'bag']);

    aPlannedWindowOf($tacos);

    $html = Livewire::test(Plan::class)
        ->assertSeeInOrder(['Tortillas — 1 bag', 'Tortillas — 8 count'])
        // The line says which meals want it, and the off-ramp is one of them.
        ->assertSee('Kid backup')
        ->html();

    // One heading, not two sections apart: every line for a name takes the first
    // real store section any of them gave.
    expect(theSectionHeadingsOn($html))->toBe(['Meat']);
});

it('shows the pantry basics as the short look-dont-buy section', function () {
    $chili = aDinnerForThePage('Chili');
    $chili->ingredients()->create([
        'name' => 'Olive oil',
        'quantity' => null,
        'unit' => null,
        'pantry_basic' => true,
    ]);

    aPlannedWindowOf($chili);

    Livewire::test(Plan::class)
        ->assertSee('Check you have')
        ->assertSee('look, don’t buy')
        ->assertSee('Olive oil');
});

it('says so when there is nothing to buy', function () {
    $planner = new MealPlanner;
    $plan = $planner->planWindow();

    foreach ($plan->nights as $night) {
        $planner->setOverride($night, cook: CookAssignment::Nobody, note: 'Away');
    }

    Livewire::test(Plan::class)->assertSee('Nothing to buy for this window');
});

/*
|--------------------------------------------------------------------------
| The warning the fridge is owed
|--------------------------------------------------------------------------
*/

it('warns when the plan changed after the shop', function () {
    $chili = aDinnerForThePage('Chili');
    $pasta = aDinnerForThePage('Quick Pasta', 'Pasta', 500, 'g');

    $plan = aPlannedWindowOf($chili);

    // Before the shop there is nothing to warn about.
    Livewire::test(Plan::class)->assertDontSee('The plan changed after the shop');

    // Back from the 10:00 shop, the household swaps Monday's dinner.
    Carbon::setTestNow(Carbon::parse('2026-01-11 14:00:00', 'America/Toronto'));

    Livewire::test(Plan::class)
        ->call('change', theNight($plan, 0)->id)
        ->set('meal', 'recipe:'.$pasta->id)
        ->call('choose', theNight($plan, 0)->id)
        ->assertSee('The plan changed after the shop')
        ->assertSee('may not be in the fridge');

    // It is the plan's own answer that drives it, not a comparison in the view.
    expect($plan->refresh()->groceryListChangedAfterShopping())->toBeTrue();
});

it('warns the same way when the change only took lines off the list', function () {
    // The warning is about the list no longer being the one that was carried
    // round the shop. Saying things were "added" is only half of that: a night
    // off takes lines away, and what was bought for it is now spare.
    $chili = aDinnerForThePage('Chili');
    $plan = aPlannedWindowOf($chili, $chili);

    Carbon::setTestNow(Carbon::parse('2026-01-11 14:00:00', 'America/Toronto'));

    Livewire::test(Plan::class)
        ->call('change', theNight($plan, 0)->id)
        ->call('nightOff', theNight($plan, 0)->id)
        ->assertSee('The plan changed after the shop')
        ->assertSee('added or taken off');
});

it('says nothing about the shop when the household no longer shops that day', function () {
    $chili = aDinnerForThePage('Chili');
    $plan = aPlannedWindowOf($chili);

    Carbon::setTestNow(Carbon::parse('2026-01-11 14:00:00', 'America/Toronto'));
    PlanGroceryItem::query()->firstWhere('name', 'Ground beef')->delete();
    $plan->refresh()->recordGroceryListChange();

    // The shopping days are a setting (MM-4); a plan keeps the date it was made
    // for. "We can't tell" must not read as "it changed".
    HouseholdSettings::set(HouseholdSettings::KEY_SHOPPING_TIMES, [
        ['weekday' => 'tuesday', 'time' => '17:00'],
    ]);

    Livewire::test(Plan::class)->assertDontSee('The plan changed after the shop');
});

/*
|--------------------------------------------------------------------------
| Ticking, from two phones
|--------------------------------------------------------------------------
*/

it('crosses a line off, and puts it back', function () {
    $chili = aDinnerForThePage('Chili');
    aPlannedWindowOf($chili);

    $beef = PlanGroceryItem::query()->firstWhere('name', 'Ground beef');

    Livewire::test(Plan::class)
        ->call('tick', $beef->id)
        ->assertSee('1 of 1 crossed off');

    expect($beef->refresh()->checked)->toBeTrue()
        ->and($beef->checked_at)->not->toBeNull();

    Livewire::test(Plan::class)
        ->call('untick', $beef->id)
        ->assertSee('0 of 1 crossed off');

    expect($beef->refresh()->checked)->toBeFalse()
        ->and($beef->checked_at)->toBeNull();
});

it('shows one phone the tick the other one made', function () {
    $chili = aDinnerForThePage('Chili');
    aPlannedWindowOf($chili);

    $beef = PlanGroceryItem::query()->firstWhere('name', 'Ground beef');

    $atTheFridge = Livewire::test(Plan::class);
    $inTheShop = Livewire::test(Plan::class)->assertSee('0 of 1 crossed off');

    $atTheFridge->call('tick', $beef->id);

    // The other phone re-reads the stored list, which is why it is stored (MM-3).
    $inTheShop->refresh()->assertSee('1 of 1 crossed off');
});

it('leaves one timestamp when both phones tick the same line', function () {
    // Both partners are looking at the same unticked line, so both requests say
    // "cross it off". check() settles that in the database: the first tick wins
    // and the second cannot move the timestamp (MM-7).
    $chili = aDinnerForThePage('Chili');
    aPlannedWindowOf($chili);

    $beef = PlanGroceryItem::query()->firstWhere('name', 'Ground beef');

    $onePhone = Livewire::test(Plan::class);
    $theOther = Livewire::test(Plan::class);

    $onePhone->call('tick', $beef->id);
    $firstTick = $beef->refresh()->checked_at;

    Carbon::setTestNow(Carbon::parse('2026-01-11 08:05:00', 'America/Toronto'));
    $theOther->call('tick', $beef->id)->assertSee('1 of 1 crossed off');

    expect($beef->refresh()->checked)->toBeTrue()
        ->and($beef->checked_at->eq($firstTick))->toBeTrue();
});

it('shows the box the other phone left, not the one this phone tapped', function () {
    // The bug this pins: Livewire patches the `checked` attribute, and a box the
    // household has already tapped keeps the state the browser gave it. So a line
    // the other phone has put back on the list could still show crossed off, and
    // the next tap would do the opposite of what the box showed — something goes
    // unbought. Keying the line on its state makes the morph replace the box
    // rather than patch it.
    $chili = aDinnerForThePage('Chili');
    aPlannedWindowOf($chili);

    $beef = PlanGroceryItem::query()->firstWhere('name', 'Ground beef');

    $atTheFridge = Livewire::test(Plan::class);

    expect(theCheckboxFor($atTheFridge->html(), $beef->id))
        ->toContain('wire:click="tick(')
        ->not->toContain('checked');

    $atTheFridge->call('tick', $beef->id);
    $ticked = $atTheFridge->html();

    expect(theCheckboxFor($ticked, $beef->id))
        ->toContain('checked')
        ->toContain('wire:click="untick(')
        ->and($ticked)->toContain('wire:key="line-'.$beef->id.'-1"');

    // The other phone puts it back on the list.
    Livewire::test(Plan::class)->call('untick', $beef->id);

    $unticked = $atTheFridge->refresh()->html();

    expect(theCheckboxFor($unticked, $beef->id))
        ->not->toContain('checked')
        ->and($unticked)
        // A different element, so the browser cannot keep the box it was given.
        ->toContain('wire:key="line-'.$beef->id.'-0"')
        ->toContain('0 of 1 crossed off');
});

it('keeps refreshing while one night’s controls are open', function () {
    // The phone looking at a night is the phone whose list goes stale otherwise,
    // and a stale list is what makes a checkbox disagree with the database.
    $chili = aDinnerForThePage('Chili');
    $plan = aPlannedWindowOf($chili);

    $page = Livewire::test(Plan::class);

    expect($page->html())->toContain('wire:poll');

    $page->call('change', theNight($plan, 0)->id);

    expect($page->html())->toContain('wire:poll');
});

it('says so when a line has gone off the list under a phone', function () {
    $chili = aDinnerForThePage('Chili');
    aPlannedWindowOf($chili);

    $beef = PlanGroceryItem::query()->firstWhere('name', 'Ground beef');
    $page = Livewire::test(Plan::class);

    $beef->delete();

    $page->call('tick', $beef->id)->assertSee('not on the list any more');
});

it('says the list could not be made, and shows the one last made, rather than a 500 (MM-24)', function () {
    // An ingredient edited after planning leaves the list behind (MM-15), so the
    // page's read has to make it again, and that is the read that cannot succeed.
    // The dinner change that went through is the planner's own test's business.
    $chili = aDinnerForThePage('Chili');
    aPlannedWindowOf($chili);
    $chili->ingredients()->first()->update(['quantity' => 2]);
    app()->instance(GroceryListBuilder::class, aListThatCannotBeMade());

    Livewire::test(Plan::class)
        ->assertSee('The shopping list could not be made again just now')
        ->assertSee('Ground beef — 1 lb')
        ->assertDontSee('Ground beef — 2 lb');
});

it('shows the same capped time on the plan card for a freezer meal once the solo cap is raised', function () {
    // MM-18 + MM-20: at 30 minutes the stash stays open, and the card says the time
    // the picker allowed beside the cook, as it does for a recipe.
    HouseholdSettings::set(HouseholdSettings::KEY_COOK_NAMES, ['me' => 'Adrian', 'partner' => 'Milly']);
    HouseholdSettings::set(HouseholdSettings::KEY_PARTNER_SOLO_EFFORT_CAP, EffortTier::Workhorse30->value);
    theWeekIs([Weekday::Monday->value => [CookAssignment::Partner, EffortTier::Project60]], CookAssignment::Nobody);
    FreezerItem::factory()->portions(3)->create(['name' => 'Frozen minestrone']);

    (new MealPlanner)->planWindow();

    Livewire::test(Plan::class)
        ->assertSee('Frozen minestrone')
        ->assertSeeInOrder(['Milly', '30-min workhorse (capped from 60-min+ project)'])
        ->assertDontSee('Nothing fits');
});

/*
|--------------------------------------------------------------------------
| The new look (MM-37)
|--------------------------------------------------------------------------
|
| Only the look changed, but three things on a night are new to the page: what
| to start ahead, the raw split on a line of its own, and the dish's photo. And
| a badge row above the nights.
|
*/

it('puts the shop, what is still to buy and the projects in a row of badges', function () {
    $chili = aDinnerForThePage('Chili');
    $plan = aPlannedWindowOf($chili);
    $beef = $plan->groceryItems()->firstWhere('name', 'Ground beef');

    $page = Livewire::test(Plan::class);
    preg_match('/<div[^>]*data-testid="plan-badges"[\s\S]*?<\/div>/', $page->html(), $badges);

    expect($badges[0] ?? '')->toContain('Shop Sun 11 Jan, 10:00 am')->toContain('1 to buy');

    $page->call('tick', $beef->id);
    preg_match('/<div[^>]*data-testid="plan-badges"[\s\S]*?<\/div>/', $page->html(), $badges);

    expect($badges[0] ?? '')->toContain('0 to buy');
});

it('says on the night what has to be started ahead, with the day it starts', function () {
    // Dinner is at 6:00 pm (the starting setting), so a 24-hour soak for Tuesday's
    // chili starts at 6:00 pm on Monday, in the dashboard's and Slack's words.
    $chili = aDinnerForThePage('Chili');
    $chili->prepSteps()->create(['description' => 'Soak the black beans', 'lead_time_hours' => 24, 'position' => 1]);
    $chili->prepSteps()->create(['description' => 'Chop the onions', 'lead_time_hours' => 0, 'position' => 2]);

    aPlannedWindowOf(aDinnerForThePage('Quick Pasta'), $chili);

    Livewire::test(Plan::class)
        ->assertSeeInOrder(['Tue 13 Jan', 'Chili', 'Soak the black beans — Start by 6:00 pm on Mon 12 Jan'])
        // A step with no lead time is part of cooking, not something to start ahead.
        ->assertDontSee('Chop the onions');
});

it('shows the raw split on a line of its own, and not again in the planner’s words', function () {
    $beef = BulkIngredient::query()->create(['name' => 'Ground beef', 'fridge_life_days' => 2]);
    $bulgogi = aDinnerForThePage('Beef Bulgogi');
    $tacos = aDinnerForThePage('White Boy Tacos');
    $bulgogi->bulkIngredients()->attach($beef);
    $tacos->bulkIngredients()->attach($beef);

    aPlannedWindowOf($bulgogi, $tacos);

    $html = Livewire::test(Plan::class)->html();
    $split = 'Ground beef: use half, put the rest back raw for White Boy Tacos on Tue 13 Jan.';

    expect(substr_count($html, $split))->toBe(1)
        ->and(substr_count($html, 'mdi-call-split'))->toBe(2)
        ->and($html)->toContain('Ground beef: the raw half put back from Beef Bulgogi on Mon 12 Jan.');
});

it('shows a dish’s photo in its circle, and the dinner icon when it has none', function () {
    Storage::fake(PhotoStore::DISK);

    $chili = aDinnerForThePage('Chili');
    $chili->update(['photo' => PhotoStore::put(PhotoImage::resize(aPhoto()))]);

    aPlannedWindowOf($chili, aDinnerForThePage('Quick Pasta'));

    $html = Livewire::test(Plan::class)->html();

    // Decorative, since the dish's name is printed beside it.
    preg_match('/<img[^>]*src="\/photos\/'.$chili->photo.'-small.jpg"[^>]*>/', $html, $photo);

    expect($photo[0] ?? '')->toContain('alt=""')
        ->and($html)->toContain('aria-label="No photo yet"')
        ->not->toContain('alt="Chili"');
});
