<?php

use App\Enums\CookableBy;
use App\Enums\CookAssignment;
use App\Enums\EffortTier;
use App\Enums\NightSelection;
use App\Models\FreezerItem;
use App\Models\Recipe;
use App\Planning\Exceptions\PlanningException;
use App\Planning\MealPlanner;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/*
 * What a hand-pick may override, against the real database (MM-19, docs/decisions.md
 * "What MM-19 added").
 *
 * A hand-pick outranks the picking rules: it may repeat a meal already on the window,
 * put a freezer meal on a shared night, and ignore the cook and the time. It may not
 * spend a freezer portion that is not in the box, or put on a meal the household has
 * taken out. Each refusal is a sentence that names the meal and the night, and the
 * planner says it before anything is written.
 *
 * Time is frozen at Sunday 11 January 2026, so the next window is Mon 12 to Wed 14.
 * The week is the defaults: every night is Together on a 30-minute budget, which is
 * a night the picker never gives a freezer meal to, so a freezer meal on it is the
 * household's own choice.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-01-11 08:00:00', 'America/Toronto'));
    theWeekIs();
});

afterEach(fn () => Carbon::setTestNow());

/**
 * A meal anybody can cook in the default 30-minute night, so the picker has
 * something to fill the rest of the window with.
 */
function aWorkhorse(?string $name = null): Recipe
{
    // Names are unique in the vault, so an unnamed one gets the factory's own.
    return Recipe::factory()->create([
        ...($name === null ? [] : ['name' => $name]),
        'cookable_by' => CookableBy::Both,
        'effort_tier' => EffortTier::Workhorse30,
    ]);
}

it('puts the same recipe on two nights of one window when the household asks', function () {
    $chili = aWorkhorse('Chili');
    aWorkhorse();
    aWorkhorse();
    $planner = new MealPlanner;
    $plan = $planner->planWindow();

    $planner->chooseMeal(theNight($plan, 0), $chili);
    $planner->chooseMeal(theNight($plan, 1), $chili);

    expect(theNight($plan, 0)->recipe_id)->toBe($chili->id)
        ->and(theNight($plan, 1)->recipe_id)->toBe($chili->id);
});

it('still keeps the picker from repeating a meal on its own', function () {
    // The no-repeat rule is the picker's. A hand-pick does not loosen it for the
    // nights the household did not choose: a re-roll of the third night avoids the
    // chili that two nights already hold.
    $chili = aWorkhorse('Chili');
    $other = aWorkhorse('Lentil soup');
    $planner = new MealPlanner;
    $plan = $planner->planWindow();

    $planner->chooseMeal(theNight($plan, 0), $chili);
    $planner->chooseMeal(theNight($plan, 1), $chili);
    $planner->rerollNight(theNight($plan, 2));

    expect(theNight($plan, 2)->recipe_id)->toBe($other->id);
});

it('puts a freezer meal with two portions on two nights of one window, and spends both', function () {
    $soup = FreezerItem::factory()->portions(2)->create(['name' => 'Frozen minestrone']);
    aWorkhorse();
    aWorkhorse();
    $planner = new MealPlanner;
    $plan = $planner->planWindow();

    $planner->chooseMeal(theNight($plan, 0), $soup);
    $planner->chooseMeal(theNight($plan, 1), $soup);

    expect($soup->refresh()->portions_left)->toBe(0)
        ->and(theNight($plan, 0)->freezer_item_id)->toBe($soup->id)
        ->and(theNight($plan, 1)->freezer_item_id)->toBe($soup->id);
});

it('refuses a freezer hand-pick with no portion left, in words, and changes nothing', function () {
    $soup = FreezerItem::factory()->portions(2)->create(['name' => 'Frozen minestrone']);
    $chili = aWorkhorse('Chili');
    aWorkhorse();
    $planner = new MealPlanner;
    $plan = $planner->planWindow();

    $planner->chooseMeal(theNight($plan, 0), $soup);
    $planner->chooseMeal(theNight($plan, 1), $soup);
    $planner->chooseMeal(theNight($plan, 2), $chili);

    expect(fn () => $planner->chooseMeal(theNight($plan, 2), $soup))
        ->toThrow(PlanningException::class, "There are no portions of Frozen minestrone left in the freezer, so it can't go on Wed 14 Jan.");

    // A rollback: the night keeps the chili it had, and the box is still empty
    // rather than gaining back a portion a release that never stuck would have given.
    expect($soup->refresh()->portions_left)->toBe(0)
        ->and(theNight($plan, 2)->recipe_id)->toBe($chili->id)
        ->and(theNight($plan, 2)->freezer_item_id)->toBeNull();
});

