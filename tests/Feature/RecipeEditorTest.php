<?php

use App\Enums\CookableBy;
use App\Enums\EffortTier;
use App\Enums\Healthiness;
use App\Grocery\GroceryListBuilder;
use App\Livewire\RecipeEditor;
use App\Models\BulkIngredient;
use App\Models\Ingredient;
use App\Models\Recipe;
use App\Models\RecipePrepStep;
use App\Settings\HouseholdSettings;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The recipe editor (MM-15): every field AppPlan.md's recipe vault lists, so
 * everything the import in MM-5 will load can also be typed in by hand.
 *
 * Two things are worth the test time, the same two as MM-4's settings page.
 * First, that every field really saves — a form that silently drops the kid
 * off-ramp or an amount is worse than no form, because the household believes
 * the recipe is right. Second, that bad input is refused with something a person
 * can act on, and that a refused save writes nothing at all.
 */

/**
 * Every field filled in, so a field that fails to save shows up as an absence.
 *
 * @return array<string, mixed>
 */
function aFilledInRecipe(): array
{
    return [
        'name' => 'Beef Bulgogi',
        'cookableBy' => CookableBy::Partner->value,
        'effortTier' => EffortTier::Chaos15->value,
        'kidOffRamp' => 'Pull some plain beef and rice out before the sauce.',
        'ingredients' => [
            ['name' => 'Ground beef', 'quantity' => '1', 'unit' => 'lb', 'store_section' => 'Meat', 'pantry_basic' => false],
            ['name' => 'Soy sauce', 'quantity' => '60', 'unit' => 'ml', 'store_section' => 'Pantry', 'pantry_basic' => true],
        ],
        'prepSteps' => [
            ['description' => 'Marinate the beef', 'lead_time_hours' => '2'],
        ],
    ];
}

/**
 * The editor with a valid recipe in it, and one thing changed.
 *
 * @param  array<string, mixed>  $overrides
 */
function aRecipeForm(array $overrides = [], ?Recipe $recipe = null): Testable
{
    $component = $recipe === null
        ? Livewire::test(RecipeEditor::class)
        : Livewire::test(RecipeEditor::class, ['recipe' => $recipe]);

    $component->set(aFilledInRecipe());

    foreach ($overrides as $property => $value) {
        $component->set($property, $value);
    }

    return $component;
}

/*
|--------------------------------------------------------------------------
| Opening it
|--------------------------------------------------------------------------
*/

it('opens a new recipe on the middle of each scale', function () {
    Livewire::test(RecipeEditor::class)
        ->assertOk()
        ->assertSet('recipeId', null)
        ->assertSet('cookableBy', CookableBy::Both->value)
        ->assertSet('effortTier', EffortTier::Workhorse30->value)
        // One empty ingredient row, so the shape of the thing is visible.
        ->assertCount('ingredients', 1)
        ->assertSee('Add a recipe');
});

it('opens with the recipe the household has', function () {
    $beef = BulkIngredient::factory()->create(['name' => 'Ground beef']);

    $recipe = Recipe::factory()->create([
        'name' => 'Chili',
        'cookable_by' => CookableBy::Me,
        'effort_tier' => EffortTier::Project60,
        'kid_off_ramp' => 'Keep a bowl back before the chili powder.',
    ]);

    $recipe->bulkIngredients()->attach($beef);
    $recipe->ingredients()->create([
        'name' => 'Dried kidney beans',
        'quantity' => 400,
        'unit' => 'g',
        'store_section' => 'Dry goods',
        'pantry_basic' => false,
    ]);
    $recipe->prepSteps()->create(['description' => 'Soak the beans', 'lead_time_hours' => 24, 'position' => 0]);

    Livewire::test(RecipeEditor::class, ['recipe' => $recipe])
        ->assertOk()
        ->assertSet('recipeId', $recipe->id)
        ->assertSet('name', 'Chili')
        ->assertSet('cookableBy', 'me')
        ->assertSet('effortTier', '60_min_project')
        ->assertSet('kidOffRamp', 'Keep a bowl back before the chili powder.')
        ->assertSet('bulkIngredientIds', [$beef->id])
        ->assertSet('ingredients.0.name', 'Dried kidney beans')
        // "400.00" in the column reads as "400" in a form.
        ->assertSet('ingredients.0.quantity', '400')
        ->assertSet('prepSteps.0.description', 'Soak the beans')
        ->assertSet('prepSteps.0.lead_time_hours', '24');
});

