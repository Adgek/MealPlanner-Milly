<?php

use App\Enums\CookableBy;
use App\Enums\EffortTier;
use App\Enums\Healthiness;
use App\Livewire\RecipeEditor;
use App\Livewire\Recipes;
use App\Models\BulkIngredient;
use App\Models\MealHistoryEntry;
use App\Models\Plan;
use App\Models\PlanNight;
use App\Models\Recipe;
use App\Photos\PhotoImage;
use App\Photos\PhotoStore;
use App\Planning\MealPlanner;
use App\Settings\HouseholdSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The recipe list (MM-15), and the one dangerous thing about a recipe: removing
 * it, which is in the recipe's editor since MM-38 and lands back on the list.
 *
 * The data layer is tested in tests/Feature/Vault/RetirementTest.php. These are
 * about the screen: that the household is told the truth before they press
 * anything, that the button they are offered is the one that cannot destroy what
 * they have cooked, and that the plan is left coherent afterwards.
 */

/**
 * A date relative to today on the kitchen clock, as a plan night uses it.
 */
function aVaultNight(int $daysFromToday): string
{
    return (new MealPlanner)->today()->addDays($daysFromToday)->toDateString();
}

/*
|--------------------------------------------------------------------------
| The list
|--------------------------------------------------------------------------
*/

/**
 * One recipe's row on /recipes, as HTML.
 */
function theVaultRowOf(Recipe $recipe): string
{
    $html = Livewire::test(Recipes::class)->html();
    $start = strpos($html, 'wire:key="'.($recipe->isRetired() ? 'retired' : 'recipe').'-'.$recipe->id.'"');

    expect($start)->not->toBeFalse();

    // To the next row, or to the end of the page.
    $end = strpos($html, 'data-list-row', (int) strpos($html, '>', $start));

    return substr($html, $start, $end === false ? null : $end - $start);
}

it('shows the vault with what the picker matches on', function () {
    $chili = Recipe::factory()->withIngredients(2)->withPrepStep()->create([
        'name' => 'Chili',
        'cookable_by' => CookableBy::Me,
        'effort_tier' => EffortTier::Project60,
        'healthiness' => Healthiness::Healthy,
    ]);
    $chili->bulkIngredients()->attach(BulkIngredient::factory()->create(['name' => 'Ground beef']));

    // The name, the rating with the two icons, then the time over the cook (MM-42).
    $this->get(route('recipes'))
        ->assertOk()
        ->assertSeeInOrder(['Chili', 'Healthy', '1 prep step', 'Splits a bulk pack: Ground beef', '60+ min', 'Me']);
});

it('gives the icons for prep and bulk packs a name, and leaves them off a recipe with neither', function () {
    $chili = Recipe::factory()->create(['name' => 'Chili']);
    $chili->prepSteps()->createMany([
        ['description' => 'Soak the beans', 'lead_time_hours' => 24, 'position' => 1],
        ['description' => 'Dice the onions', 'lead_time_hours' => 0, 'position' => 2],
    ]);
    $chili->bulkIngredients()->attach([
        BulkIngredient::factory()->create(['name' => 'Ground beef'])->id,
        BulkIngredient::factory()->create(['name' => 'Tortillas'])->id,
    ]);

    // An icon with no words beside it is an image with a label, not decoration.
    expect(theVaultRowOf($chili))
        ->toMatch('/mdi-water[^>]*role="img"[^>]*aria-label="2 prep steps"/')
        ->toMatch('/mdi-call-split[^>]*role="img"[^>]*aria-label="Splits a bulk pack: Ground beef, Tortillas"/')
        ->and(theVaultRowOf(Recipe::factory()->create(['name' => 'Toast'])))
        ->not->toContain('mdi-water')
        ->not->toContain('mdi-call-split');
});

it('shows a dish’s photo, or its initials when it has none', function () {
    Storage::fake(PhotoStore::DISK);
    $chili = Recipe::factory()->create(['name' => 'Chili', 'photo' => PhotoStore::put(PhotoImage::resize(aPhoto(400, 300)))]);
    $pasta = Recipe::factory()->create(['name' => 'Quick Pasta']);

    expect(theVaultRowOf($chili))
        ->toContain('src="'.$chili->photoUrl().'"')
        ->not->toContain('data-photo-placeholder')
        // The name is right beside the letters, so they are not read out.
        ->and(theVaultRowOf($pasta))->toMatch('/<span[^>]*aria-hidden="true"[^>]*data-photo-placeholder[^>]*>\s*QP\s*</')
        ->not->toContain('silverware-fork-knife')
        ->not->toContain('Add a photo');
});

