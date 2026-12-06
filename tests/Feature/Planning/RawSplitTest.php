<?php

use App\Enums\CookableBy;
use App\Enums\CookAssignment;
use App\Enums\EffortTier;
use App\Enums\NightSelection;
use App\Grocery\GroceryListBuilder;
use App\Livewire\KitchenDashboard;
use App\Livewire\Plan as PlanPage;
use App\Models\BulkIngredient;
use App\Models\Plan;
use App\Models\PlanGroceryItem;
use App\Models\Recipe;
use App\Planning\MealPlanner;
use App\Planning\Pick;
use App\Planning\RawSplit;
use App\Settings\HouseholdSettings;
use App\Vault\Retirement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

/*
 * Bulk-buy pairing, the raw split (MM-11), against the real database: the picker
 * pairs two dinners that share a bulk pack inside its fridge life, the first one
 * says to use half and put the rest back raw, a hand-pick past the fridge life is
 * kept and says to freeze the second half, and the grocery list names each half
 * with its night.
 *
 * Time is frozen at Sunday 11 January 2026, 8:00 am in Toronto, a shopping day:
 * the window is Mon 12 to Wed 14, and ground beef keeps two days from the shop, so
 * Tuesday is the last night its raw half is good. Every night is Together on 30
 * minutes, so every recipe here fits every night.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-01-11 08:00:00', 'America/Toronto'));
    theWeekIs();
});

afterEach(fn () => Carbon::setTestNow());

function groundBeef(?int $fridgeLifeDays = 2): BulkIngredient
{
    return BulkIngredient::query()->firstOrCreate(['name' => 'Ground beef'], ['fridge_life_days' => $fridgeLifeDays]);
}

/**
 * A 30-minute dinner, with a pound of ground beef on it and the pack tagged when
 * $beef is true, and one ingredient of its own.
 */
function aSplitDinner(string $name, bool $beef = true, ?BulkIngredient $pack = null): Recipe
{
    $recipe = Recipe::factory()->create([
        'name' => $name,
        'cookable_by' => CookableBy::Both,
        'effort_tier' => EffortTier::Workhorse30,
    ]);

    if ($beef) {
        $recipe->bulkIngredients()->attach($pack ?? groundBeef());
        $recipe->ingredients()->create(['name' => 'Ground beef', 'quantity' => 1, 'unit' => 'lb', 'store_section' => 'Meat']);
    }

    $recipe->ingredients()->create(['name' => $name.' sauce', 'quantity' => 1, 'unit' => 'jar', 'store_section' => 'Pantry']);

    return $recipe;
}

/**
 * @return array<int, string> the planner's words for each night, as /plan shows them
 */
function theExplanations(Plan $plan): array
{
    return array_map(
        fn (Pick $pick) => (string) $pick->explain(HouseholdSettings::cookLabel(...)),
        (new MealPlanner)->picksFor($plan->refresh()),
    );
}

it('pairs dinners that share a pack and never plans the second past the fridge life', function () {
    aSplitDinner('Beef Bulgogi');
    aSplitDinner('White Boy Tacos');
    aSplitDinner('Sloppy Joes');
    aSplitDinner('Lentil soup', beef: false);
    aSplitDinner('Stir fry', beef: false);
    aSplitDinner('Omelette', beef: false);

    $planner = new MealPlanner;
    $paired = 0;

    for ($seed = 1; $seed <= 40; $seed++) {
        $plan = $planner->planWindow(seed: $seed, replan: true);
        $splits = $planner->splitsFor($plan);

        foreach ($splits as $split) {
            expect($split->keepsRaw)->toBeTrue("Seed {$seed} planned {$split->second->recipe->name} past the fridge life");
        }

        $paired += $splits === [] ? 0 : 1;
    }

    // Two pairs are possible only on Mon and Tue, and a beef Monday is half the
    // draw; the preference then pairs most of those.
    expect($paired)->toBeGreaterThan(10);
});