it('renders the recipe’s values server-side, for the first paint', function () {
    $recipe = Recipe::factory()->create(['name' => 'Pupusas']);

    $this->get(route('recipes.edit', $recipe))
        ->assertOk()
        ->assertSee('value="Pupusas"', escape: false)
        ->assertSee('Save the recipe');
});

it('offers the cooks by the household’s own names', function () {
    HouseholdSettings::set(HouseholdSettings::KEY_COOK_NAMES, ['me' => 'Adrian', 'partner' => 'Milly']);

    Livewire::test(RecipeEditor::class)
        ->assertSee('Adrian')
        ->assertSee('Milly')
        ->assertSee('Both')
        ->assertDontSee('Partner');
});

it('says so when the recipe it is editing is out of the vault', function () {
    $recipe = Recipe::factory()->retired()->create();

    Livewire::test(RecipeEditor::class, ['recipe' => $recipe])
        ->assertSet('retired', true)
        ->assertSee('out of the vault');
});

/*
|--------------------------------------------------------------------------
| Saving
|--------------------------------------------------------------------------
*/

it('saves every field of a new recipe', function () {
    aRecipeForm()
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('recipes'));

    $recipe = Recipe::query()->firstWhere('name', 'Beef Bulgogi');

    expect($recipe)->not->toBeNull()
        ->and($recipe->cookable_by)->toBe(CookableBy::Partner)
        ->and($recipe->effort_tier)->toBe(EffortTier::Chaos15)
        ->and($recipe->kid_off_ramp)->toBe('Pull some plain beef and rice out before the sauce.')
        ->and($recipe->isRetired())->toBeFalse();
});

it('saves the ingredients with their amounts and units apart', function () {
    aRecipeForm()->call('save')->assertHasNoErrors();

    $ingredients = Recipe::query()->firstWhere('name', 'Beef Bulgogi')->ingredients;

    expect($ingredients)->toHaveCount(2)
        ->and($ingredients[0]->name)->toBe('Ground beef')
        ->and($ingredients[0]->quantity)->toBe(1.0)
        ->and($ingredients[0]->unit)->toBe('lb')
        ->and($ingredients[0]->store_section)->toBe('Meat')
        ->and($ingredients[0]->pantry_basic)->toBeFalse()
        ->and($ingredients[1]->quantity)->toBe(60.0)
        ->and($ingredients[1]->unit)->toBe('ml')
        ->and($ingredients[1]->pantry_basic)->toBeTrue();
});

it('saves an ingredient nobody measures', function () {
    aRecipeForm(['ingredients' => [
        ['name' => 'Soy sauce', 'quantity' => '', 'unit' => '', 'store_section' => '', 'pantry_basic' => false],
    ]])->call('save')->assertHasNoErrors();

    $ingredient = Recipe::query()->firstWhere('name', 'Beef Bulgogi')->ingredients->first();

    // Empty is null, not zero: "a splash of soy" has no amount, and 0 lb would
    // merge into the grocery list as an amount (MM-7).
    expect($ingredient->quantity)->toBeNull()
        ->and($ingredient->unit)->toBeNull()
        ->and($ingredient->store_section)->toBeNull();
});

it('saves the prep steps in the order they are shown', function () {
    aRecipeForm(['prepSteps' => [
        ['description' => 'Soak the beans', 'lead_time_hours' => '24'],
        ['description' => 'Dice the onions', 'lead_time_hours' => '0'],
    ]])->call('save')->assertHasNoErrors();

    $steps = Recipe::query()->firstWhere('name', 'Beef Bulgogi')->prepSteps;

    expect($steps->pluck('description')->all())->toBe(['Soak the beans', 'Dice the onions'])
        ->and($steps[0]->position)->toBe(0)
        ->and($steps[0]->lead_time_hours)->toBe(24)
        ->and($steps[1]->position)->toBe(1)
        ->and($steps[1]->lead_time_hours)->toBe(0);
});

it('saves the bulk packs it splits', function () {
    $beef = BulkIngredient::factory()->create(['name' => 'Ground beef']);
    $tortillas = BulkIngredient::factory()->create(['name' => 'Tortillas']);

    aRecipeForm(['bulkIngredientIds' => [(string) $beef->id, (string) $tortillas->id]])
        ->call('save')
        ->assertHasNoErrors();

    expect(Recipe::query()->firstWhere('name', 'Beef Bulgogi')->bulkIngredients->pluck('name')->sort()->values()->all())
        ->toBe(['Ground beef', 'Tortillas']);
});