it('keeps the fork and knife for a dish whose name has no letters in it', function () {
    expect(theVaultRowOf(Recipe::factory()->create(['name' => '🍕'])))->toContain('silverware-fork-knife');
});

it('keeps saying what is left to check, and doesn’t state what the file didn’t know', function () {
    $row = theVaultRowOf(Recipe::factory()
        ->toCheck(['cookable_by', 'effort_tier'])
        ->cookableBy(CookableBy::Both)
        ->create(['name' => 'Chicken Fajitas']));

    expect($row)
        ->toContain('To check')
        ->toContain('who can cook it and how much cooking it is')
        ->toContain('Not planned until you save it.')
        ->toContain('Time?')
        ->toContain('Cook?')
        ->not->toContain('Both')
        ->not->toContain('30 min');

    // What the file did know is stated, and a checked recipe has no warning.
    expect(theVaultRowOf(Recipe::factory()->toCheck(['kid_off_ramp'])->cookableBy(CookableBy::Both)->create(['name' => 'Curry'])))
        ->toContain('To check')->toContain('Both')->not->toContain('Cook?');
    expect(theVaultRowOf(Recipe::factory()->create(['name' => 'Toast'])))->not->toContain('To check');
});

it('gives a recipe out of the vault the same row, with the way back in', function () {
    $tacos = Recipe::factory()->retired()->withPrepStep()->create([
        'name' => 'White Boy Tacos',
        'cookable_by' => CookableBy::Partner,
        'effort_tier' => EffortTier::Chaos15,
        'healthiness' => Healthiness::Unhealthy,
    ]);

    expect(theVaultRowOf($tacos))
        ->toContain('WB')->toContain('Unhealthy')->toContain('1 prep step')
        ->toContain('15 min')->toContain('Partner')
        ->toContain('Bring back');
});

it('escapes a name on its row', function () {
    expect(theVaultRowOf(Recipe::factory()->create(['name' => '<b>Chili</b>'])))
        ->toContain('&lt;b&gt;Chili&lt;/b&gt;')
        ->not->toContain('<b>Chili');
});

it('says each recipe’s health rating in words, in the vault and out of it', function () {
    Recipe::factory()->create(['name' => 'Beef Bulgogi', 'healthiness' => Healthiness::Medium]);
    Recipe::factory()->create(['name' => 'Chili', 'healthiness' => Healthiness::Healthy]);
    Recipe::factory()->create(['name' => 'Pupusas', 'healthiness' => Healthiness::Unhealthy]);
    // Saved before there was a rating: nothing rates it by itself.
    Recipe::factory()->create(['name' => 'Quick Pasta']);
    Recipe::factory()->retired()->create(['name' => 'Tacos', 'healthiness' => Healthiness::Unhealthy]);
    Recipe::factory()->retired()->create(['name' => 'Toast']);

    Livewire::test(Recipes::class)->assertSeeInOrder([
        'Beef Bulgogi', 'Medium',
        'Chili', 'Healthy',
        'Pupusas', 'Unhealthy',
        'Quick Pasta', 'Not rated yet',
        'Out of the vault',
        'Tacos', 'Unhealthy',
        'Toast', 'Not rated yet',
    ]);
});

it('offers the way in: add, each recipe’s card and the bulk ingredients', function () {
    $recipe = Recipe::factory()->create();

    $this->get(route('recipes'))
        ->assertOk()
        ->assertSee('href="'.route('recipes.new').'"', escape: false)
        ->assertSee('href="'.route('recipes.show', $recipe).'"', escape: false)
        ->assertSee('href="'.route('recipes.bulk-ingredients').'"', escape: false);
});

