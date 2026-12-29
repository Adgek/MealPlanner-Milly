<?php

use App\Enums\CookableBy;
use App\Enums\EffortTier;
use App\Enums\Healthiness;
use App\Livewire\Plan;
use App\Livewire\RecipeCard;
use App\Livewire\RecipeEditor;
use App\Livewire\Recipes;
use App\Models\BulkIngredient;
use App\Models\FreezerItem;
use App\Models\Recipe;
use App\Photos\PhotoImage;
use App\Photos\PhotoStore;
use App\Planning\MealPlanner;
use App\Settings\HouseholdSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * A recipe at a glance (MM-41): the read-only card a recipe opens on, with the
 * editor behind an Edit button. The household's pick in docs/design.md, "The recipe
 * card": the photo, the facts, how it goes in the order it happens, then what to buy
 * and what to check you have.
 */

/**
 * Chili, as ExampleDataSeeder has it.
 */
function theChili(): Recipe
{
    $chili = Recipe::factory()->withPrepStep('Soak the beans', 24)->create([
        'name' => 'Chili',
        'cookable_by' => CookableBy::Me,
        'effort_tier' => EffortTier::Project60,
        'kid_off_ramp' => 'Keep a bowl back before the chili powder.',
    ]);

    $chili->ingredients()->createMany([
        ['name' => 'Ground beef', 'quantity' => 1, 'unit' => 'lb', 'store_section' => 'Meat', 'pantry_basic' => false],
        ['name' => 'Onion', 'quantity' => 2, 'unit' => 'count', 'store_section' => 'Produce', 'pantry_basic' => false],
        ['name' => 'Cumin', 'quantity' => 1, 'unit' => 'tbsp', 'store_section' => 'Pantry', 'pantry_basic' => true],
    ]);
    $chili->bulkIngredients()->attach(BulkIngredient::factory()->create(['name' => 'Ground beef', 'fridge_life_days' => 2]));

    return $chili;
}

it('opens a recipe as a card to read, with nothing to fill in', function () {
    $chili = theChili();

    $html = $this->get('/recipes/'.$chili->id)
        ->assertOk()
        ->assertSeeInOrder(['Chili', 'Me can cook', '60+ min', 'How it goes', 'Soak the beans', 'Cook', 'Keep a bowl back', 'To buy', 'Ground beef', '1 lb', 'Check you have', 'Cumin', '1 tbsp'])
        ->assertSee('href="'.route('recipes.edit', $chili).'"', escape: false)
        ->getContent();

    expect($html)->not->toMatch('/<(form|input|select|textarea)\b/i')
        ->not->toContain('Save the recipe');
});

/*
|--------------------------------------------------------------------------
| What it shows
|--------------------------------------------------------------------------
*/

/**
 * The opening tag of each fold on the page, under its title.
 *
 * @return array<string, string>
 */
function theFoldsOn(string $html): array
{
    preg_match_all('/(<details\b[^>]*>)[\s\S]*?data-fold-title>\s*([^<]+?)\s*</', $html, $matches);

    return array_combine($matches[2], $matches[1]);
}

it('calls the cook by the household’s own name', function () {
    HouseholdSettings::set(HouseholdSettings::KEY_COOK_NAMES, ['me' => 'Adrian', 'partner' => 'Milly']);

    $this->get(route('recipes.show', theChili()))->assertSee('Adrian can cook')->assertDontSee('Me can cook');
});

it('says how healthy it is, last in the row of facts, and says so when nobody has rated it', function (?Healthiness $rating, string $says) {
    $chili = theChili();
    $chili->update(['healthiness' => $rating]);

    $this->get(route('recipes.show', $chili))->assertSeeInOrder(['Me can cook', '60+ min', 'Health rating:', $says, 'How it goes']);
})->with([
    [Healthiness::Healthy, 'Healthy'],
    [Healthiness::Medium, 'Medium'],
    [Healthiness::Unhealthy, 'Unhealthy'],
    [null, 'Not rated yet'],
]);