it('drops a tag the household unticked', function () {
    $beef = BulkIngredient::factory()->create(['name' => 'Ground beef']);
    $recipe = Recipe::factory()->withIngredients(1)->create(['name' => 'Beef Bulgogi']);
    $recipe->bulkIngredients()->attach($beef);

    Livewire::test(RecipeEditor::class, ['recipe' => $recipe])
        ->set('bulkIngredientIds', [])
        ->call('save')
        ->assertHasNoErrors();

    expect($recipe->fresh()->bulkIngredients)->toHaveCount(0)
        // The bulk ingredient itself is untouched: it is shared.
        ->and(BulkIngredient::query()->whereKey($beef->id)->exists())->toBeTrue();
});

it('rewrites the ingredients and prep steps of a recipe it edits', function () {
    $recipe = Recipe::factory()->withIngredients(3)->withPrepStep()->create(['name' => 'Chili']);

    Livewire::test(RecipeEditor::class, ['recipe' => $recipe])
        ->set('ingredients', [
            ['name' => 'Ground beef', 'quantity' => '2', 'unit' => 'lb', 'store_section' => 'Meat', 'pantry_basic' => false],
        ])
        ->set('prepSteps', [])
        ->call('save')
        ->assertHasNoErrors();

    expect($recipe->fresh()->ingredients->pluck('name')->all())->toBe(['Ground beef'])
        ->and($recipe->fresh()->ingredients->first()->quantity)->toBe(2.0)
        ->and($recipe->fresh()->prepSteps)->toHaveCount(0)
        // Rewritten, not duplicated.
        ->and(Ingredient::query()->where('ingredientable_id', $recipe->id)->count())->toBe(1)
        ->and(RecipePrepStep::query()->where('recipe_id', $recipe->id)->count())->toBe(0);
});

it('edits a recipe without adding a second one', function () {
    $recipe = Recipe::factory()->withIngredients(1)->create(['name' => 'Chili']);

    Livewire::test(RecipeEditor::class, ['recipe' => $recipe])
        ->set('name', 'Chili con carne')
        ->call('save')
        ->assertHasNoErrors();

    expect(Recipe::query()->count())->toBe(1)
        ->and($recipe->fresh()->name)->toBe('Chili con carne');
});

it('throws away the rows nobody typed in', function () {
    Livewire::test(RecipeEditor::class)
        ->set('name', 'Quick Pasta')
        // The blank row a new recipe opens with, plus two the household added
        // and thought better of.
        ->call('addIngredient')
        ->call('addPrepStep')
        ->set('ingredients.1.name', 'Pasta')
        ->call('save')
        ->assertHasNoErrors();

    $recipe = Recipe::query()->firstWhere('name', 'Quick Pasta');

    expect($recipe->ingredients->pluck('name')->all())->toBe(['Pasta'])
        ->and($recipe->prepSteps)->toHaveCount(0);
});

it('adds and removes rows without saving anything', function () {
    Livewire::test(RecipeEditor::class)
        ->call('addIngredient')
        ->assertCount('ingredients', 2)
        ->call('removeIngredient', 0)
        ->assertCount('ingredients', 1)
        ->call('addPrepStep')
        ->call('addPrepStep')
        ->assertCount('prepSteps', 2)
        ->call('removePrepStep', 1)
        ->assertCount('prepSteps', 1);

    expect(Recipe::query()->count())->toBe(0);
});

it('trims what the household typed', function () {
    aRecipeForm([
        'name' => '  Beef Bulgogi ',
        'kidOffRamp' => "  Plain beef and rice.  \n",
        'ingredients.0.name' => '  Ground beef ',
    ])->call('save')->assertHasNoErrors();

    $recipe = Recipe::query()->firstWhere('name', 'Beef Bulgogi');

    expect($recipe)->not->toBeNull()
        ->and($recipe->kid_off_ramp)->toBe('Plain beef and rice.')
        ->and($recipe->ingredients->first()->name)->toBe('Ground beef');
});

it('says what it saved on the page it goes back to', function () {
    aRecipeForm()->call('save')->assertRedirect(route('recipes'));

    $this->get(route('recipes'))->assertOk()->assertSee('Beef Bulgogi is saved.');
});

/*
|--------------------------------------------------------------------------
| Validation
|--------------------------------------------------------------------------
*/