it('calls the cooks by the household’s own names', function () {
    // Anything showing a cook to a person goes through HouseholdSettings, so
    // renaming one in Settings renames them here too (MM-4).
    HouseholdSettings::set(HouseholdSettings::KEY_COOK_NAMES, ['me' => 'Adrian', 'partner' => 'Milly']);

    Recipe::factory()->cookableBy(CookableBy::Me)->create(['name' => 'Chili']);
    Recipe::factory()->cookableBy(CookableBy::Partner)->create(['name' => 'Pupusas']);
    Recipe::factory()->cookableBy(CookableBy::Both)->create(['name' => 'Tacos']);

    $this->get(route('recipes'))
        ->assertOk()
        ->assertSee('Adrian')
        ->assertSee('Milly')
        // "Both" is not a person, so it keeps the tag's own label.
        ->assertSee('Both')
        ->assertDontSee('Partner');
});

it('says what an empty vault means', function () {
    $this->get(route('recipes'))
        ->assertOk()
        ->assertSee('No recipes yet');
});

it('keeps what is out of the vault in its own list', function () {
    Recipe::factory()->create(['name' => 'Chili']);
    Recipe::factory()->retired()->create(['name' => 'Pupusas']);

    Livewire::test(Recipes::class)
        ->assertSee('In the vault')
        ->assertSee('Out of the vault')
        ->assertSee('Pupusas')
        ->assertSeeInOrder(['In the vault', 'Chili', 'Out of the vault', 'Pupusas']);
});

/*
|--------------------------------------------------------------------------
| What the household is told before removing one (in the editor, MM-38)
|--------------------------------------------------------------------------
*/

/**
 * The recipe's editor, with the removal question open.
 */
function askingToRemove(Recipe $recipe): Testable
{
    return Livewire::test(RecipeEditor::class, ['recipe' => $recipe])->call('confirmRemove');
}

/**
 * What the vault says after a removal from the editor: the sentence it carries
 * back, flashed for the list to show.
 */
function whatTheVaultSays(): string
{
    return (string) session('status');
}

it('keeps Remove off the vault’s rows: each row is the way to its card', function () {
    $chili = Recipe::factory()->create(['name' => 'Chili']);
    Recipe::factory()->retired()->create(['name' => 'Pupusas']);

    Livewire::test(Recipes::class)
        ->assertDontSee('confirmRemove')
        ->assertDontSee('Take it out of the vault')
        ->assertSeeHtml('href="'.route('recipes.show', $chili).'"')
        // Bringing one back only adds to what the picker can choose, so it stays.
        ->assertSee('Bring back');

    Livewire::test(RecipeEditor::class, ['recipe' => $chili])
        ->assertSee('Remove it')
        ->assertSeeHtml('wire:click="confirmRemove"');
});

it('names the night a removal would change', function () {
    $chili = Recipe::factory()->create(['name' => 'Chili']);
    $plan = Plan::factory()->create();
    $night = PlanNight::factory()->for($plan)->on(aVaultNight(2))->withRecipe($chili)->create();

    askingToRemove($chili)
        ->assertSee('Remove Chili from the vault?')
        ->assertSee('It is dinner on '.$night->date->format('D j M'))
        ->assertSee('picks something else for that night');
});

it('promises the cooking history survives, and offers no way to destroy it', function () {
    $chili = Recipe::factory()->create(['name' => 'Chili']);

    foreach ([2, 9, 16] as $daysAgo) {
        MealHistoryEntry::factory()->create([
            'recipe_id' => $chili->id,
            'cooked_on' => aVaultNight(-$daysAgo),
        ]);
    }

    askingToRemove($chili)
        ->assertSee('You have cooked it 3 times')
        ->assertSee('Removing it keeps that record')
        ->assertSee('You have eaten this, and deleting it would take that record with it.')
        // The destructive button is not even on the page.
        ->assertDontSee('Delete it for good');
});

it('offers a real delete for a recipe typed by mistake', function () {
    $mistake = Recipe::factory()->create(['name' => 'Chlii']);

    askingToRemove($mistake)
        ->assertSee('Delete it for good')
        ->call('deleteForGood')
        ->assertRedirect(route('recipes'));

    expect(whatTheVaultSays())->toBe('Chlii is deleted.')
        ->and(Recipe::query()->count())->toBe(0);
});

it('lets the question be dropped', function () {
    $chili = Recipe::factory()->create(['name' => 'Chili']);

    askingToRemove($chili)
        ->assertSet('removing', true)
        ->call('cancelRemove')
        ->assertSet('removing', false)
        ->assertDontSee('Remove Chili from the vault?');

    expect($chili->fresh()->isRetired())->toBeFalse();
});