it('keeps the portion a night held when a hand-pick of an empty freezer meal is refused', function () {
    // The night holds a portion of the soup. Putting the empty chili on would
    // hand that portion back first, and the refusal has to undo it.
    $soup = FreezerItem::factory()->portions(1)->create(['name' => 'Frozen minestrone']);
    $empty = FreezerItem::factory()->empty()->create(['name' => 'Frozen chili']);
    aWorkhorse();
    aWorkhorse();
    $planner = new MealPlanner;
    $plan = $planner->planWindow();
    $planner->chooseMeal(theNight($plan, 0), $soup);

    expect(fn () => $planner->chooseMeal(theNight($plan, 0), $empty))
        ->toThrow(PlanningException::class, 'no portions of Frozen chili left');

    expect($soup->refresh()->portions_left)->toBe(0)
        ->and(theNight($plan, 0)->freezer_item_id)->toBe($soup->id)
        ->and(theNight($plan, 0)->holdsFreezerPortion())->toBeTrue();
});

it('lets a night re-choose the last portion it already holds, because that portion is its own', function () {
    // The box is down to one portion and this night is holding it. Choosing the
    // same meal again hands that portion back first, so it is not refused.
    $soup = FreezerItem::factory()->portions(1)->create(['name' => 'Frozen minestrone']);
    aWorkhorse();
    aWorkhorse();
    $planner = new MealPlanner;
    $plan = $planner->planWindow();
    $planner->chooseMeal(theNight($plan, 0), $soup);

    $planner->chooseMeal(theNight($plan, 0), $soup);

    expect($soup->refresh()->portions_left)->toBe(0)
        ->and(theNight($plan, 0)->freezer_item_id)->toBe($soup->id)
        ->and(theNight($plan, 0)->holdsFreezerPortion())->toBeTrue();
});

it('puts a freezer meal on a shared night, which the picker would never give one', function () {
    $soup = FreezerItem::factory()->portions(1)->create(['name' => 'Frozen minestrone']);
    aWorkhorse();
    aWorkhorse();
    $planner = new MealPlanner;
    $plan = $planner->planWindow();

    $planner->chooseMeal(theNight($plan, 0), $soup);

    expect(theNight($plan, 0)->cook)->toBe(CookAssignment::Together)
        ->and(theNight($plan, 0)->selection)->toBe(NightSelection::FreezerItem)
        ->and($soup->refresh()->portions_left)->toBe(0);
});

it('refuses a meal the household has taken out of the vault, by name', function () {
    $pasta = aWorkhorse('Quick Pasta');
    aWorkhorse();
    aWorkhorse();
    $pasta->retire();
    $planner = new MealPlanner;
    $plan = $planner->planWindow();
    $before = theNight($plan, 0)->recipe_id;

    expect(fn () => $planner->chooseMeal(theNight($plan, 0), $pasta))
        ->toThrow(PlanningException::class, "Quick Pasta is out of the vault, so it can't go on Mon 12 Jan.");

    expect(theNight($plan, 0)->recipe_id)->toBe($before);
});

it('lists what can be chosen for a night, marking a meal already on another night of the window', function () {
    // Every night is set by hand, so the picker's own roll cannot change the answer.
    $chili = aWorkhorse('Chili');
    $pasta = aWorkhorse('Quick Pasta');
    $soup = aWorkhorse('Lentil soup');
    $planner = new MealPlanner;
    $plan = $planner->planWindow();
    $planner->chooseMeal(theNight($plan, 0), $chili);
    $planner->chooseMeal(theNight($plan, 1), $pasta);
    $planner->chooseMeal(theNight($plan, 2), $soup);

    $monday = collect($planner->handPickChoicesFor(theNight($plan, 0)))
        ->keyBy(fn ($choice) => $choice->meal->name);
    $tuesday = collect($planner->handPickChoicesFor(theNight($plan, 1)))
        ->keyBy(fn ($choice) => $choice->meal->name);

    expect($tuesday['Chili']->alreadyOn)->toBe('already on Mon 12 Jan')
        ->and($tuesday['Chili']->choosable())->toBeTrue()
        // Its own night is not "already on" the night it is being put on.
        ->and($monday['Chili']->alreadyOn)->toBeNull()
        ->and($monday['Lentil soup']->alreadyOn)->toBe('already on Wed 14 Jan')
        ->and($tuesday['Quick Pasta']->alreadyOn)->toBeNull();
});