it('refuses a recipe with no name', function () {
    aRecipeForm(['name' => '  '])
        ->call('save')
        ->assertHasErrors('name')
        ->assertSee('Give the recipe a name.');

    expect(Recipe::query()->count())->toBe(0);
});

it('refuses a name another recipe already has', function () {
    Recipe::factory()->create(['name' => 'Beef Bulgogi']);

    aRecipeForm()
        ->call('save')
        ->assertHasErrors('name')
        ->assertSee('There is already a recipe with that name.');

    expect(Recipe::query()->count())->toBe(1);
});

it('lets a recipe keep its own name', function () {
    $recipe = Recipe::factory()->create(['name' => 'Beef Bulgogi']);

    aRecipeForm(recipe: $recipe)->call('save')->assertHasNoErrors();
});

it('refuses a name longer than a plan can print', function () {
    aRecipeForm(['name' => str_repeat('a', 121)])
        ->call('save')
        ->assertHasErrors('name')
        ->assertSee('Keep the name to 120 characters or fewer.');
});

it('refuses a cook or an effort tier it does not know', function (string $field, string $message) {
    aRecipeForm([$field => 'whenever'])
        ->call('save')
        ->assertHasErrors($field)
        ->assertSee($message);
})->with([
    ['cookableBy', 'Say who is willing to cook it.'],
    ['effortTier', 'Say how much cooking it is.'],
]);

it('refuses an ingredient row with an amount but no name', function () {
    aRecipeForm(['ingredients' => [
        ['name' => '', 'quantity' => '2', 'unit' => 'lb', 'store_section' => '', 'pantry_basic' => false],
    ]])
        ->call('save')
        ->assertHasErrors('ingredients.0.name')
        ->assertSee('Name the ingredient, or remove the row.');
});

it('refuses an amount that is not a number', function () {
    aRecipeForm(['ingredients.0.quantity' => 'a handful'])
        ->call('save')
        ->assertHasErrors('ingredients.0.quantity')
        ->assertSee('Give the amount as a number');
});

it('refuses an amount the column would round away', function () {
    // decimal(8,2): a third decimal place would be dropped silently.
    aRecipeForm(['ingredients.0.quantity' => '0.333'])
        ->call('save')
        ->assertHasErrors('ingredients.0.quantity')
        ->assertSee('two decimal places');
});

it('refuses an amount that is not an amount', function (string $value) {
    // Zero is not "no amount", it is a line on the grocery list that says to buy
    // nothing: "Cumin — 0 tsp". Leaving the box empty is how you say you do not
    // measure it.
    aRecipeForm(['ingredients.0.quantity' => $value])
        ->call('save')
        ->assertHasErrors('ingredients.0.quantity')
        ->assertSee('An amount has to be more than zero.');
})->with([
    'zero' => ['0'],
    'nothing at all' => ['0.00'],
    'negative' => ['-1'],
]);

it('refuses the same ingredient twice on one recipe', function () {
    // Two identical rows merge into one line of double the amount on the grocery
    // list (MM-7), with nothing on the recipe saying why.
    aRecipeForm(['ingredients' => [
        ['name' => 'Ground beef', 'quantity' => '1', 'unit' => 'lb', 'store_section' => 'Meat', 'pantry_basic' => false],
        ['name' => ' ground beef ', 'quantity' => '1', 'unit' => 'lb', 'store_section' => '', 'pantry_basic' => false],
    ]])
        ->call('save')
        ->assertHasErrors('ingredients.1.name')
        ->assertSee('That ingredient is on this recipe twice. Put the whole amount on one row.');

    expect(Recipe::query()->count())->toBe(0);
});

it('allows the same ingredient in two different units', function () {
    // "2 clove" and "1 tbsp" of garlic are two different things to buy, and the
    // grocery list keeps them as two lines (MM-7).
    aRecipeForm(['ingredients' => [
        ['name' => 'Garlic', 'quantity' => '2', 'unit' => 'clove', 'store_section' => 'Produce', 'pantry_basic' => false],
        ['name' => 'Garlic', 'quantity' => '1', 'unit' => 'tbsp', 'store_section' => 'Pantry', 'pantry_basic' => true],
    ]])->call('save')->assertHasNoErrors();

    expect(Recipe::query()->firstWhere('name', 'Beef Bulgogi')->ingredients)->toHaveCount(2);
});