it('asks the question under the saved name, whatever is typed in the field', function () {
    $chili = Recipe::factory()->create(['name' => 'Chili']);

    Livewire::test(RecipeEditor::class, ['recipe' => $chili])
        ->set('name', 'Chili con carne')
        ->call('confirmRemove')
        ->assertSee('Remove Chili from the vault?');
});

it('shows the vault’s list after the removal, with what it did', function () {
    $chili = Recipe::factory()->create(['name' => 'Chili']);

    askingToRemove($chili)->call('retire')->assertRedirect(route('recipes'));

    $this->get(route('recipes'))
        ->assertOk()
        ->assertSee('Chili is out of the vault');
});

/*
|--------------------------------------------------------------------------
| Removing one
|--------------------------------------------------------------------------
*/

it('takes a recipe out of the vault and says what that did to the plan', function () {
    $chili = Recipe::factory()->create(['name' => 'Chili']);
    $pasta = Recipe::factory()->effort(EffortTier::Chaos15)->cookableBy(CookableBy::Both)->create();

    $plan = Plan::factory()->create();
    $night = PlanNight::factory()->for($plan)->on(aVaultNight(1))->withRecipe($chili)->create();

    askingToRemove($chili)
        ->call('retire')
        ->assertSet('removing', false)
        ->assertRedirect(route('recipes'));

    expect(whatTheVaultSays())
        ->toContain('Chili is out of the vault')
        ->toContain($night->date->format('D j M').' now has a different dinner.');

    expect($chili->fresh()->isRetired())->toBeTrue()
        ->and($night->fresh()->recipe_id)->toBe($pasta->id);
});

it('keeps the history and the past night when it removes a recipe that has been cooked', function () {
    $chili = Recipe::factory()->create(['name' => 'Chili']);
    Recipe::factory()->effort(EffortTier::Chaos15)->cookableBy(CookableBy::Both)->create();

    MealHistoryEntry::factory()->create(['recipe_id' => $chili->id, 'cooked_on' => aVaultNight(-3)]);

    $plan = Plan::factory()->create();
    $past = PlanNight::factory()->for($plan)->on(aVaultNight(-3))->withRecipe($chili)->create();

    askingToRemove($chili)->call('retire');

    expect(whatTheVaultSays())->toContain('Nothing you have cooked was lost.');

    expect(Recipe::query()->whereKey($chili->id)->exists())->toBeTrue()
        ->and(MealHistoryEntry::query()->where('recipe_id', $chili->id)->count())->toBe(1)
        ->and($past->fresh()->recipe_id)->toBe($chili->id);
});

it('never claims a dinner changed when nothing else fitted', function () {
    // The only recipe in the vault is the one being removed, so the re-pick has
    // nothing to put on the night and MM-6 keeps the meal there.
    $chili = Recipe::factory()->create(['name' => 'Chili']);

    $plan = Plan::factory()->create();
    $night = PlanNight::factory()->for($plan)->on(aVaultNight(1))->withRecipe($chili)->create();

    askingToRemove($chili)->call('retire');

    expect(whatTheVaultSays())
        ->not->toContain('now has a different dinner')
        ->toContain($night->date->format('D j M').' kept it')
        ->toContain('Add a recipe that fits');

    // The banner and the plan agree: the night still has chili on it.
    expect($night->fresh()->recipe_id)->toBe($chili->id)
        ->and($night->fresh()->pick_note)->toBe('Kept Chili: nothing else fits.');
});

it('reports only the nights that really changed', function () {
    $chili = Recipe::factory()->create(['name' => 'Chili']);
    $pasta = Recipe::factory()->effort(EffortTier::Chaos15)->cookableBy(CookableBy::Both)->create();

    $plan = Plan::factory()->create();
    $monday = PlanNight::factory()->for($plan)->on(aVaultNight(1))->withRecipe($chili)->create();
    // One alternative in the vault, and it can only be on one night of a window.
    $tuesday = PlanNight::factory()->for($plan)->on(aVaultNight(2))->withRecipe($chili)->create();

    askingToRemove($chili)->call('retire');

    expect(whatTheVaultSays())
        ->toContain($monday->date->format('D j M').' now has a different dinner.')
        ->toContain($tuesday->date->format('D j M').' kept it');

    expect($monday->fresh()->recipe_id)->toBe($pasta->id)
        ->and($tuesday->fresh()->recipe_id)->toBe($chili->id);
});