it('marks a freezer meal with nothing left as not choosable, and says why', function () {
    FreezerItem::factory()->empty()->create(['name' => 'Frozen minestrone']);
    FreezerItem::factory()->portions(2)->create(['name' => 'Frozen chili']);
    aWorkhorse();
    aWorkhorse();
    $planner = new MealPlanner;
    $night = theNight($planner->planWindow(), 0);

    $choices = collect($planner->handPickChoicesFor($night))->keyBy(fn ($choice) => $choice->meal->name);

    expect($choices['Frozen minestrone']->choosable())->toBeFalse()
        ->and($choices['Frozen minestrone']->refusal)
        ->toBe("There are no portions of Frozen minestrone left in the freezer, so it can't go on Mon 12 Jan.")
        ->and($choices['Frozen chili']->choosable())->toBeTrue();
});

it('marks every meal as not choosable on a night that has gone by, and says why', function () {
    aWorkhorse();
    aWorkhorse();
    $planner = new MealPlanner;
    $plan = $planner->planWindow();

    // Monday has been and gone by the time anybody asks.
    Carbon::setTestNow(Carbon::parse('2026-01-13 08:00:00', 'America/Toronto'));

    $choices = $planner->handPickChoicesFor(theNight($plan, 0));

    expect($choices)->not->toBeEmpty();

    foreach ($choices as $choice) {
        expect($choice->choosable())->toBeFalse()
            ->and($choice->refusal)->toContain('has already gone by');
    }
});

it('lists the last portion a night holds as choosable, and takes it again', function () {
    // B1: the night's own portion is handed back before the choice is checked, so
    // the list must not refuse what chooseMeal() accepts.
    $soup = FreezerItem::factory()->portions(1)->create(['name' => 'Frozen minestrone']);
    aWorkhorse();
    aWorkhorse();
    $planner = new MealPlanner;
    $plan = $planner->planWindow();
    $planner->chooseMeal(theNight($plan, 0), $soup);

    $choices = collect($planner->handPickChoicesFor(theNight($plan, 0)))
        ->keyBy(fn ($choice) => $choice->meal->name);

    expect($choices['Frozen minestrone']->choosable())->toBeTrue()
        ->and($choices['Frozen minestrone']->portionsAvailable)->toBe(1);

    $planner->chooseMeal(theNight($plan, 0), $soup);

    expect($soup->refresh()->portions_left)->toBe(0)
        ->and(theNight($plan, 0)->freezer_item_id)->toBe($soup->id);
});

it('reads the recipe row under a lock, so a retirement on the other phone is seen before the pick', function () {
    // B2: a retirement that commits while this pick is running must make the pick
    // wait and then refuse, so the recipe is locked as the freezer meal is.
    $chili = aWorkhorse('Chili');
    aWorkhorse();
    aWorkhorse();
    $planner = new MealPlanner;
    $plan = $planner->planWindow();

    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements) {
        $statements[] = strtolower($query->sql);
    });

    $planner->chooseMeal(theNight($plan, 2), $chili);

    $recipeReads = array_filter($statements, fn (string $sql) => str_contains($sql, 'from `recipes`'));

    expect($recipeReads)->not->toBeEmpty()
        ->and(array_filter($recipeReads, fn (string $sql) => str_contains($sql, 'for update')))->not->toBeEmpty();
});

it('asks the database the same number of questions however many meals the vault holds', function () {
    // N1: the choice list is read on every poll while a night's controls are open,
    // so its cost must not grow with the vault (the settings read was per meal).
    $planner = new MealPlanner;
    aWorkhorse();
    aWorkhorse();
    $plan = $planner->planWindow();
    $night = theNight($plan, 0);

    $countQuestions = function () use ($planner, $night): int {
        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });

        $planner->handPickChoicesFor($night);

        return $count;
    };

    $few = $countQuestions();

    foreach (range(1, 10) as $i) {
        aWorkhorse();
    }

    // Eight questions for the night, its siblings and the vault, whatever the vault holds.
    expect($few)->toBeLessThanOrEqual(8)
        ->and($countQuestions())->toBe($few);
});

it('keeps a hand-picked freezer meal through a note-only change, even unlocked', function () {
    // N2 (decided in docs/decisions.md, "What MM-19 added"): a note does not change
    // what fits a night, so it does not send the picker back to the night. Only a
    // change to who cooks or how long they have does.
    $soup = FreezerItem::factory()->portions(1)->create(['name' => 'Frozen minestrone']);
    aWorkhorse();
    aWorkhorse();
    $planner = new MealPlanner;
    $plan = $planner->planWindow();
    $planner->chooseMeal(theNight($plan, 0), $soup);

    $planner->setOverride(theNight($plan, 0), note: 'At her parents’');

    expect(theNight($plan, 0)->freezer_item_id)->toBe($soup->id)
        ->and(theNight($plan, 0)->holdsFreezerPortion())->toBeTrue()
        ->and($soup->refresh()->portions_left)->toBe(0);
});