it('refuses an amount bigger than the column holds', function () {
    aRecipeForm(['ingredients.0.quantity' => '1000000'])
        ->call('save')
        ->assertHasErrors('ingredients.0.quantity');
});

it('refuses a unit or a store section too long to read', function (string $field, string $message) {
    aRecipeForm([$field => str_repeat('x', 200)])
        ->call('save')
        ->assertHasErrors($field)
        ->assertSee($message);
})->with([
    ['ingredients.0.unit', 'Keep the unit short'],
    ['ingredients.0.store_section', 'Keep the store section to 60 characters or fewer.'],
]);

it('refuses a prep step with a lead time but no description', function () {
    aRecipeForm(['prepSteps' => [['description' => '', 'lead_time_hours' => '24']]])
        ->call('save')
        ->assertHasErrors('prepSteps.0.description')
        ->assertSee('Say what the prep step is, or remove the row.');
});

it('refuses a lead time that is not a whole number of hours', function (string $value, string $message) {
    aRecipeForm(['prepSteps.0.lead_time_hours' => $value])
        ->call('save')
        ->assertHasErrors('prepSteps.0.lead_time_hours')
        ->assertSee($message);
})->with([
    'empty' => ['', 'Say how many hours before dinner it happens.'],
    'words' => ['overnight', 'Give the lead time as a whole number of hours.'],
    'half an hour' => ['1.5', 'Give the lead time as a whole number of hours.'],
    'negative' => ['-1', 'A lead time cannot be negative.'],
    'a fortnight' => ['400', 'A week ahead is as far as a prep reminder goes.'],
]);

it('refuses a bulk ingredient that no longer exists', function () {
    aRecipeForm(['bulkIngredientIds' => ['999']])
        ->call('save')
        ->assertHasErrors('bulkIngredientIds.0')
        ->assertSee('no longer exists');
});

it('refuses a kid off-ramp longer than a note', function () {
    aRecipeForm(['kidOffRamp' => str_repeat('a', 1001)])
        ->call('save')
        ->assertHasErrors('kidOffRamp')
        ->assertSee('Keep the kid off-ramp to 1000 characters or fewer.');
});

it('refuses a recipe with nothing to buy or check for', function () {
    // The household's decision (MM-5): a dinner that puts nothing on the
    // grocery list is a mistake, not a meal. The blank row a new recipe opens
    // with does not count as one.
    aRecipeForm(['ingredients' => [
        ['name' => '', 'quantity' => '', 'unit' => '', 'store_section' => '', 'pantry_basic' => false],
    ]])
        ->call('save')
        ->assertHasErrors(['ingredients' => 'required'])
        ->assertSee('Add at least one ingredient.')
        ->assertNoRedirect();

    expect(Recipe::query()->count())->toBe(0);
});

it('refuses to save an older recipe with no ingredients until one is added', function () {
    $recipe = Recipe::factory()->create(['name' => 'Chili']);

    Livewire::test(RecipeEditor::class, ['recipe' => $recipe])
        ->set('name', 'Chili con carne')
        ->call('save')
        ->assertHasErrors(['ingredients' => 'required']);

    expect($recipe->fresh()->name)->toBe('Chili');
});

it('takes a recipe made only from what is already in the cupboard', function () {
    aRecipeForm(['ingredients' => [
        ['name' => 'Rice', 'quantity' => '', 'unit' => '', 'store_section' => '', 'pantry_basic' => true],
    ]])->call('save')->assertHasNoErrors();

    expect(Recipe::query()->firstWhere('name', 'Beef Bulgogi')->ingredients->first()->pantry_basic)->toBeTrue();
});

it('says plainly that nothing was saved', function () {
    aRecipeForm(['name' => ''])
        ->call('save')
        ->assertSee('Nothing was saved.')
        ->assertNoRedirect();
});