it('leaves a locked night its dinner, and says so', function () {
    $chili = Recipe::factory()->create(['name' => 'Chili']);
    Recipe::factory()->effort(EffortTier::Chaos15)->cookableBy(CookableBy::Both)->create();

    $plan = Plan::factory()->create();
    $friday = PlanNight::factory()->for($plan)->on(aVaultNight(3))->withRecipe($chili)->locked()->create();

    askingToRemove($chili)
        ->assertSee('is locked, so it keeps this meal')
        ->call('retire');

    expect(whatTheVaultSays())->toContain($friday->date->format('D j M').' keeps it');

    expect($friday->fresh()->recipe_id)->toBe($chili->id);
});

it('brings a recipe back', function () {
    $chili = Recipe::factory()->retired()->create(['name' => 'Chili']);

    Livewire::test(Recipes::class)
        ->call('bringBack', $chili->id)
        ->assertSee('Chili is back in the vault');

    expect($chili->fresh()->isRetired())->toBeFalse();
});

it('deletes a recipe out of the vault for good from its editor, while nothing points at it', function () {
    $mistake = Recipe::factory()->retired()->create(['name' => 'Chlii']);

    Livewire::test(RecipeEditor::class, ['recipe' => $mistake])
        ->assertSee('Delete it')
        ->call('confirmRemove')
        ->assertSee('Delete Chlii for good?')
        ->assertDontSee('Take it out of the vault')
        ->call('deleteForGood')
        ->assertRedirect(route('recipes'));

    expect(whatTheVaultSays())->toBe('Chlii is deleted.')
        ->and(Recipe::query()->count())->toBe(0);
});

it('says why a recipe out of the vault cannot be deleted', function () {
    $chili = Recipe::factory()->retired()->create(['name' => 'Chili']);
    MealHistoryEntry::factory()->create(['recipe_id' => $chili->id, 'cooked_on' => aVaultNight(-2)]);

    Livewire::test(RecipeEditor::class, ['recipe' => $chili])
        ->call('confirmRemove')
        ->assertSee('It cannot be deleted.')
        ->assertDontSee('Delete it for good');
});

it('refuses a delete that would destroy history, even from a stale page', function () {
    // The page was opened when nothing pointed at the recipe; by the time the
    // button is pressed, the household has cooked it.
    $chili = Recipe::factory()->create(['name' => 'Chili']);

    $page = askingToRemove($chili);

    MealHistoryEntry::factory()->create(['recipe_id' => $chili->id, 'cooked_on' => aVaultNight(-1)]);

    // The editor stays, and says so beside the Remove button.
    $page->call('deleteForGood')
        ->assertNoRedirect()
        ->assertSet('removing', false)
        ->assertSee('Chili was kept.');

    expect(Recipe::query()->whereKey($chili->id)->exists())->toBeTrue()
        ->and(MealHistoryEntry::query()->where('recipe_id', $chili->id)->count())->toBe(1)
        // Nothing was written at all: the household asked for the destructive
        // one, so the safe one is offered rather than done behind their back.
        ->and($chili->fresh()->isRetired())->toBeFalse();
});

it('shrugs at a recipe somebody else has already removed', function () {
    $chili = Recipe::factory()->create(['name' => 'Chili']);
    $page = askingToRemove($chili);

    $chili->delete();

    $page->call('retire')->assertOk()->assertRedirect(route('recipes'));

    expect(whatTheVaultSays())->toBe('That recipe is already gone.');
});