it('tells the first dinner to use half and put the rest back raw, and the second where its half is', function () {
    $plan = aPlannedWindowOf(aSplitDinner('Beef Bulgogi'), aSplitDinner('White Boy Tacos'));

    expect(theExplanations($plan))->toBe([
        'Ground beef: use half, put the rest back raw for White Boy Tacos on Tue 13 Jan.',
        'Ground beef: the raw half put back from Beef Bulgogi on Mon 12 Jan.',
        '',
    ]);
});

it('keeps a hand-pick past the fridge life, and tells the first dinner to freeze the second half', function () {
    // MM-19: a hand-pick outranks the picking rules. Pairing is one of them, so the
    // tacos go on Wednesday and the plan says what to do about the beef.
    $bulgogi = aSplitDinner('Beef Bulgogi');
    $tacos = aSplitDinner('White Boy Tacos');
    $soup = aSplitDinner('Lentil soup', beef: false);
    $planner = new MealPlanner;
    $plan = aPlannedWindowOf($bulgogi, $soup);

    $planner->setOverride(theNight($plan, 2), cook: CookAssignment::Together);
    $planner->chooseMeal(theNight($plan, 2), $tacos, lock: true);

    expect(theNight($plan, 2)->recipe_id)->toBe($tacos->id)
        ->and(theExplanations($plan)[0])
        ->toBe('Ground beef: use half, then freeze the second half for White Boy Tacos on Wed 14 Jan. Raw, it only keeps until Tue 13 Jan.')
        ->and(theExplanations($plan)[2])
        ->toBe('Ground beef: the half frozen from Beef Bulgogi on Mon 12 Jan. Thaw it the night before.');
});

it('takes the note away when the other half is re-rolled to something else', function () {
    $plan = aPlannedWindowOf(aSplitDinner('Beef Bulgogi'), aSplitDinner('White Boy Tacos'));
    aSplitDinner('Lentil soup', beef: false);

    (new MealPlanner)->rerollNight(theNight($plan, 1));

    expect(theNight($plan, 1)->recipe->name)->toBe('Lentil soup')
        ->and(theExplanations($plan))->toBe(['', '', '']);
});

it('reads the pack’s own fridge life, and the Settings default when it has none', function () {
    $beef = groundBeef(fridgeLifeDays: 3);
    $plan = aPlannedWindowOf(aSplitDinner('Beef Bulgogi'), aSplitDinner('Lentil soup', beef: false), aSplitDinner('Chili'));

    expect((new MealPlanner)->splitsFor($plan)[0]->keepsRaw)->toBeTrue();

    $beef->update(['fridge_life_days' => null]);
    HouseholdSettings::set(HouseholdSettings::KEY_RAW_SPLIT_FRIDGE_LIFE_DAYS, 2);

    expect((new MealPlanner)->splitsFor($plan)[0]->keepsRaw)->toBeFalse();

    HouseholdSettings::set(HouseholdSettings::KEY_RAW_SPLIT_FRIDGE_LIFE_DAYS, 4);

    expect((new MealPlanner)->splitsFor($plan)[0]->keepsRaw)->toBeTrue();
});

it('prefers the partner when one night of a pair is re-rolled', function () {
    aSplitDinner('Beef Bulgogi');
    $tacos = aSplitDinner('White Boy Tacos');
    aSplitDinner('Lentil soup', beef: false);
    aSplitDinner('Stir fry', beef: false);
    aSplitDinner('Omelette', beef: false);
    $planner = new MealPlanner;

    $tacosOnTuesday = 0;

    for ($seed = 1; $seed <= 30; $seed++) {
        $plan = aPlannedWindowOf(Recipe::query()->firstWhere('name', 'Beef Bulgogi'), Recipe::query()->firstWhere('name', 'Lentil soup'));
        $planner->rerollNight(theNight($plan, 1), seed: $seed);
        $tacosOnTuesday += theNight($plan, 1)->recipe_id === $tacos->id ? 1 : 0;
        $plan->delete();
    }

    // Ten tickets against one each for stir fry and omelette: about 83%. On its own
    // it would be a third.
    expect($tacosOnTuesday)->toBeGreaterThan(19);
});

