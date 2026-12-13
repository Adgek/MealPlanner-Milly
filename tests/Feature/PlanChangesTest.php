<?php

use App\Enums\CookableBy;
use App\Enums\CookAssignment;
use App\Enums\EffortTier;
use App\Enums\NightSelection;
use App\Livewire\Plan;
use App\Models\CookScheduleNight;
use App\Models\FreezerItem;
use App\Models\Plan as PlanRecord;
use App\Models\PlanGroceryItem;
use App\Models\Recipe;
use App\Planning\MealPlanner;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * The five changes the household can make to one night from the plan page, and
 * what each of them is refused for.
 *
 * Every one of them goes through MealPlanner, so the grocery list is made again
 * inside the planner's own transaction (MM-7) — these check that the page really
 * does change the plan *and* the stored list, because a page that changed one
 * without the other is how the household ends up at the till without the beef.
 *
 * Time is frozen at Sunday 11 January 2026 at 8:00 am: the next shop is that
 * morning, and the window it buys for is Monday the 12th to Wednesday the 14th.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-01-11 08:00:00', 'America/Toronto'));
    theWeekIs();
});

afterEach(fn () => Carbon::setTestNow());

/**
 * A recipe with one ingredient, so a change to the plan is visible on the list.
 */
function aMeal(
    string $name,
    string $ingredient,
    CookableBy $cookableBy = CookableBy::Both,
    EffortTier $effort = EffortTier::Workhorse30,
): Recipe {
    $recipe = Recipe::factory()->create([
        'name' => $name,
        'cookable_by' => $cookableBy,
        'effort_tier' => $effort,
    ]);

    $recipe->ingredients()->create([
        'name' => $ingredient,
        'quantity' => 1,
        'unit' => 'lb',
        'store_section' => 'Meat',
    ]);

    return $recipe;
}

function theGroceryLine(string $name): ?PlanGroceryItem
{
    return PlanGroceryItem::query()->firstWhere('name', $name);
}

/**
 * A window planned before it began and read from a day inside it: the first
 * nights have been cooked, the last ones have not.
 *
 * The only way a night that has gone by appears on this page, and the state every
 * refusal below is about.
 */
function aWindowCookedHalfway(Recipe|FreezerItem ...$dinners): PlanRecord
{
    Carbon::setTestNow(Carbon::parse('2026-01-07 08:00:00', 'America/Toronto'));
    $plan = aPlannedWindowOf(...$dinners);

    // Saturday: Thursday and Friday were cooked, Saturday and Sunday have not.
    Carbon::setTestNow(Carbon::parse('2026-01-10 08:00:00', 'America/Toronto'));

    return $plan->refresh();
}

/*
|--------------------------------------------------------------------------
| Re-roll
|--------------------------------------------------------------------------
*/

it('re-rolls one night, and buys for what it landed on', function () {
    $chili = aMeal('Chili', 'Ground beef');
    $pasta = aMeal('Quick Pasta', 'Pasta');
    $pupusas = aMeal('Pupusas', 'Masa harina');
    $tacos = aMeal('White Boy Tacos', 'Tortillas');

    $plan = aPlannedWindowOf($chili, $pasta, $pupusas);

    // Only the tacos are left for Tuesday: the other two are on the nights
    // either side of it, and a re-roll never hands back the same meal.
    Livewire::test(Plan::class)
        ->call('reroll', theNight($plan, 1)->id)
        ->assertSee('Tue 13 Jan is now White Boy Tacos.');

    expect(theNight($plan, 1)->recipe_id)->toBe($tacos->id)
        ->and(theGroceryLine('Tortillas'))->not->toBeNull()
        ->and(theGroceryLine('Tortillas')->checked)->toBeFalse()
        ->and(theGroceryLine('Pasta'))->toBeNull();
});

it('says what a re-roll really landed on, even when that is what it had', function () {
    // Nothing else fits, so MM-6 keeps the dinner rather than emptying the night.
    // The page reads the outcome back off the night instead of promising a change.
    $chili = aMeal('Chili', 'Ground beef');
    $plan = aPlannedWindowOf($chili);

    Livewire::test(Plan::class)
        ->call('reroll', theNight($plan, 0)->id)
        ->assertSee('Mon 12 Jan is now Chili.')
        ->assertSee('Kept Chili: nothing else fits.');

    expect(theNight($plan, 0)->recipe_id)->toBe($chili->id);
});