it('says so, and keeps the recipe, when both phones collide while the removal re-plans a night', function () {
    theWeekIs();
    // A true deadlock in the re-pick is rethrown by the planner (MM-24). The page
    // must show it as a sentence, not an error.
    $chili = Recipe::factory()->create(['name' => 'Chili', 'effort_tier' => EffortTier::Workhorse30]);
    aPlannedWindowOf($chili);

    app()->instance(MealPlanner::class, new MealPlanner(groceries: aListWhoseWriteFails(aMysqlError(
        1213,
        '40001',
        'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction',
    ))));

    askingToRemove($chili)
        ->call('retire')
        ->assertNoRedirect()
        ->assertSee('Nothing changed. Both phones were changing the plan')
        ->assertDontSee('is out of the vault');

    expect($chili->fresh()->isRetired())->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| Search and the filter chips (MM-38)
|--------------------------------------------------------------------------
|
| The rules are App\Vault\VaultFilter's, unit-tested on their own; these check
| the page wires them up: the chips, the count, and the way back to all of them.
|
*/

function aSmallVault(): void
{
    Recipe::factory()->cookableBy(CookableBy::Me)->effort(EffortTier::Project60)->create(['name' => 'Chili']);
    Recipe::factory()->cookableBy(CookableBy::Partner)->effort(EffortTier::Chaos15)->create(['name' => 'Pupusas']);
    Recipe::factory()->cookableBy(CookableBy::Both)->effort(EffortTier::Chaos15)->create(['name' => 'Quick Pasta']);
    $bulgogi = Recipe::factory()->cookableBy(CookableBy::Both)->effort(EffortTier::Workhorse30)->create(['name' => 'Beef Bulgogi']);
    $bulgogi->bulkIngredients()->attach(BulkIngredient::factory()->create(['name' => 'Ground beef']));
}

it('finds a recipe by what is typed', function () {
    aSmallVault();

    Livewire::test(Recipes::class)
        ->set('search', 'pupu')
        ->assertSee('Pupusas')
        ->assertDontSee('Chili')
        ->assertSee('Showing 1 of 4.');
});

it('narrows to what a cook can make, under their own name', function () {
    HouseholdSettings::set(HouseholdSettings::KEY_COOK_NAMES, ['me' => 'Adrian', 'partner' => 'Milly']);
    aSmallVault();

    Livewire::test(Recipes::class)
        ->assertSee('Milly can cook')
        ->call('chooseCook', 'partner')
        ->assertSet('cook', 'partner')
        ->assertSee('Pupusas')
        ->assertSee('Quick Pasta')
        ->assertDontSee('Chili')
        // Choosing the chip again puts it down.
        ->call('chooseCook', 'partner')
        ->assertSet('cook', '')
        ->assertSee('Chili');
});

it('narrows to the 15-minute recipes and the ones that split a pack, together', function () {
    aSmallVault();

    Livewire::test(Recipes::class)
        ->call('toggleQuick')
        ->assertSee('Pupusas')
        ->assertSee('Quick Pasta')
        ->assertDontSee('Beef Bulgogi')
        ->call('toggleQuick')
        ->call('toggleSplits')
        ->assertSee('Beef Bulgogi')
        ->assertDontSee('Pupusas')
        ->call('toggleQuick')
        ->assertSee('No recipe in the vault matches that.');
});

it('shows them all again from the All chip', function () {
    aSmallVault();

    Livewire::test(Recipes::class)
        ->set('search', 'nothing like this')
        ->call('toggleQuick')
        ->assertSee('No recipe in the vault matches that.')
        ->call('showAll')
        ->assertSet('search', '')
        ->assertSet('quick', false)
        ->assertSee('Chili')
        ->assertSee('Pupusas');
});

it('keeps the search in the address, so Back from a recipe lands on the same list', function () {
    aSmallVault();

    $this->get(route('recipes', ['q' => 'bulgogi', 'quick' => 0]))
        ->assertOk()
        ->assertSee('Beef Bulgogi')
        ->assertDontSee('Pupusas');
});

it('says what an empty vault means rather than that nothing matched', function () {
    Livewire::test(Recipes::class)
        ->set('search', 'chili')
        ->assertSee('No recipes yet')
        ->assertDontSee('No recipe in the vault matches that.');
});

it('reads the cooks’ names once a render, however long the vault is', function () {
    // The search re-renders on every pause in the typing, so a query per row would
    // be a query per row per keystroke (MM-38 review).
    $queriesFor = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(Recipes::class)->set('search', 'a');
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    Recipe::factory()->cookableBy(CookableBy::Me)->create(['name' => 'Chili']);
    Recipe::factory()->cookableBy(CookableBy::Partner)->retired()->create(['name' => 'Pupusas']);
    $few = $queriesFor();

    Recipe::factory()->count(6)->cookableBy(CookableBy::Me)->create();
    Recipe::factory()->count(6)->cookableBy(CookableBy::Partner)->create();
    Recipe::factory()->count(4)->cookableBy(CookableBy::Partner)->retired()->create();

    expect($queriesFor())->toBe($few);
});