it('writes nothing at all when one row is wrong', function () {
    $recipe = Recipe::factory()->create([
        'name' => 'Chili',
        'cookable_by' => CookableBy::Me,
        'effort_tier' => EffortTier::Project60,
        'kid_off_ramp' => 'Keep a bowl back.',
    ]);
    $recipe->ingredients()->create(['name' => 'Dried kidney beans', 'quantity' => 400, 'unit' => 'g']);
    $recipe->prepSteps()->create(['description' => 'Soak the beans', 'lead_time_hours' => 24, 'position' => 0]);

    // Everything on the form is new and valid except one amount.
    aRecipeForm(['ingredients.1.quantity' => 'a splash'], recipe: $recipe)
        ->call('save')
        ->assertHasErrors('ingredients.1.quantity');

    $recipe->refresh()->load(['ingredients', 'prepSteps']);

    expect($recipe->name)->toBe('Chili')
        ->and($recipe->cookable_by)->toBe(CookableBy::Me)
        ->and($recipe->effort_tier)->toBe(EffortTier::Project60)
        ->and($recipe->kid_off_ramp)->toBe('Keep a bowl back.')
        ->and($recipe->ingredients->pluck('name')->all())->toBe(['Dried kidney beans'])
        ->and($recipe->prepSteps->pluck('description')->all())->toBe(['Soak the beans']);
});

/*
|--------------------------------------------------------------------------
| How to cook it (MM-50)
|--------------------------------------------------------------------------
*/

it('saves how to cook it as a step per line, and opens with it again', function () {
    aRecipeForm(['cookSteps' => "1. Brown the beef.\n\n2. Add the sauce.\n"])->call('save')->assertHasNoErrors();

    $recipe = Recipe::query()->sole();
    expect($recipe->cook_steps)->toBe(['Brown the beef.', 'Add the sauce.']);

    Livewire::test(RecipeEditor::class, ['recipe' => $recipe])->assertSet('cookSteps', "Brown the beef.\nAdd the sauce.");
    $this->get(route('recipes.edit', $recipe))->assertSee('How to cook it')->assertSee("Brown the beef.\nAdd the sauce.</textarea>", escape: false);
});

it('turns steps into a reminder, and into nothing, as the household edits them', function () {
    $recipe = Recipe::factory()->withIngredients(1)->create(['cook_steps' => ['Brown the beef.', 'Add the sauce.']]);

    Livewire::test(RecipeEditor::class, ['recipe' => $recipe])->set('cookSteps', 'Brown it, then the sauce.')->call('save')->assertHasNoErrors();
    expect($recipe->fresh()->cook_steps)->toBe(['Brown it, then the sauce.']);

    Livewire::test(RecipeEditor::class, ['recipe' => $recipe->fresh()])->set('cookSteps', " \n ")->call('save')->assertHasNoErrors();
    // Nothing written is stored as nothing, never as an empty list.
    $this->assertDatabaseHas('recipes', ['id' => $recipe->id, 'cook_steps' => null]);
});

it('keeps cooking steps and prep steps apart', function () {
    aRecipeForm(['cookSteps' => "Soak it in the sauce.\nFry it."])->call('save')->assertHasNoErrors();

    $recipe = Recipe::query()->sole();

    expect($recipe->prepSteps->pluck('description')->all())->toBe(['Marinate the beef'])
        ->and($recipe->cook_steps)->toBe(['Soak it in the sauce.', 'Fry it.']);
});

it('refuses too many cooking steps, or one too long, and says which', function (string $text, string $says) {
    aRecipeForm(['cookSteps' => $text])->call('save')->assertHasErrors('cookSteps')->assertSee($says);

    expect(Recipe::query()->count())->toBe(0);
})->with([
    'too long' => ["Fry it.\n\n".str_repeat('a', 501), 'Step 2 is longer than 500 characters.'],
    'too many' => [implode("\n", array_fill(0, 41, 'Stir.')), 'That is 41 steps, and a recipe holds 40.'],
]);

/*
|--------------------------------------------------------------------------
| Cards that open and close, and the store section's list (MM-50)
|--------------------------------------------------------------------------
|
| Opening and closing themselves happen in the browser; docs/demos/MM-50.md walks them.
|
*/

/**
 * The editor's folding cards: title => whether the page opens it.
 *
 * @return array<string, bool>
 */
function theEditorCards(string $html): array
{
    preg_match_all('/<details\b([^>]*)>[\s\S]*?data-fold-title>\s*([^<]+?)\s*</', $html, $cards);

    return array_combine($cards[2], array_map(fn (string $tag): bool => str_contains($tag, 'open="open"'), $cards[1]));
}