it('puts the prep in the order it happens, whatever order it was typed in', function () {
    $recipe = Recipe::factory()->create();
    $recipe->prepSteps()->createMany([
        ['description' => 'Dice the onions', 'lead_time_hours' => 0, 'position' => 0],
        ['description' => 'Marinate the beef', 'lead_time_hours' => 2, 'position' => 1],
        ['description' => 'Thaw the stock', 'lead_time_hours' => 48, 'position' => 2],
    ]);

    $this->get(route('recipes.show', $recipe))->assertSeeInOrder([
        '2 days before dinner', 'Thaw the stock',
        '2 hours before dinner', 'Marinate the beef',
        'Cook', 'Dice the onions',
        'For the kids',
    ]);
});

it('folds the cooking steps under Cook, numbered, with the first one peeking', function () {
    $chili = theChili();
    $chili->prepSteps()->create(['description' => 'Dice the onions', 'lead_time_hours' => 0, 'position' => 1]);
    $chili->update(['cook_steps' => ['Brown the beef.', 'Add <b>the</b> spices.', 'Lid on, low heat.']]);

    $html = $this->get(route('recipes.show', $chili))
        ->assertSeeInOrder(['Cook', 'Dice the onions', '3 steps', 'Brown the beef.', '1', 'Brown the beef.', '2', 'Add <b>the</b> spices.', '3', 'Lid on, low heat.', 'For the kids'])
        ->assertDontSee('data-cook-reminder', escape: false)
        ->assertDontSee('<b>the</b>', escape: false)
        ->getContent();

    expect(theFoldsOn($html))->toHaveKeys(['3 steps', 'To buy', 'Check you have'])
        ->and(theFoldsOn($html)['3 steps'])->not->toMatch('/\sopen\b/');
});

it('shows a single line on how to cook it as a plain reminder, never folded', function () {
    $chili = theChili();
    $chili->update(['cook_steps' => ['Brown the beef, then the seasoning.']]);

    $html = $this->get(route('recipes.show', $chili))
        ->assertSeeInOrder(['Cook', 'Brown the beef, then the seasoning.', 'For the kids'])
        ->assertDontSee('1 step')
        ->getContent();

    expect(array_keys(theFoldsOn($html)))->toBe(['To buy', 'Check you have']);
});

it('adds nothing to a recipe with nothing written on how to cook it', function () {
    $html = $this->get(route('recipes.show', theChili()))
        ->assertDontSee('data-cook-reminder', escape: false)
        ->assertDontSee('data-cook-steps', escape: false)
        ->getContent();

    expect(array_keys(theFoldsOn($html)))->toBe(['To buy', 'Check you have']);
});

it('folds what to check for and opens what to buy', function () {
    $folds = theFoldsOn($this->get(route('recipes.show', theChili()))->getContent());

    expect($folds)->toHaveKeys(['To buy', 'Check you have'])
        ->and($folds['To buy'])->toMatch('/\sopen\b/')
        ->and($folds['Check you have'])->not->toMatch('/\sopen\b/');
});

it('folds a long list and splits it by store section, in the household’s walk', function () {
    HouseholdSettings::set(HouseholdSettings::KEY_STORE_SECTION_ORDER, ['Spices', 'Produce']);
    $curry = Recipe::factory()->create(['name' => 'Chicken Curry']);

    foreach (range(1, 30) as $n) {
        $curry->ingredients()->create(['name' => "Thing {$n}", 'quantity' => $n, 'unit' => 'g', 'store_section' => $n % 2 ? 'Produce' : 'Spices', 'pantry_basic' => false]);
    }

    $html = $this->get(route('recipes.show', $curry))
        ->assertSeeInOrder(['To buy', '30', 'Spices', 'Thing 2', 'Produce', 'Thing 1'])
        ->getContent();

    expect(theFoldsOn($html)['To buy'])->not->toMatch('/\sopen\b/');
});