it('shows the combined amount with the split note on the grocery list', function () {
    $plan = aPlannedWindowOf(aSplitDinner('Beef Bulgogi'), aSplitDinner('White Boy Tacos'));

    $line = PlanGroceryItem::query()->where('plan_id', $plan->id)->where('name', 'Ground beef')->sole();

    expect((float) $line->quantity)->toBe(2.0)
        ->and($line->meals)->toBe(['Beef Bulgogi Mon', 'White Boy Tacos Tue'])
        ->and((new GroceryListBuilder)->textFor($plan))->toContain('[ ] Ground beef — 2 lb (Beef Bulgogi Mon, White Boy Tacos Tue)');
});

it('marks the frozen half on the list when a hand-pick breaks the fridge life', function () {
    $plan = aPlannedWindowOf(aSplitDinner('Beef Bulgogi'), aSplitDinner('Lentil soup', beef: false), aSplitDinner('White Boy Tacos'));

    expect((new GroceryListBuilder)->textFor($plan))
        ->toContain('[ ] Ground beef — 2 lb (Beef Bulgogi Mon, White Boy Tacos Wed from frozen)');
});

it('brings the list back in step when a pack is tagged on a recipe after the plan was made', function () {
    // Editing a recipe's packs touches no plan (MM-15), so the list notices on its
    // next read, as it does for any recipe edit (MM-7's currentFor()).
    $bulgogi = aSplitDinner('Beef Bulgogi');
    $tacos = aSplitDinner('White Boy Tacos');
    $tacos->bulkIngredients()->detach();
    $plan = aPlannedWindowOf($bulgogi, $tacos);

    expect(PlanGroceryItem::query()->where('plan_id', $plan->id)->where('name', 'Ground beef')->sole()->meals)
        ->toBe(['Beef Bulgogi', 'White Boy Tacos']);

    $tacos->bulkIngredients()->attach(groundBeef());
    $list = (new GroceryListBuilder)->currentFor($plan->refresh());

    expect($list->lineFor('Ground beef', 'lb')->meals)->toBe(['Beef Bulgogi Mon', 'White Boy Tacos Tue']);
});

it('keeps the tick on a split line when the pair forms around it', function () {
    // The label moving is not a bigger shop: "we have 2 lb of beef" is still true.
    $bulgogi = aSplitDinner('Beef Bulgogi');
    $tacos = aSplitDinner('White Boy Tacos');
    $tacos->bulkIngredients()->detach();
    $plan = aPlannedWindowOf($bulgogi, $tacos);
    PlanGroceryItem::query()->where('plan_id', $plan->id)->where('name', 'Ground beef')->update(['checked' => true]);

    $tacos->bulkIngredients()->attach(groundBeef());
    $line = (new GroceryListBuilder)->currentFor($plan->refresh())->lineFor('Ground beef', 'lb');

    expect($line->checked)->toBeTrue()
        ->and($line->meals)->toBe(['Beef Bulgogi Mon', 'White Boy Tacos Tue']);
});

it('shows the first dinner’s note on /plan', function () {
    aPlannedWindowOf(aSplitDinner('Beef Bulgogi'), aSplitDinner('White Boy Tacos'));

    Livewire::test(PlanPage::class)
        ->assertSeeInOrder([
            'Beef Bulgogi',
            'Ground beef: use half, put the rest back raw for White Boy Tacos on Tue 13 Jan.',
            'White Boy Tacos',
            'Ground beef: the raw half put back from Beef Bulgogi on Mon 12 Jan.',
        ])
        ->assertSee('Beef Bulgogi Mon, White Boy Tacos Tue');
});

