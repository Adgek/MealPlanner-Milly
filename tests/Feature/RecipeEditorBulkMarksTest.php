<?php

use App\Enums\CookableBy;
use App\Enums\EffortTier;
use App\Livewire\ProjectEditor;
use App\Livewire\RecipeEditor;
use App\Models\BulkIngredient;
use App\Models\KitchenProject;
use App\Models\Recipe;
use App\Settings\HouseholdSettings;
use App\Vault\RecipeRules;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Marking an ingredient row as a bulk pack, in the recipe editor (MM-28).
 *
 * The mark is "this row is a bulk pack named like the row". It is read from the
 * recipe's pack tags and written back to them, so what the pairing (MM-11)
 * reads is what the row shows. The rule itself is BulkMarks, unit-tested; these
 * are the page: a pack made inline, one reused by name, unmarking, the other
 * packs' checkboxes staying apart from the rows, and the refusals.
 */

/**
 * A new recipe with Ground beef and an onion, nothing marked yet.
 */
function anEditorWithGroundBeef(string $name = 'Beef Bulgogi'): Testable
{
    return Livewire::test(RecipeEditor::class)
        ->set('name', $name)
        ->set('cookableBy', CookableBy::Both->value)
        ->set('effortTier', EffortTier::Workhorse30->value)
        ->set('ingredients', [
            ['name' => 'Ground beef', 'quantity' => '1', 'unit' => 'lb', 'store_section' => 'Meat', 'pantry_basic' => false],
            ['name' => 'Onion', 'quantity' => '1', 'unit' => 'count', 'store_section' => 'Produce', 'pantry_basic' => false],
        ]);
}

/**
 * @return array<int, string>
 */
function packsOf(string $recipe): array
{
    return Recipe::query()->firstWhere('name', $recipe)->bulkIngredients->pluck('name')->sort()->values()->all();
}

it('makes a pack from a marked row, with the Settings default for its fridge life', function () {
    expect(BulkIngredient::query()->count())->toBe(0);

    anEditorWithGroundBeef()
        ->set('ingredients.0.bulk_pack', true)
        ->assertSet('ingredients.0.fridge_life_days', '')
        ->assertSee('Makes a new bulk pack, Ground beef, when you save.')
        ->call('save')
        ->assertHasNoErrors();

    $pack = BulkIngredient::query()->sole();

    expect($pack->name)->toBe('Ground beef')
        ->and($pack->fridge_life_days)->toBeNull()
        ->and(packsOf('Beef Bulgogi'))->toBe(['Ground beef']);

    // The vault says so, and so does the bulk ingredients page.
    $this->get(route('recipes'))->assertSee('Splits a bulk pack: Ground beef');
    $this->get(route('recipes.bulk-ingredients'))->assertSee('Ground beef');
});

it('makes the pack with the fridge life typed on the row', function () {
    anEditorWithGroundBeef()
        ->set('ingredients.0.bulk_pack', true)
        ->set('ingredients.0.fridge_life_days', '3')
        ->call('save')
        ->assertHasNoErrors();

    expect(BulkIngredient::query()->sole()->fridge_life_days)->toBe(3);
});

it('reuses the pack already kept under that name, ignoring case, and shows its fridge life', function () {
    $beef = BulkIngredient::factory()->create(['name' => 'Ground beef', 'fridge_life_days' => 2]);

    anEditorWithGroundBeef()
        ->set('ingredients.0.name', 'ground BEEF')
        ->set('ingredients.0.bulk_pack', true)
        ->assertSet('ingredients.0.fridge_life_days', '2')
        ->assertSee('The Ground beef pack')
        ->call('save')
        ->assertHasNoErrors();

    expect(BulkIngredient::query()->count())->toBe(1)
        ->and(Recipe::query()->firstWhere('name', 'Beef Bulgogi')->bulkIngredients->modelKeys())->toBe([$beef->id])
        // Left alone: nobody changed the box.
        ->and($beef->fresh()->fridge_life_days)->toBe(2);
});

it('changes a kept pack\'s fridge life from the row, for every recipe that splits it', function () {
    $beef = BulkIngredient::factory()->create(['name' => 'Ground beef', 'fridge_life_days' => 2]);

    anEditorWithGroundBeef()
        ->set('ingredients.0.bulk_pack', true)
        ->set('ingredients.0.fridge_life_days', '')
        ->call('save')
        ->assertHasNoErrors();

    expect($beef->fresh()->fridge_life_days)->toBeNull();
});