it('does not offer a re-roll on a locked night, and refuses one', function () {
    $chili = aMeal('Chili', 'Ground beef');
    $pasta = aMeal('Quick Pasta', 'Pasta');
    $plan = aPlannedWindowOf($chili, $pasta, $pasta);

    $monday = theNight($plan, 0);
    (new MealPlanner)->lockNight($monday);

    Livewire::test(Plan::class)
        ->assertDontSee('reroll('.$monday->id.')', escape: false)
        // The planner refuses it too, which is what the page would hit if the
        // other phone locked the night a moment ago.
        ->call('reroll', $monday->id)
        ->assertSee('Nothing changed.')
        ->assertSee('is locked. Unlock it before re-rolling it.');

    expect(theNight($plan, 0)->recipe_id)->toBe($chili->id);
});

/*
|--------------------------------------------------------------------------
| Lock and unlock
|--------------------------------------------------------------------------
*/

it('refuses in the dates the page is written in', function () {
    // A refusal lands in front of the household at the fridge, so it has to read
    // like the rest of the page: "Mon 12 Jan", not "2026-01-12", and a freezer
    // meal by its name rather than in brackets.
    $chili = aMeal('Chili', 'Ground beef');
    $soup = FreezerItem::factory()->portions(1)->create(['name' => 'Frozen minestrone']);
    $plan = aPlannedWindowOf($chili, $chili);
    $monday = theNight($plan, 0);
    $tuesday = theNight($plan, 1);

    (new MealPlanner)->lockNight($monday);

    Livewire::test(Plan::class)
        ->call('reroll', $monday->id)
        ->assertSee('Mon 12 Jan is locked')
        ->assertDontSee('2026-01-12');

    $theOther = Livewire::test(Plan::class)
        ->call('change', $tuesday->id)
        ->set('meal', 'freezer:'.$soup->id);

    $soup->update(['portions_left' => 0]);

    $theOther->call('choose', $tuesday->id)
        ->assertSee('no portions of Frozen minestrone left')
        ->assertDontSee('[Frozen minestrone]');
});

it('locks a night, and a re-plan leaves it exactly as it is', function () {
    $chili = aMeal('Chili', 'Ground beef');
    $pasta = aMeal('Quick Pasta', 'Pasta');
    $plan = aPlannedWindowOf($chili, $pasta, $pasta);

    theGroceryLine('Ground beef')->check();

    Livewire::test(Plan::class)
        ->call('lock', theNight($plan, 0)->id)
        ->assertSee('Mon 12 Jan is locked')
        ->assertSee('Unlock');

    expect(theNight($plan, 0)->is_locked)->toBeTrue();

    (new MealPlanner)->planWindow(replan: true);

    expect(theNight($plan, 0)->recipe_id)->toBe($chili->id)
        // A lock changes no dinner, so there is nothing for the list to do — and
        // the tick the household made at the fridge is still theirs.
        ->and(theGroceryLine('Ground beef')->checked)->toBeTrue();
});