it('shows the same note on the kitchen dashboard', function () {
    theKitchenClockSays('2026-01-12 09:00');
    $planner = new MealPlanner;
    $plan = $planner->planWindow($planner->currentWindow());
    $planner->chooseMeal(theNight($plan, 0), aSplitDinner('Beef Bulgogi'));
    $planner->chooseMeal(theNight($plan, 1), aSplitDinner('White Boy Tacos'));

    // The board says the planner's words for tonight only (MM-14).
    Livewire::test(KitchenDashboard::class)
        ->assertSee('Ground beef: use half, put the rest back raw for White Boy Tacos on Tue 13 Jan.');

    // Tomorrow the first half is yesterday's dinner, and the board still finds it.
    theKitchenClockSays('2026-01-13 09:00');

    Livewire::test(KitchenDashboard::class)
        ->assertSee('Ground beef: the raw half put back from Beef Bulgogi on Mon 12 Jan.');
});

it('posts the same note to Slack', function () {
    slackIsSetUp();
    postPlanSlackAnswers(['ok' => true, 'ts' => '1768147200.000100']);
    aPlannedWindowOf(aSplitDinner('Beef Bulgogi'), aSplitDinner('White Boy Tacos'));

    [$status] = postPlanRun('--now');
    $text = postPlanLastText();

    expect($status)->toBe(0)
        ->and($text)->toContain('    Ground beef: use half, put the rest back raw for White Boy Tacos on Tue 13 Jan.')
        ->and($text)->toContain('    Ground beef: the raw half put back from Beef Bulgogi on Mon 12 Jan.')
        ->and($text)->toContain('Ground beef — 2 lb (Beef Bulgogi Mon, White Boy Tacos Tue)');

    Http::assertSentCount(1);
});

it('prints the split in milly:plan and milly:groceries', function () {
    aPlannedWindowOf(aSplitDinner('Beef Bulgogi'), aSplitDinner('White Boy Tacos'));

    Artisan::call('milly:plan');
    $plan = Artisan::output();
    Artisan::call('milly:groceries');
    $groceries = Artisan::output();

    expect($plan)->toContain('use half, put the rest back raw')
        ->and($groceries)->toContain('Beef Bulgogi Mon, White Boy Tacos Tue');
});

it('never refuses a hand-pick on account of a pack', function () {
    $bulgogi = aSplitDinner('Beef Bulgogi');
    $chili = aSplitDinner('Chili');
    $plan = aPlannedWindowOf($bulgogi);

    foreach ((new MealPlanner)->handPickChoicesFor(theNight($plan, 2)) as $choice) {
        expect($choice->refusal)->toBeNull();
    }

    (new MealPlanner)->setOverride(theNight($plan, 2), cook: CookAssignment::Together);
    (new MealPlanner)->chooseMeal(theNight($plan, 2), $chili);

    expect(theNight($plan, 2)->selection)->toBe(NightSelection::Recipe)
        ->and(collect((new MealPlanner)->splitsFor($plan))->map(fn (RawSplit $split) => $split->keepsRaw)->all())->toBe([false]);
});

it('costs the dashboard a fixed number of questions for the split notes, however many packs and plans', function () {
    theKitchenClockSays('2026-01-12 09:00');
    $planner = new MealPlanner;
    $plan = $planner->planWindow($planner->currentWindow());
    $planner->chooseMeal(theNight($plan, 0), aSplitDinner('Beef Bulgogi'));
    $planner->chooseMeal(theNight($plan, 1), aSplitDinner('White Boy Tacos'));
    // The next shop planned too, so the board's own reads are the same both times.
    $next = $planner->planWindow($planner->windowFor(aDate('2026-01-14')));

    $count = function (): int {
        $page = Livewire::test(KitchenDashboard::class);
        $statements = [];
        DB::listen(function ($q) use (&$statements) {
            $statements[] = $q->sql;
        });
        $page->call('$refresh');

        return count($statements);
    };

    $one = $count();

    // Twenty more beef dinners, the next window planned and paired too.
    foreach (range(1, 20) as $i) {
        aSplitDinner("Beef dinner {$i}");
    }

    $planner->chooseMeal(theNight($next, 0), Recipe::query()->firstWhere('name', 'Beef dinner 1'));
    $planner->chooseMeal(theNight($next, 1), Recipe::query()->firstWhere('name', 'Beef dinner 2'));

    expect($count())->toBe($one);
});