it('opens a recipe with only its first card open, and says what is in the shut ones', function () {
    $recipe = Recipe::factory()->withPrepStep('Soak the beans')->create(['name' => 'Chili']);
    $recipe->ingredients()->createMany([['name' => 'Ground beef', 'pantry_basic' => false], ['name' => 'Onion', 'pantry_basic' => false]]);

    $html = $this->get(route('recipes.edit', $recipe))->assertOk()
        ->assertSeeInOrder(['No photo yet', 'How to cook it', 'Kid off-ramp', '2: Ground beef, Onion', 'None', 'Soak the beans'])
        ->getContent();

    expect(theEditorCards($html))->toBe([
        'Photo' => false, 'The recipe' => true, 'Ingredients' => false, 'Other bulk packs it splits' => false, 'Upstream prep' => false,
    ]);
});

it('opens the ingredients too for a new recipe, and for one with a guessed amount to check', function () {
    $guessed = Recipe::factory()->withIngredients(1)->toCheck(['amounts'])->create();

    foreach ([route('recipes.new'), route('recipes.edit', $guessed)] as $page) {
        expect(theEditorCards($this->get($page)->assertOk()->getContent())['Ingredients'])->toBeTrue();
    }
});

it('opens the card a refused save has its problem in, and no other', function (array $wrong, string $card) {
    $html = aRecipeForm($wrong)->call('save')->assertHasErrors()->html();

    preg_match_all('/data-fold-title>\s*([^<]+?)\s*<|closest\(\'details\'\)/', $html, $found);
    $opener = array_search("closest('details')", $found[0], true);

    expect(array_keys($found[0], "closest('details')", true))->toHaveCount(1)
        ->and($found[1][$opener - 1])->toBe($card);
})->with([
    'no name' => [['name' => ''], 'The recipe'],
    'a cooking step too long' => [['cookSteps' => str_repeat('a', 501)], 'The recipe'],
    'an amount that is not one' => [['ingredients.0.quantity' => 'lots'], 'Ingredients'],
    'no ingredients' => [['ingredients' => []], 'Ingredients'],
    'a prep step with no words' => [['prepSteps' => [['description' => '', 'lead_time_hours' => '4']]], 'Upstream prep'],
]);

it('offers every store section in use, also in a box that is already filled', function () {
    $recipe = Recipe::factory()->create();
    $recipe->ingredients()->createMany([
        ['name' => 'Beef', 'store_section' => 'Meat', 'pantry_basic' => false],
        ['name' => 'Onion', 'store_section' => 'Produce', 'pantry_basic' => false],
    ]);

    $html = $this->get(route('recipes.edit', $recipe))->assertOk()->getContent();

    // Not a <datalist>: a browser offers only what matches the words already there.
    expect($html)->not->toContain('<datalist')
        ->and(substr_count($html, 'x-data="suggest('))->toBe(2)
        ->and(html_entity_decode($html))->toMatch('/x-data="suggest\(JSON\.parse\(.*Meat.*Produce/')
        ->toContain('Show the list: Store section');
});

/*
|--------------------------------------------------------------------------
| How healthy it is (MM-46)
|--------------------------------------------------------------------------
*/

it('rates a recipe, changes the rating, and sets it back to not rated', function () {
    $recipe = Recipe::factory()->withIngredients(1)->create();

    foreach (['unhealthy', 'healthy', 'medium', ''] as $rating) {
        Livewire::test(RecipeEditor::class, ['recipe' => $recipe->fresh()])
            ->set('healthiness', $rating)
            ->call('save')
            ->assertHasNoErrors();

        expect($recipe->fresh()->healthiness)->toBe(Healthiness::tryFrom($rating));
    }

    // Not rated is stored as nothing at all, never as "medium" or "".
    $this->assertDatabaseHas('recipes', ['id' => $recipe->id, 'healthiness' => null]);
});

it('rates a new recipe, and leaves it not rated when nobody chose', function () {
    aRecipeForm(['name' => 'Chili', 'healthiness' => 'healthy'])->call('save')->assertHasNoErrors();
    aRecipeForm(['name' => 'Tacos'])->assertSet('healthiness', '')->call('save')->assertHasNoErrors();

    expect(Recipe::query()->firstWhere('name', 'Chili')->healthiness)->toBe(Healthiness::Healthy)
        ->and(Recipe::query()->firstWhere('name', 'Tacos')->healthiness)->toBeNull();
});