it('unlocks a night, so the picker can have it again', function () {
    $chili = aMeal('Chili', 'Ground beef');
    $pasta = aMeal('Quick Pasta', 'Pasta');
    $plan = aPlannedWindowOf($chili, $pasta, $pasta);

    $monday = theNight($plan, 0);
    (new MealPlanner)->lockNight($monday);

    Livewire::test(Plan::class)
        ->call('unlock', $monday->id)
        ->assertSee('Mon 12 Jan is unlocked')
        ->assertSee('reroll('.$monday->id.')', escape: false);

    expect(theNight($plan, 0)->is_locked)->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| Choosing a dinner by hand
|--------------------------------------------------------------------------
*/

it('puts a chosen recipe on a night, whatever the picking rules would say', function () {
    // A 60-minute project on a 15-minute night: the household's own choice wins
    // (docs/decisions.md, "Plan review").
    $chili = aMeal('Chili', 'Ground beef');
    $project = aMeal('Beef Bulgogi', 'Short ribs', effort: EffortTier::Project60);
    theWeekIs(timeBudget: EffortTier::Chaos15);

    $plan = aPlannedWindowOf($chili);

    Livewire::test(Plan::class)
        ->call('change', theNight($plan, 0)->id)
        ->set('meal', 'recipe:'.$project->id)
        ->call('choose', theNight($plan, 0)->id)
        ->assertSee('Mon 12 Jan is now Beef Bulgogi');

    expect(theNight($plan, 0)->recipe_id)->toBe($project->id)
        ->and(theGroceryLine('Short ribs'))->not->toBeNull()
        ->and(theGroceryLine('Ground beef'))->toBeNull();
});

it('locks the night it puts a chosen dinner on, and says so', function () {
    // The household's own choice does not answer to the picking rules (MM-6), so
    // it must not answer to the other phone's re-roll either. Choosing locks.
    $chili = aMeal('Chili', 'Ground beef');
    $project = aMeal('Beef Bulgogi', 'Short ribs', effort: EffortTier::Project60);

    $plan = aPlannedWindowOf($chili);
    $monday = theNight($plan, 0);

    Livewire::test(Plan::class)
        ->call('change', $monday->id)
        ->set('meal', 'recipe:'.$project->id)
        ->call('choose', $monday->id)
        ->assertSee('Mon 12 Jan is now Beef Bulgogi, and locked')
        // So the night offers the way back out of it.
        ->assertSee('unlock('.$monday->id.')', escape: false)
        ->assertDontSee('reroll('.$monday->id.')', escape: false);

    expect(theNight($plan, 0)->is_locked)->toBeTrue();
});

it('keeps a hand-picked dinner through a one-off change', function () {
    // "Change this date only", with nothing in the form but a reason, used to put
    // the picking rules back in charge: a 60-minute project the household had
    // chosen for a 30-minute night became something that fitted.
    $chili = aMeal('Chili', 'Ground beef');
    $project = aMeal('Beef Bulgogi', 'Short ribs', effort: EffortTier::Project60);

    $plan = aPlannedWindowOf($chili);
    $monday = theNight($plan, 0);

    $page = Livewire::test(Plan::class)
        ->call('change', $monday->id)
        ->set('meal', 'recipe:'.$project->id)
        ->call('choose', $monday->id);

    $page->call('change', $monday->id)
        ->set('note', 'Long evening, no rush')
        ->call('overrideNight', $monday->id)
        ->assertSee('Mon 12 Jan is just for this date now')
        ->assertDontSee('The dinner is now');

    expect(theNight($plan, 0)->recipe_id)->toBe($project->id)
        ->and(theGroceryLine('Short ribs'))->not->toBeNull();
});

it('keeps a hand-picked dinner when the night goes back to the week', function () {
    $chili = aMeal('Chili', 'Ground beef');
    $project = aMeal('Beef Bulgogi', 'Short ribs', effort: EffortTier::Project60);

    $plan = aPlannedWindowOf($chili);
    $monday = theNight($plan, 0);

    $page = Livewire::test(Plan::class)
        ->call('change', $monday->id)
        ->set('meal', 'recipe:'.$project->id)
        ->call('choose', $monday->id);

    $page->call('change', $monday->id)
        ->set('cook', CookAssignment::Partner->value)
        ->call('overrideNight', $monday->id)
        ->call('backToTheWeek', $monday->id)
        ->assertSee('Mon 12 Jan is back on the normal week')
        ->assertDontSee('The dinner is now');

    expect(theNight($plan, 0)->recipe_id)->toBe($project->id);
});

it('refuses a re-roll the other phone’s hand-pick has settled', function () {
    // Two phones: one chose the dinner a moment ago, the other is still showing
    // the Re-roll button from before that. The stale tap must not undo it.
    $chili = aMeal('Chili', 'Ground beef');
    $pasta = aMeal('Quick Pasta', 'Pasta');
    $tacos = aMeal('White Boy Tacos', 'Tortillas');

    $plan = aPlannedWindowOf($chili, $pasta);
    $monday = theNight($plan, 0);

    $stale = Livewire::test(Plan::class)->assertSee('reroll('.$monday->id.')', escape: false);

    Livewire::test(Plan::class)
        ->call('change', $monday->id)
        ->set('meal', 'recipe:'.$tacos->id)
        ->call('choose', $monday->id);

    $stale->call('reroll', $monday->id)
        ->assertSee('Nothing changed.')
        ->assertSee('is locked');

    expect(theNight($plan, 0)->recipe_id)->toBe($tacos->id);
});

it('puts a freezer meal on a night and spends a portion', function () {
    $chili = aMeal('Chili', 'Ground beef');
    $soup = FreezerItem::factory()->portions(2)->create(['name' => 'Frozen minestrone']);

    $plan = aPlannedWindowOf($chili);

    Livewire::test(Plan::class)
        ->call('change', theNight($plan, 0)->id)
        ->set('meal', 'freezer:'.$soup->id)
        ->call('choose', theNight($plan, 0)->id)
        ->assertSee('Mon 12 Jan is now Frozen minestrone (from the freezer)');

    expect(theNight($plan, 0)->selection)->toBe(NightSelection::FreezerItem)
        ->and($soup->refresh()->portions_left)->toBe(1)
        // A freezer meal was shopped for weeks ago, so nothing is bought for it.
        ->and(theGroceryLine('Ground beef'))->toBeNull();
});

it('asks for a dinner before putting one on', function () {
    $chili = aMeal('Chili', 'Ground beef');
    $plan = aPlannedWindowOf($chili);

    Livewire::test(Plan::class)
        ->call('change', theNight($plan, 0)->id)
        ->call('choose', theNight($plan, 0)->id)
        ->assertSee('Pick a dinner first');
});

it('refuses a dinner the household has taken out of the vault', function () {
    $chili = aMeal('Chili', 'Ground beef');
    $pasta = aMeal('Quick Pasta', 'Pasta');
    $plan = aPlannedWindowOf($chili);

    $page = Livewire::test(Plan::class)
        ->call('change', theNight($plan, 0)->id)
        ->set('meal', 'recipe:'.$pasta->id);

    // Retired on the other phone while this one had the picker open (MM-15).
    $pasta->retire();

    $page->call('choose', theNight($plan, 0)->id)
        ->assertSee('not in the vault any more');

    expect(theNight($plan, 0)->recipe_id)->toBe($chili->id);
});

it('turns the planner refusing into a sentence, not a 500', function () {
    // The last portion of the soup, and both phones go for it. Planning a freezer
    // meal spends a portion, so the planner refuses the second one
    // (PlanningException::noPortionsLeft), and the page catches it at the boundary.
    // The list asks first (MM-19), so this is the case where the other phone won.
    $chili = aMeal('Chili', 'Ground beef');
    $soup = FreezerItem::factory()->portions(1)->create(['name' => 'Frozen minestrone']);

    $plan = aPlannedWindowOf($chili, $chili, $chili);
    $monday = theNight($plan, 0);
    $tuesday = theNight($plan, 1);

    $onePhone = Livewire::test(Plan::class)
        ->call('change', $monday->id)
        ->set('meal', 'freezer:'.$soup->id);

    $theOther = Livewire::test(Plan::class)
        ->call('change', $tuesday->id)
        ->set('meal', 'freezer:'.$soup->id);

    $onePhone->call('choose', $monday->id)->assertSee('Mon 12 Jan is now Frozen minestrone');

    $theOther->call('choose', $tuesday->id)
        ->assertOk()
        ->assertSee('Nothing changed.')
        ->assertSee('There are no portions of Frozen minestrone left in the freezer, so it can\'t go on Tue 13 Jan.');

    expect($soup->refresh()->portions_left)->toBe(0)
        ->and(theNight($plan, 1)->recipe_id)->toBe($chili->id);
});

it('offers a meal already on another night of the window, marked as such, and puts it on', function () {
    // The household may have chili on Monday and want it on Tuesday too: the
    // choice is theirs (MM-19), and the list says where the meal already is.
    $chili = aMeal('Chili', 'Ground beef');
    $pasta = aMeal('Quick Pasta', 'Pasta');
    $plan = aPlannedWindowOf($chili, $pasta);
    $tuesday = theNight($plan, 1);

    Livewire::test(Plan::class)
        ->call('change', $tuesday->id)
        ->assertSee('Chili — 30-min workhorse (already on Mon 12 Jan)')
        ->assertDontSee('Quick Pasta — 30-min workhorse (already')
        ->set('meal', 'recipe:'.$chili->id)
        ->call('choose', $tuesday->id)
        ->assertSee('Tue 13 Jan is now Chili');

    expect(theNight($plan, 0)->recipe_id)->toBe($chili->id)
        ->and(theNight($plan, 1)->recipe_id)->toBe($chili->id);
});

it('leaves a freezer meal with no portions out of the Choose list', function () {
    // It cannot be chosen, so it is not offered: the list is the page asking
    // before it offers a choice, not after a tap.
    $chili = aMeal('Chili', 'Ground beef');
    $empty = FreezerItem::factory()->empty()->create(['name' => 'Frozen minestrone']);
    FreezerItem::factory()->portions(2)->create(['name' => 'Frozen chili']);
    $plan = aPlannedWindowOf($chili);

    // Not as an option. (It is still named in the freezer stash counts further
    // down the page, MM-12, as "none left".)
    Livewire::test(Plan::class)
        ->call('change', theNight($plan, 1)->id)
        ->assertSee('Frozen chili — 2 portions left')
        ->assertDontSee('value="freezer:'.$empty->id.'"', escape: false)
        ->assertDontSee('Frozen minestrone —');
});

/*
|--------------------------------------------------------------------------
| Who cooks, and how long they have
|--------------------------------------------------------------------------
*/

it('changes who cooks and how long they have, for that date only', function () {
    $chili = aMeal('Chili', 'Ground beef');
    $pupusas = aMeal('Pupusas', 'Masa harina', CookableBy::Partner, EffortTier::Chaos15);

    $plan = aPlannedWindowOf($chili, $chili, $chili);

    Livewire::test(Plan::class)
        ->call('change', theNight($plan, 0)->id)
        ->set('cook', CookAssignment::Partner->value)
        ->set('timeAvailable', EffortTier::Chaos15->value)
        ->set('note', 'I am out at a work thing')
        ->call('overrideNight', theNight($plan, 0)->id)
        ->assertSee('Mon 12 Jan is just for this date now: Partner, 15-min chaos.')
        // The 30-minute chili does not fit my partner's solo night, so the
        // planner picks again and the page says what it landed on (MM-6).
        ->assertSee('The dinner is now Pupusas.');

    $monday = theNight($plan, 0);

    expect($monday->cook)->toBe(CookAssignment::Partner)
        ->and($monday->time_budget)->toBe(EffortTier::Chaos15)
        ->and($monday->override_note)->toBe('I am out at a work thing')
        ->and($monday->overrides_schedule)->toBeTrue()
        ->and($monday->recipe_id)->toBe($pupusas->id)
        // The list follows the dinner.
        ->and(theGroceryLine('Masa harina'))->not->toBeNull()
        ->and(theGroceryLine('Ground beef')->quantity)->toBe(2.0);

    // The normal week in Settings is untouched: this is one date, not a rule.
    $monthly = CookScheduleNight::query()->firstWhere('weekday', 'monday');

    expect($monthly->cook)->toBe(CookAssignment::Together)
        ->and($monthly->time_budget)->toBe(EffortTier::Workhorse30);
});

it('keeps the dinner when the one-off change still suits it', function () {
    $chili = aMeal('Chili', 'Ground beef');
    $plan = aPlannedWindowOf($chili, $chili, $chili);

    Livewire::test(Plan::class)
        ->call('change', theNight($plan, 0)->id)
        ->set('cook', CookAssignment::Me->value)
        ->call('overrideNight', theNight($plan, 0)->id)
        ->assertSee('Mon 12 Jan is just for this date now: Me, 30-min workhorse.')
        ->assertDontSee('The dinner is now');

    expect(theNight($plan, 0)->recipe_id)->toBe($chili->id)
        ->and(theGroceryLine('Ground beef')->quantity)->toBe(3.0);
});

it('pins the date even when the form has nothing new to say', function () {
    // The button says "change this date only", so pressing it does that: the
    // night keeps the cook and the time it has, and a re-plan stops refreshing
    // them from the weekly schedule. Saying anything else in the banner would be
    // untrue.
    $chili = aMeal('Chili', 'Ground beef');
    $plan = aPlannedWindowOf($chili);

    Livewire::test(Plan::class)
        ->call('overrideNight', theNight($plan, 0)->id)
        ->assertSee('Mon 12 Jan is just for this date now: Together, 30-min workhorse.');

    $monday = theNight($plan, 0);

    expect($monday->overrides_schedule)->toBeTrue()
        ->and($monday->cook)->toBe(CookAssignment::Together)
        ->and($monday->time_budget)->toBe(EffortTier::Workhorse30)
        ->and($monday->recipe_id)->toBe($chili->id);
});

it('marks a night off, and buys nothing for it', function () {
    $chili = aMeal('Chili', 'Ground beef');
    $plan = aPlannedWindowOf($chili, $chili, $chili);

    expect(theGroceryLine('Ground beef')->quantity)->toBe(3.0);

    Livewire::test(Plan::class)
        ->call('change', theNight($plan, 0)->id)
        ->set('note', 'Eating out')
        ->call('nightOff', theNight($plan, 0)->id)
        ->assertSee('Mon 12 Jan is a night off')
        ->assertSee('Nobody cooking — Eating out');

    $monday = theNight($plan, 0);

    expect($monday->selection)->toBe(NightSelection::NightOff)
        ->and($monday->cook)->toBe(CookAssignment::Nobody)
        ->and($monday->override_note)->toBe('Eating out')
        ->and(theGroceryLine('Ground beef')->quantity)->toBe(2.0);
});

it('takes a night off without being told why, and invents no reason', function () {
    // "Leftovers or eating out" was the page's own words for an empty box, stored
    // as though the household had typed them — so it came back in the box the
    // next time they opened the night, and read on the card as their reason.
    $chili = aMeal('Chili', 'Ground beef');
    $plan = aPlannedWindowOf($chili);
    $monday = theNight($plan, 0);

    Livewire::test(Plan::class)
        ->call('change', $monday->id)
        ->call('nightOff', $monday->id)
        ->assertSee('Mon 12 Jan is a night off')
        ->assertSee('Nobody cooking')
        ->assertDontSee('Leftovers or eating out');

    expect(theNight($plan, 0)->selection)->toBe(NightSelection::NightOff)
        ->and(theNight($plan, 0)->override_note)->toBeNull();
});

it('clears a one-off reason when the household empties the box', function () {
    // Deleting "At her parents" and pressing the button stored it again, while
    // the banner said the date had been changed. A reason you cannot take back is
    // a reason that outlives the week it was about.
    $chili = aMeal('Chili', 'Ground beef');
    $plan = aPlannedWindowOf($chili);
    $monday = theNight($plan, 0);

    $page = Livewire::test(Plan::class)
        ->call('change', $monday->id)
        ->set('note', 'At her parents')
        ->call('overrideNight', $monday->id);

    expect(theNight($plan, 0)->override_note)->toBe('At her parents');

    $page->call('change', $monday->id)
        // The box opens on what is stored, so clearing it is a deliberate act.
        ->assertSet('note', 'At her parents')
        ->set('note', '')
        ->call('overrideNight', $monday->id)
        ->assertSee('Mon 12 Jan is just for this date now');

    expect(theNight($plan, 0)->override_note)->toBeNull()
        ->and(theNight($plan, 0)->overrides_schedule)->toBeTrue();
});

it('puts a night back on the normal week', function () {
    $chili = aMeal('Chili', 'Ground beef');
    $pasta = aMeal('Quick Pasta', 'Pasta');
    $plan = aPlannedWindowOf($chili, $pasta);

    // Away on the Monday, so nothing is bought for it.
    (new MealPlanner)->setOverride(theNight($plan, 0), cook: CookAssignment::Nobody, note: 'Away');

    expect(theGroceryLine('Ground beef'))->toBeNull();

    Livewire::test(Plan::class)
        ->call('change', theNight($plan, 0)->id)
        ->call('backToTheWeek', theNight($plan, 0)->id)
        ->assertSee('Mon 12 Jan is back on the normal week: Together, 30-min workhorse.');

    $monday = theNight($plan, 0);

    expect($monday->overrides_schedule)->toBeFalse()
        ->and($monday->override_note)->toBeNull()
        ->and($monday->cook)->toBe(CookAssignment::Together)
        // Somebody is cooking again, so the night gets a dinner and the window
        // buys for it. The pasta is on Tuesday and no meal comes up twice in one
        // window, so the chili is the only thing left to land on.
        ->and($monday->recipe_id)->toBe($chili->id)
        ->and(theGroceryLine('Ground beef')->quantity)->toBe(1.0);
});

it('gives a locked night a dinner again when it comes back to the week', function () {
    // Lock a night, take it off, put it back on the week. The lock was keeping a
    // dinner the night off had already taken away, so there was nothing left for
    // it to keep — and the night came back with somebody cooking, no dinner and
    // nothing bought for it, behind a banner that said all was well.
    $chili = aMeal('Chili', 'Ground beef');
    $pasta = aMeal('Quick Pasta', 'Pasta');
    $plan = aPlannedWindowOf($chili, $pasta);

    $monday = theNight($plan, 0);

    Livewire::test(Plan::class)
        ->call('lock', $monday->id)
        ->call('change', $monday->id)
        ->call('nightOff', $monday->id)
        ->call('backToTheWeek', $monday->id)
        ->assertSee('Mon 12 Jan is back on the normal week: Together, 30-min workhorse.')
        // The pasta is on Tuesday and no meal comes up twice in one window, so
        // the chili is the only thing left to land on.
        ->assertSee('The dinner is now Chili.');

    $after = theNight($plan, 0);

    expect($after->selection)->toBe(NightSelection::Recipe)
        ->and($after->recipe_id)->toBe($chili->id)
        // The lock stands: the household settled this date, and now it has a
        // dinner to settle.
        ->and($after->is_locked)->toBeTrue()
        ->and(theGroceryLine('Ground beef'))->not->toBeNull();
});

it('says so when a night comes back to the week with nothing that fits', function () {
    // The one recipe there is sits on another night of the same window, so the
    // re-pick has nothing to land on. That has to read as what it is rather than
    // as a success.
    $chili = aMeal('Chili', 'Ground beef');
    $plan = aPlannedWindowOf($chili, $chili);

    $monday = theNight($plan, 0);

    Livewire::test(Plan::class)
        ->call('lock', $monday->id)
        ->call('change', $monday->id)
        ->call('nightOff', $monday->id)
        ->call('backToTheWeek', $monday->id)
        ->assertSee('Nothing fits it now')
        ->assertSee('put a dinner on by hand');

    expect(theNight($plan, 0)->hasMeal())->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| A night that has gone by
|--------------------------------------------------------------------------
*/

it('refuses every change to a night that has gone by', function (string $action) {
    $chili = aMeal('Chili', 'Ground beef');
    aMeal('Quick Pasta', 'Pasta');
    $plan = aWindowCookedHalfway($chili, $chili, $chili, $chili);

    $thursday = theNight($plan, 0);
    $dinner = $thursday->recipe_id;
    $stamped = $plan->grocery_list_changed_at;

    Livewire::test(Plan::class)
        ->set('meal', 'recipe:'.$chili->id)
        ->set('cook', CookAssignment::Nobody->value)
        ->call($action, $thursday->id)
        ->assertOk()
        ->assertSee('Thu 8 Jan has already gone by')
        ->assertSee('what was on it is what was cooked');

    // Nothing moved: not the night, not its lock, and not the stored list.
    $after = theNight($plan, 0);

    expect($after->recipe_id)->toBe($dinner)
        ->and($after->is_locked)->toBeFalse()
        ->and($after->selection)->toBe(NightSelection::Recipe)
        ->and($after->cook)->toBe(CookAssignment::Together)
        ->and($plan->refresh()->grocery_list_changed_at->eq($stamped))->toBeTrue();
})->with([
    're-rolling it' => ['reroll'],
    'locking it' => ['lock'],
    'unlocking it' => ['unlock'],
    'choosing its dinner' => ['choose'],
    'changing who cooks' => ['overrideNight'],
    'marking it a night off' => ['nightOff'],
    'putting it back on the week' => ['backToTheWeek'],
    'opening its controls at all' => ['change'],
]);

it('still offers every change on a night of the same window that has not', function () {
    $chili = aMeal('Chili', 'Ground beef');
    aMeal('Quick Pasta', 'Pasta');
    $plan = aWindowCookedHalfway($chili, $chili, $chili, $chili);

    $sunday = theNight($plan, 3);

    Livewire::test(Plan::class)
        ->call('reroll', $sunday->id)
        ->assertSee('Sun 11 Jan is now')
        ->assertDontSee('has already gone by');
});

/*
|--------------------------------------------------------------------------
| The controls themselves
|--------------------------------------------------------------------------
*/

it('opens one night at a time', function () {
    // Six nights' worth of selects at once is a page nobody can read on a phone.
    $chili = aMeal('Chili', 'Ground beef');
    $plan = aPlannedWindowOf($chili, $chili, $chili);

    Livewire::test(Plan::class)
        ->call('change', theNight($plan, 0)->id)
        ->assertSet('changing', theNight($plan, 0)->id)
        ->call('change', theNight($plan, 1)->id)
        ->assertSet('changing', theNight($plan, 1)->id)
        ->call('closeChanges')
        ->assertSet('changing', null);
});

it('opens a night with the cook and the time it already has', function () {
    $chili = aMeal('Chili', 'Ground beef');
    theWeekIs(cook: CookAssignment::Me, timeBudget: EffortTier::Project60);
    $plan = aPlannedWindowOf($chili);

    Livewire::test(Plan::class)
        ->call('change', theNight($plan, 0)->id)
        ->assertSet('cook', CookAssignment::Me->value)
        ->assertSet('timeAvailable', EffortTier::Project60->value);
});

it('refuses a night that belongs to the other window', function () {
    // The page shows one window at a time, and a night it is handed has to
    // belong to it. A real night of the window being cooked out of is the case
    // that matters: it exists, it has not gone by, and the planner would happily
    // re-roll it — but not from a page that is showing the next shop.
    $chili = aMeal('Chili', 'Ground beef');
    aPlannedWindowOf($chili);

    $planner = new MealPlanner;
    $cookingNow = $planner->planWindow($planner->currentWindow());
    $tonight = $cookingNow->nights->last();
    $dinner = $tonight->recipe_id;

    expect($tonight->date->toDateString())->toBe('2026-01-11')
        ->and($tonight->hasPassed())->toBeFalse();

    Livewire::test(Plan::class)
        ->call('reroll', $tonight->id)
        ->assertSee('not part of the window on screen');

    expect($tonight->refresh()->recipe_id)->toBe($dinner);
});

it('reads the window once for the list after a change, not once per sentence it says', function () {
    // MM-27, from the MM-11 review: pickFor() reads a night's whole window for the
    // raw-split note, and the sentences after an override, a return to the week and a
    // re-roll asked it two or three times a click for words that never print the note.
    $plan = aPlannedWindowOf(aMeal('Chili', 'Ground beef'), aMeal('Tacos', 'Tortillas'));
    aMeal('Lentil soup', 'Lentils');
    $monday = theNight($plan, 0);
    $page = Livewire::test(Plan::class)->call('change', $monday->id);

    $packReads = function (string $action) use ($page, $monday): int {
        $reads = 0;
        DB::listen(function ($query) use (&$reads) {
            $reads += str_contains($query->sql, 'bulk_ingredients') ? 1 : 0;
        });
        $page->call($action, $monday->id);
        app('events')->forget(QueryExecuted::class);

        return $reads;
    };

    // A lock changes nothing on the list: what the page itself reads to draw.
    $drawing = $packReads('lock');
    $packReads('unlock');

    // An override or a return to the week adds the list's own rebuild, and nothing more.
    expect($packReads('overrideNight'))->toBe($drawing + 1)
        ->and($packReads('backToTheWeek'))->toBe($drawing + 1);
});

it('marks a recipe a file left to check in the hand-pick list, and still offers it', function () {
    // MM-29 review: the picker leaves an unchecked recipe out, but a hand-pick is the
    // household's own choice (MM-19), so it is offered, saying what is still open.
    $chili = aMeal('Chili', 'Ground beef');
    $plan = aPlannedWindowOf($chili);
    Recipe::factory()->toCheck(['cookable_by', 'amounts'])->create(['name' => 'Smash Burgers', 'effort_tier' => EffortTier::Chaos15]);

    Livewire::test(Plan::class)
        ->call('change', theNight($plan, 0)->id)
        ->assertSee('Smash Burgers — 15-min chaos (still to check: who can cook it and the guessed amounts)');
});