it('shows on the tablet the evening before that the frozen half comes out of the freezer', function () {
    // MM-27, from MM-13's "Known and accepted": the note said "Thaw it the night
    // before", but only on Wednesday itself. Now Tuesday's "Prep today" says it.
    aPlannedWindowOf(aSplitDinner('Beef Bulgogi'), aSplitDinner('Lentil soup', beef: false), aSplitDinner('White Boy Tacos'));

    theKitchenClockSays('2026-01-12 09:00');

    Livewire::test(KitchenDashboard::class)
        ->assertSeeInOrder([
            'Nothing to prep or thaw today.',
            'Prep tomorrow',
            'Ground beef: move the frozen half from the freezer to the fridge',
            'Start by 6:00 pm · for White Boy Tacos on Wed 14 Jan',
        ]);

    theKitchenClockSays('2026-01-13 09:00');

    Livewire::test(KitchenDashboard::class)
        ->assertSeeInOrder([
            'Prep today',
            'Ground beef: move the frozen half from the freezer to the fridge',
            'Start by 6:00 pm · for White Boy Tacos tomorrow',
            'Prep tomorrow',
        ]);
});

/*
 * MM-27, from the MM-11 review.
 */

/**
 * Beef Bulgogi locked on Monday and then retired: still Monday's dinner, still on
 * the list, but no longer in the vault the picker draws from.
 */
function aRetiredBulgogiLockedOnMonday(): Plan
{
    $bulgogi = aSplitDinner('Beef Bulgogi');
    aSplitDinner('White Boy Tacos');
    aSplitDinner('Lentil soup', beef: false);
    aSplitDinner('Stir fry', beef: false);
    aSplitDinner('Omelette', beef: false);

    $planner = new MealPlanner;
    $plan = $planner->planWindow(seed: 1);
    $planner->chooseMeal(theNight($plan, 0), $bulgogi, lock: true);
    $bulgogi->retire();

    return $plan->refresh();
}

it('pairs against a locked night holding a retired recipe when the window is re-planned', function () {
    $plan = aRetiredBulgogiLockedOnMonday();
    $planner = new MealPlanner;
    $tacosOnTuesday = 0;

    for ($seed = 1; $seed <= 30; $seed++) {
        $planner->planWindow(seed: $seed, replan: true);

        foreach ($planner->splitsFor($plan->refresh()) as $split) {
            expect($split->keepsRaw)->toBeTrue("Seed {$seed} put {$split->second->recipe->name} past the fridge life");
        }

        $tacosOnTuesday += theNight($plan, 1)->recipe?->name === 'White Boy Tacos' ? 1 : 0;
    }

    // Ten tickets against one each for the other three: about 77%. Unseen, a quarter.
    expect(theNight($plan, 0)->recipe->name)->toBe('Beef Bulgogi')
        ->and($tacosOnTuesday)->toBeGreaterThan(15);
});

it('pairs against a locked night holding a retired recipe when one night is re-rolled', function () {
    $plan = aRetiredBulgogiLockedOnMonday();
    $planner = new MealPlanner;
    $planner->chooseMeal(theNight($plan, 1), Recipe::query()->firstWhere('name', 'Lentil soup'));

    for ($seed = 1; $seed <= 30; $seed++) {
        $planner->rerollNight(theNight($plan, 2), seed: $seed);

        expect(theNight($plan, 2)->recipe?->name)->not->toBe('White Boy Tacos', "Seed {$seed} put the tacos past the fridge life");
    }
});

it('takes the split away when the other half becomes a night off', function () {
    $plan = aPlannedWindowOf(aSplitDinner('Beef Bulgogi'), aSplitDinner('White Boy Tacos'));

    (new MealPlanner)->setOverride(theNight($plan, 1), cook: CookAssignment::Nobody, note: 'Out for dinner');

    expect(theExplanations($plan))->toBe(['', '', ''])
        ->and(PlanGroceryItem::query()->where('plan_id', $plan->id)->where('name', 'Ground beef')->sole()->meals)
        ->toBe(['Beef Bulgogi']);
});