it('says which ingredient splits a bulk pack, and names a pack no ingredient is called after', function () {
    $chili = theChili();
    $chili->bulkIngredients()->attach(BulkIngredient::factory()->create(['name' => 'Tortillas', 'fridge_life_days' => 1]));

    $this->get(route('recipes.show', $chili))
        ->assertSeeInOrder(['Ground beef', 'Splits a bulk pack, keeps 2 days'])
        ->assertSee('Also splits a pack of Tortillas, keeps 1 day');
});

it('links the source when it is a web address, and only says it when it isn’t', function () {
    $this->get(route('recipes.show', Recipe::factory()->fromSource('https://www.example.com/chili')->create()))
        ->assertSee('example.com')
        ->assertSee('href="https://www.example.com/chili"', escape: false)
        ->assertSee('rel="noopener noreferrer"', escape: false);

    $this->get(route('recipes.show', Recipe::factory()->fromSource('javascript:alert(1)')->create()))
        ->assertSee('javascript:alert(1)')
        ->assertDontSee('href="javascript', escape: false);
});

it('shows the large photo', function () {
    Storage::fake(PhotoStore::DISK);
    $recipe = Recipe::factory()->create(['photo' => PhotoStore::put(PhotoImage::resize(aPhoto(1000, 800)))]);

    $this->get(route('recipes.show', $recipe))->assertSee('src="'.$recipe->photoUrl('large').'"', escape: false);
});

it('still looks finished with no photo, no kid off-ramp, no prep, no packs and no source', function () {
    $recipe = Recipe::factory()->create(['name' => 'Toast', 'kid_off_ramp' => null]);
    $recipe->ingredients()->create(['name' => 'Bread', 'quantity' => null, 'unit' => null, 'store_section' => null, 'pantry_basic' => false]);

    $this->get(route('recipes.show', $recipe))
        ->assertOk()
        ->assertSeeInOrder(['Toast', 'How it goes', 'Cook', 'For the kids', 'No kid off-ramp yet', 'To buy', 'Bread'])
        ->assertDontSee('Check you have')
        ->assertDontSee('Where it is from')
        ->assertDontSee('Splits a bulk pack')
        ->assertDontSee('<img', escape: false);
});

it('says so when a recipe has no ingredients at all, which only the database can store', function () {
    $this->get(route('recipes.show', Recipe::factory()->create()))->assertOk()->assertSee('No ingredients yet');
});

it('escapes what the household typed', function () {
    $this->get(route('recipes.show', Recipe::factory()->create(['name' => '<b>Chili</b>', 'kid_off_ramp' => '<script>x</script>'])))
        ->assertSee('<b>Chili</b>')
        ->assertDontSee('<b>Chili</b>', escape: false)
        ->assertDontSee('<script>x</script>', escape: false);
});

it('sends a recipe waiting to be checked to Edit, and doesn’t state what the file didn’t know', function () {
    $recipe = Recipe::factory()->toCheck(['cookable_by', 'effort_tier', 'amounts'])->cookableBy(CookableBy::Both)->create();
    $recipe->ingredients()->create(['name' => 'Lime', 'quantity' => 2, 'unit' => 'count', 'quantity_guessed' => true]);

    $this->get(route('recipes.show', $recipe))
        ->assertSee('Not planned until you check it.')
        ->assertSee('who can cook it, how much cooking it is and the guessed amounts')
        ->assertSee('Edit and check it')
        ->assertSee('Who cooks: to check')
        ->assertSee('Time: to check')
        ->assertDontSee('Both can cook')
        ->assertSee('Amount guessed');
});

it('says a retired recipe is out of the vault', function () {
    $this->get(route('recipes.show', Recipe::factory()->retired()->create()))->assertOk()->assertSee('Out of the vault.');
    $this->get(route('recipes.show', Recipe::factory()->create()))->assertDontSee('Out of the vault.');
});