it('does not undo a fridge life changed elsewhere while the recipe was open', function () {
    $beef = BulkIngredient::factory()->create(['name' => 'Ground beef', 'fridge_life_days' => 2]);

    $page = anEditorWithGroundBeef()->set('ingredients.0.bulk_pack', true);

    // The bulk ingredients page, in another tab.
    $beef->update(['fridge_life_days' => 4]);

    $page->call('save')->assertHasNoErrors();

    expect($beef->fresh()->fridge_life_days)->toBe(4);
});

it('has two recipes that mark Ground beef share one pack', function () {
    anEditorWithGroundBeef('Beef Bulgogi')->set('ingredients.0.bulk_pack', true)->call('save')->assertHasNoErrors();
    anEditorWithGroundBeef('White Boy Tacos')->set('ingredients.0.bulk_pack', true)->call('save')->assertHasNoErrors();

    expect(BulkIngredient::query()->count())->toBe(1)
        ->and(DB::table('bulk_ingredient_recipe')->count())->toBe(2);
});

it('opens a recipe with the row its pack is named like marked', function () {
    $beef = BulkIngredient::factory()->create(['name' => 'Ground beef', 'fridge_life_days' => 2]);
    $tortillas = BulkIngredient::factory()->create(['name' => 'Tortillas']);
    $recipe = Recipe::factory()->create(['name' => 'White Boy Tacos']);
    $recipe->ingredients()->createMany([
        ['name' => 'Ground beef', 'quantity' => 1, 'unit' => 'lb', 'pantry_basic' => false],
        ['name' => 'Corn tortillas', 'quantity' => 8, 'unit' => 'count', 'pantry_basic' => false],
    ]);
    $recipe->bulkIngredients()->attach([$beef->id, $tortillas->id]);

    Livewire::test(RecipeEditor::class, ['recipe' => $recipe])
        ->assertSet('ingredients.0.bulk_pack', true)
        ->assertSet('ingredients.0.fridge_life_days', '2')
        ->assertSet('ingredients.1.bulk_pack', false)
        // No row is called Tortillas, so the pack stays a tick of its own.
        ->assertSet('bulkIngredientIds', [$tortillas->id])
        ->call('save')
        ->assertHasNoErrors();

    expect(packsOf('White Boy Tacos'))->toBe(['Ground beef', 'Tortillas']);
});

it('takes the pack off the recipe when its last row is unmarked, and keeps the pack', function () {
    $beef = BulkIngredient::factory()->create(['name' => 'Ground beef']);
    $recipe = Recipe::factory()->create(['name' => 'Chili']);
    $recipe->ingredients()->createMany([
        ['name' => 'Ground beef', 'quantity' => 1, 'unit' => 'lb', 'pantry_basic' => false],
        ['name' => 'Ground beef', 'quantity' => 1, 'unit' => 'packet', 'pantry_basic' => false],
    ]);
    $recipe->bulkIngredients()->attach($beef);

    Livewire::test(RecipeEditor::class, ['recipe' => $recipe])
        ->assertSet('ingredients.1.bulk_pack', true)
        // Two rows of one name are one pack: unmarking one unmarks both.
        ->set('ingredients.0.bulk_pack', false)
        ->assertSet('ingredients.1.bulk_pack', false)
        ->call('save')
        ->assertHasNoErrors();

    expect($recipe->fresh()->bulkIngredients)->toHaveCount(0)
        ->and(BulkIngredient::query()->whereKey($beef->id)->exists())->toBeTrue();
});

it('moves the pack to the new name when a marked row is renamed', function () {
    BulkIngredient::factory()->create(['name' => 'Ground beef']);

    anEditorWithGroundBeef()
        ->set('ingredients.0.bulk_pack', true)
        ->set('ingredients.0.name', 'Ground pork')
        ->call('save')
        ->assertHasNoErrors();

    expect(packsOf('Beef Bulgogi'))->toBe(['Ground pork'])
        ->and(BulkIngredient::query()->orderBy('name')->pluck('name')->all())->toBe(['Ground beef', 'Ground pork']);
});