it('re-pairs inside the fridge life when a night locked past it is unlocked and the window re-planned', function () {
    $bulgogi = aSplitDinner('Beef Bulgogi');
    $tacos = aSplitDinner('White Boy Tacos');
    aSplitDinner('Lentil soup', beef: false);
    aSplitDinner('Stir fry', beef: false);
    $planner = new MealPlanner;
    $plan = aPlannedWindowOf($bulgogi, Recipe::query()->firstWhere('name', 'Lentil soup'));
    $planner->setOverride(theNight($plan, 2), cook: CookAssignment::Together);
    $planner->chooseMeal(theNight($plan, 2), $tacos, lock: true);
    $planner->lockNight(theNight($plan, 0));

    // Locked, the re-plan keeps the tacos on Wednesday and says to freeze the half.
    $planner->planWindow(seed: 3, replan: true);

    expect(theNight($plan, 2)->recipe_id)->toBe($tacos->id)
        ->and($planner->splitsFor($plan->refresh())[0]->keepsRaw)->toBeFalse();

    $planner->unlockNight(theNight($plan, 2));

    for ($seed = 1; $seed <= 20; $seed++) {
        $planner->planWindow(seed: $seed, replan: true);

        foreach ($planner->splitsFor($plan->refresh()) as $split) {
            expect($split->keepsRaw)->toBeTrue("Seed {$seed} left {$split->second->recipe->name} past the fridge life");
        }
    }
});

it('takes the note away when one half of a pair is retired, and keeps it when that night is locked', function () {
    $bulgogi = aSplitDinner('Beef Bulgogi');
    $tacos = aSplitDinner('White Boy Tacos');
    aSplitDinner('Lentil soup', beef: false);
    $plan = aPlannedWindowOf($bulgogi, $tacos);

    (new Retirement)->retire($tacos);

    expect(theNight($plan, 1)->recipe->name)->toBe('Lentil soup')
        ->and(theExplanations($plan)[0])->toBe('');

    // Locked, a retired dinner stays on the night (MM-15), and so does its half.
    (new Retirement)->bringBack($tacos);
    (new MealPlanner)->chooseMeal(theNight($plan, 1), $tacos->refresh(), lock: true);
    (new Retirement)->retire($tacos->refresh());

    expect(theNight($plan, 1)->recipe->name)->toBe('White Boy Tacos')
        ->and(theExplanations($plan)[0])->toBe('Ground beef: use half, put the rest back raw for White Boy Tacos on Tue 13 Jan.');
});

it('reads the strength of the preference from Settings', function () {
    // MM-27: MM-11's ten times is the household's dial now. At 1 the partner is
    // drawn like any other dinner: about a third here, against 83% at ten.
    HouseholdSettings::set(HouseholdSettings::KEY_RAW_SPLIT_PREFERENCE, 1);
    aSplitDinner('Beef Bulgogi');
    $tacos = aSplitDinner('White Boy Tacos');
    aSplitDinner('Lentil soup', beef: false);
    aSplitDinner('Stir fry', beef: false);
    aSplitDinner('Omelette', beef: false);
    $planner = new MealPlanner;

    $tacosOnTuesday = 0;

    for ($seed = 1; $seed <= 30; $seed++) {
        $plan = aPlannedWindowOf(Recipe::query()->firstWhere('name', 'Beef Bulgogi'), Recipe::query()->firstWhere('name', 'Lentil soup'));
        $planner->rerollNight(theNight($plan, 1), seed: $seed);
        $tacosOnTuesday += theNight($plan, 1)->recipe_id === $tacos->id ? 1 : 0;
        $plan->delete();
    }

    expect($tacosOnTuesday)->toBeLessThan(17);
});