/*
|--------------------------------------------------------------------------
| Getting there and back
|--------------------------------------------------------------------------
*/

it('leaves the fixed recipe pages alone', function (string $path, string $says) {
    $this->get($path)->assertOk()->assertSee($says);
})->with([
    ['/recipes/new', 'Add a recipe'],
    ['/recipes/bulk-ingredients', 'The shared packs worth buying whole'],
    ['/recipes/file-format', 'milly-recipe/1'],
]);

it('says not found for a recipe that is gone, and for an address that is no recipe', function (string $path) {
    $this->get($path)->assertNotFound();
})->with(['/recipes/999999', '/recipes/chili', '/recipes/0', '/recipes/-1']);

it('comes back to the card after a save, showing the change', function () {
    $chili = theChili();

    Livewire::test(RecipeEditor::class, ['recipe' => $chili])
        ->assertSee('Saving takes you back to the recipe.')
        ->set('kidOffRamp', 'Beans on the side.')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('recipes.show', $chili));

    $this->get(route('recipes.show', $chili))->assertSee('Chili is saved.')->assertSee('Beans on the side.');
});

it('leaves the editor without saving for the card, or for the list when the recipe is new', function () {
    $chili = theChili();

    Livewire::test(RecipeEditor::class, ['recipe' => $chili])->assertSeeHtml('href="'.route('recipes.show', $chili).'"');
    Livewire::test(RecipeEditor::class)->assertSee('Saving takes you back to the vault.')->assertSeeHtml('href="'.route('recipes').'"');
});

it('goes back to the same search and filters, also after an edit', function () {
    $chili = theChili();
    $list = route('recipes', ['q' => 'chi', 'cook' => 'me', 'splits' => 1]);

    Livewire::test(Recipes::class)
        ->set('search', 'chi')
        ->call('chooseCook', 'me')
        ->call('toggleSplits');

    $this->get(route('recipes.show', $chili))->assertSee('href="'.e($list).'"', escape: false);
    Livewire::test(RecipeEditor::class, ['recipe' => $chili])->call('save');
    $this->get(route('recipes.show', $chili))->assertSee('href="'.e($list).'"', escape: false);

    // The address the link gives opens the same list.
    Recipe::factory()->create(['name' => 'Pupusas']);
    $this->get($list)->assertSee('Showing 1 of 2.')->assertSee('Chili')->assertDontSee('Pupusas');
});

it('goes back to the whole list once the filters are cleared, or when it was never opened', function () {
    $chili = theChili();
    $back = function () use ($chili): string {
        preg_match('/<a\b[^>]*data-back[^>]*>/', $this->get(route('recipes.show', $chili))->getContent(), $link);

        return $link[0] ?? '';
    };

    expect($back())->toContain('href="'.route('recipes').'"');

    $list = Livewire::test(Recipes::class)->set('search', 'chi');
    expect($back())->toContain('?q=chi');

    $list->call('showAll');
    expect($back())->toContain('href="'.route('recipes').'"');
});

/**
 * The way back at the bottom of a card opened at this address.
 */
function theWayBackAt(string $address): string
{
    preg_match('/<a\b[^>]*data-back[^>]*>.*?<\/a>/s', test()->get($address)->assertOk()->getContent(), $link);

    return $link[0] ?? '';
}

it('opens from a dish on the plan, which it remembers', function () {
    theWeekIs();
    $chili = theChili();
    $shop = aPlannedWindowOf($chili)->shopping_date->toDateString();

    // One night of Chili, and the nights off beside it lead nowhere.
    expect(substr_count(Livewire::test(Plan::class)->html(), 'href="'.route('recipes.show', [$chili, 'plan' => $shop]).'"'))->toBe(1);
});