it('marks the row when a ticked pack is named like it, so the two can never disagree', function () {
    $beef = BulkIngredient::factory()->create(['name' => 'Ground beef']);
    $rice = BulkIngredient::factory()->create(['name' => 'Rice']);

    anEditorWithGroundBeef()
        ->set('bulkIngredientIds', [(string) $beef->id, (string) $rice->id])
        ->assertSet('ingredients.0.bulk_pack', true)
        ->assertSet('bulkIngredientIds', [$rice->id])
        ->call('save')
        ->assertHasNoErrors();

    expect(packsOf('Beef Bulgogi'))->toBe(['Ground beef', 'Rice']);
});

it('offers only the packs no row is named like as checkboxes', function () {
    BulkIngredient::factory()->create(['name' => 'Ground beef']);
    BulkIngredient::factory()->create(['name' => 'Tortillas']);

    anEditorWithGroundBeef()
        ->assertSeeHtml('id="bulk-ingredient-'.BulkIngredient::query()->firstWhere('name', 'Tortillas')->id.'"')
        ->assertDontSeeHtml('id="bulk-ingredient-'.BulkIngredient::query()->firstWhere('name', 'Ground beef')->id.'"');
});

/*
|--------------------------------------------------------------------------
| Refusals: nothing is written
|--------------------------------------------------------------------------
*/

it('refuses a marked row with no name', function () {
    anEditorWithGroundBeef()
        ->set('ingredients.1', ['name' => '', 'quantity' => '', 'unit' => '', 'store_section' => '', 'pantry_basic' => false, 'bulk_pack' => true])
        ->call('save')
        ->assertHasErrors('ingredients.1.name')
        ->assertSee('Name the ingredient: a bulk pack is named after its row.');

    expect(Recipe::query()->count())->toBe(0)
        ->and(BulkIngredient::query()->count())->toBe(0);
});

it('refuses a fridge life that is not one', function (string $days, string $message) {
    anEditorWithGroundBeef()
        ->set('ingredients.0.bulk_pack', true)
        ->set('ingredients.0.fridge_life_days', $days)
        ->call('save')
        ->assertHasErrors('ingredients.0.fridge_life_days')
        ->assertSee($message);

    expect(Recipe::query()->count())->toBe(0)
        ->and(BulkIngredient::query()->count())->toBe(0);
})->with([
    'zero' => ['0', 'A raw split has to keep for at least a day.'],
    'a fortnight and a day' => ['15', 'Two weeks in the fridge is not a raw split. Use 14 days or fewer.'],
    'half a day' => ['1.5', 'Give the fridge life as a whole number of days, or leave it empty.'],
    'words' => ['two', 'Give the fridge life as a whole number of days, or leave it empty.'],
]);

it('ignores a fridge life on a row that is not marked', function () {
    anEditorWithGroundBeef()
        ->set('ingredients.0.fridge_life_days', 'two')
        ->call('save')
        ->assertHasNoErrors();

    expect(BulkIngredient::query()->count())->toBe(0);
});

it('refuses a new pack past the most the household keeps', function () {
    BulkIngredient::factory()->count(RecipeRules::BULK_PACKS_MAX)->create();

    anEditorWithGroundBeef()
        ->set('ingredients.0.bulk_pack', true)
        ->call('save')
        ->assertHasErrors('ingredients.0.bulk_pack')
        ->assertSee('already keeps 60 bulk packs');

    expect(Recipe::query()->count())->toBe(0)
        ->and(BulkIngredient::query()->count())->toBe(RecipeRules::BULK_PACKS_MAX);
});

it('still reuses a kept pack when the household is at the most', function () {
    BulkIngredient::factory()->count(RecipeRules::BULK_PACKS_MAX - 1)->create();
    BulkIngredient::factory()->create(['name' => 'Ground beef']);

    anEditorWithGroundBeef()->set('ingredients.0.bulk_pack', true)->call('save')->assertHasNoErrors();

    expect(packsOf('Beef Bulgogi'))->toBe(['Ground beef']);
});

it('says how long the Settings default is, beside an empty fridge life', function () {
    HouseholdSettings::set(HouseholdSettings::KEY_RAW_SPLIT_FRIDGE_LIFE_DAYS, 3);

    anEditorWithGroundBeef()
        ->set('ingredients.0.bulk_pack', true)
        ->assertSee('Leave it empty for the Settings default, 3 days.');
});

it('offers no bulk mark on a kitchen project', function () {
    $project = KitchenProject::factory()->create();

    Livewire::test(ProjectEditor::class, ['project' => $project])
        ->assertDontSee('Bulk pack');
});