it('freezes the half at the shop when the tacos are the night after the last raw day, and thaws it then', function () {
    // MM-27 review, B1, as the reviewer found it: soup Monday, bulgogi Tuesday (the
    // two-day pack's last raw day), tacos Wednesday by hand. The note, the list and
    // the tablet agree: frozen on Sunday, out of the freezer by Tuesday's dinner.
    aPlannedWindowOf(aSplitDinner('Lentil soup', beef: false), aSplitDinner('Beef Bulgogi'), aSplitDinner('White Boy Tacos'));
    $plan = Plan::query()->sole();

    expect(theExplanations($plan))->toBe([
        '',
        'Ground beef: freeze half on the shopping day, Sun 11 Jan, for White Boy Tacos on Wed 14 Jan, and use the rest. Raw, it only keeps until Tue 13 Jan.',
        'Ground beef: half of the pack frozen on the shopping day, Sun 11 Jan (the other half is for Beef Bulgogi on Tue 13 Jan). Thaw it the night before.',
    ])
        ->and((new GroceryListBuilder)->textFor($plan))
        ->toContain('[ ] Ground beef — 2 lb (Beef Bulgogi Tue, White Boy Tacos Wed from frozen)');

    theKitchenClockSays('2026-01-13 09:00');

    Livewire::test(KitchenDashboard::class)
        ->assertSeeInOrder([
            'Prep today',
            'Ground beef: move the frozen half from the freezer to the fridge',
            'Start by 6:00 pm · for White Boy Tacos tomorrow',
        ]);
});

it('says the same about a split whatever day it is read', function () {
    // MM-27 re-review, B2: the note named "today" from the day it was read, so a split
    // planned before the shop told the household on Monday and Tuesday to "freeze half
    // today", beside the tablet's "take it out at 6:00 pm".
    $plan = aPlannedWindowOf(aSplitDinner('Lentil soup', beef: false), aSplitDinner('Beef Bulgogi'), aSplitDinner('White Boy Tacos'));
    $sunday = theExplanations($plan);

    foreach (['2026-01-12 09:00', '2026-01-13 09:00', '2026-01-13 19:00', '2026-01-14 09:00'] as $moment) {
        theKitchenClockSays($moment);

        expect(theExplanations($plan))->toBe($sunday, "Read at {$moment}");
    }

    theKitchenClockSays('2026-01-13 09:00');

    Livewire::test(KitchenDashboard::class)
        ->assertSee('Ground beef: freeze half on the shopping day, Sun 11 Jan, for White Boy Tacos on Wed 14 Jan, and use the rest.')
        ->assertSee('Ground beef: move the frozen half from the freezer to the fridge')
        ->assertDontSee('today, for White Boy Tacos');
});

it('warns, and gives no thaw, when the next night is hand-picked after the shop it had to be frozen at', function () {
    $plan = aPlannedWindowOf(aSplitDinner('Lentil soup', beef: false), aSplitDinner('Beef Bulgogi'), aSplitDinner('Stir fry', beef: false));

    theKitchenClockSays('2026-01-12 09:00');
    (new MealPlanner)->chooseMeal(theNight($plan, 2), aSplitDinner('White Boy Tacos'));

    $notes = theExplanations($plan);

    expect($notes[1])->toBe(
        'Ground beef: use half. The other half will not have kept for White Boy Tacos on Wed 14 Jan: raw, it only keeps until Tue 13 Jan, and the pair was planned after the shopping day, Sun 11 Jan, when it had to be frozen.'
    )
        ->and($notes[2])->toContain('will not have kept raw')
        ->and((new GroceryListBuilder)->textFor($plan->refresh()))->toContain('Ground beef — 2 lb (Beef Bulgogi Tue, White Boy Tacos Wed)');

    // Read a day later, it says the same, and the tablet has nothing to thaw.
    theKitchenClockSays('2026-01-13 09:00');

    expect(theExplanations($plan))->toBe($notes);

    Livewire::test(KitchenDashboard::class)
        ->assertDontSee('move the frozen half')
        ->assertSee('The other half will not have kept for White Boy Tacos on Wed 14 Jan');
});