it('leads back to the plan when it was opened from there, whatever the list last showed', function () {
    $chili = theChili();
    Livewire::test(Recipes::class)->set('search', 'chi');

    expect(theWayBackAt(route('recipes.show', [$chili, 'plan' => '2026-12-30'])))
        ->toContain('href="'.route('plan', ['shop' => '2026-12-30']).'"')
        ->toContain('Back to the plan')
        // The same recipe opened from the list still leads back to the list.
        ->and(theWayBackAt(route('recipes.show', $chili)))
        ->toContain('href="'.route('recipes', ['q' => 'chi']).'"')
        ->toContain('Back to the recipes');
});

it('still leads back to the plan after an edit, saved or not', function () {
    $chili = theChili();
    $card = route('recipes.show', [$chili, 'plan' => '2026-12-30']);
    $editor = route('recipes.edit', [$chili, 'plan' => '2026-12-30']);

    $this->get($card)->assertSee('href="'.$editor.'"', escape: false);
    $this->get($editor)->assertSee('href="'.$card.'"', escape: false);

    Livewire::withQueryParams(['plan' => '2026-12-30'])
        ->test(RecipeEditor::class, ['recipe' => $chili])
        // A save that is refused first doesn't forget it.
        ->set('name', '')->call('save')->assertHasErrors('name')
        ->set('name', 'Chili')->call('save')
        ->assertRedirect($card);

    expect(theWayBackAt($card))->toContain('Back to the plan');
});

it('keeps the way back on both Edit buttons of a recipe to check', function () {
    $recipe = Recipe::factory()->toCheck()->create();

    expect(substr_count(
        $this->get(route('recipes.show', [$recipe, 'plan' => '2026-12-30']))->getContent(),
        'href="'.route('recipes.edit', [$recipe, 'plan' => '2026-12-30']).'"',
    ))->toBe(2);
});

it('ignores a plan in the address that is no date', function (string $query) {
    expect(theWayBackAt(route('recipes.show', theChili()).$query))
        ->toContain('Back to the recipes')
        ->not->toContain('script');
})->with(['?plan=', '?plan=soon', '?plan[]=2026-12-30', '?plan=2026-12-300', '?plan=%22%3E%3Cscript%3E']);

it('opens the plan on the shop the dish was tapped on, while the plan still offers it', function () {
    theWeekIs();
    aPlannedWindowOf(theChili());

    // The next shop is planned, so the page opens on it by itself.
    $current = (new MealPlanner)->currentWindow()->shoppingDate->toDateString();
    $next = (new MealPlanner)->nextWindow()->shoppingDate->toDateString();

    Livewire::test(Plan::class)->assertSet('shoppingDate', $next);
    Livewire::withQueryParams(['shop' => $current])->test(Plan::class)->assertSet('shoppingDate', $current);
    Livewire::withQueryParams(['shop' => '2020-01-01'])->test(Plan::class)->assertSet('shoppingDate', $next);
    Livewire::withQueryParams(['shop' => ['x']])->test(Plan::class)->assertSet('shoppingDate', $next);
});

it('leads nowhere from a freezer meal on the plan, which is not a recipe', function () {
    theWeekIs();
    aPlannedWindowOf(FreezerItem::factory()->portions(3)->create());

    expect(Livewire::test(Plan::class)->html())->not->toContain(route('recipes').'/');
});

it('reads the card without a query per ingredient', function () {
    $count = function (Recipe $recipe): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(RecipeCard::class, ['recipe' => $recipe->fresh()]);

        return tap(count(DB::getQueryLog()), fn () => DB::disableQueryLog());
    };

    $few = Recipe::factory()->cookableBy(CookableBy::Me)->withIngredients(1)->create();
    $many = Recipe::factory()->cookableBy(CookableBy::Me)->withIngredients(30)->create();

    // The first render asks once whether the settings table is there.
    $count($few);

    expect($count($many))->toBe($count($few));
});