it('offers the ratings and not rated, with the recipe’s own chosen on the first paint', function (?Healthiness $rating, string $chosen) {
    $html = $this->get(route('recipes.edit', Recipe::factory()->create(['healthiness' => $rating])))->assertOk()->getContent();

    preg_match('/<label for="healthiness"[^>]*>\s*How healthy\s*<\/label>/', $html, $label);
    preg_match('/<select[^>]*id="healthiness"[\s\S]*?<\/select>/', $html, $select);
    preg_match_all('/<option value="([^"]*)"\s*(selected)?\s*>([^<]+)</', $select[0] ?? '', $options);

    expect($label)->not->toBeEmpty()
        ->and(array_combine($options[1], $options[3]))->toBe(['' => 'Not rated yet', 'healthy' => 'Healthy', 'medium' => 'Medium', 'unhealthy' => 'Unhealthy'])
        ->and(array_values(array_filter($options[3], fn (int $i): bool => $options[2][$i] === 'selected', ARRAY_FILTER_USE_KEY)))->toBe([$chosen]);
})->with([
    'rated' => [Healthiness::Unhealthy, 'Unhealthy'],
    'not rated' => [null, 'Not rated yet'],
]);

it('leaves the rating alone when something else is edited', function (?Healthiness $rating) {
    $recipe = Recipe::factory()->withIngredients(1)->create(['healthiness' => $rating]);

    Livewire::test(RecipeEditor::class, ['recipe' => $recipe])
        ->set('name', 'Another name')
        ->set('effortTier', EffortTier::Project60->value)
        ->call('addPrepStep')
        ->set('prepSteps.0.description', 'Soak the beans')
        ->call('save')
        ->assertHasNoErrors();

    expect($recipe->fresh()->name)->toBe('Another name')
        ->and($recipe->fresh()->healthiness)->toBe($rating);
})->with([[Healthiness::Unhealthy], [Healthiness::Medium], [null]]);

it('refuses a rating it does not know, and keeps the one there was', function (string $rating) {
    $recipe = Recipe::factory()->withIngredients(1)->create(['healthiness' => Healthiness::Healthy]);

    Livewire::test(RecipeEditor::class, ['recipe' => $recipe])
        ->set('healthiness', $rating)
        ->call('save')
        ->assertHasErrors('healthiness')
        ->assertSee('Choose healthy, medium, unhealthy, or not rated yet.');

    expect($recipe->fresh()->healthiness)->toBe(Healthiness::Healthy);
})->with(['terrible', 'Healthy', '0']);

/*
|--------------------------------------------------------------------------
| What an edit reaches
|--------------------------------------------------------------------------
*/

it('leaves the grocery list to catch up with an ingredient change itself', function () {
    // Sunday 11 January 2026 is a shopping day, so the next window is Mon-Wed.
    Carbon::setTestNow(Carbon::parse('2026-01-11 08:00:00', 'America/Toronto'));
    theWeekIs();

    $chili = Recipe::factory()->create([
        'name' => 'Chili',
        'cookable_by' => CookableBy::Both,
        'effort_tier' => EffortTier::Workhorse30,
    ]);
    $chili->ingredients()->create(['name' => 'Ground beef', 'quantity' => 1, 'unit' => 'lb', 'store_section' => 'Meat']);

    $plan = aPlannedWindowOf($chili);
    $groceries = new GroceryListBuilder;

    expect($groceries->isStale($plan))->toBeFalse();

    // The household doubles the beef on a recipe that is on the plan.
    Livewire::test(RecipeEditor::class, ['recipe' => $chili])
        ->set('ingredients.0.quantity', '2')
        ->call('save')
        ->assertHasNoErrors();

    // The editor does not touch the stored list: it is shared, and somebody may
    // be holding it in the shop. The list catches up when it is next read
    // through currentFor(), which is the contract MM-7 set for MM-8.
    expect($groceries->isStale($plan->fresh()))->toBeTrue()
        ->and($groceries->listFor($plan->fresh())->lineFor('Ground beef', 'lb')->quantity)->toBe(1.0)
        ->and($groceries->currentFor($plan->fresh())->lineFor('Ground beef', 'lb')->quantity)->toBe(2.0);

    Carbon::setTestNow();
});

it('refuses a name of invisible space, as a recipe file does (MM-29 review)', function () {
    aRecipeForm(['name' => "\u{00A0}"])
        ->call('save')
        ->assertHasErrors(['name' => 'required']);

    aRecipeForm(['ingredients' => [['name' => "\u{3000}", 'quantity' => '1', 'unit' => 'lb', 'store_section' => '', 'pantry_basic' => false]]])
        ->call('save')
        ->assertHasErrors(['ingredients.0.name' => 'required']);

    expect(Recipe::query()->count())->toBe(0);
});
