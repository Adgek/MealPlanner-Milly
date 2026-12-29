<?php

use App\Enums\CookableBy;
use App\Enums\EffortTier;
use App\Enums\Healthiness;
use App\Livewire\RecipeEditor;
use App\Livewire\Recipes;
use App\Livewire\RecipeUpload;
use App\Models\BulkIngredient;
use App\Models\Ingredient;
use App\Models\MealHistoryEntry;
use App\Models\PlanNight;
use App\Models\Recipe;
use App\Models\RecipePrepStep;
use App\Planning\MealPool;
use App\Vault\RecipeFile\RecipeFileFormat;
use App\Vault\RecipeRules;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The "Upload recipe" button on /recipes (MM-29): the way the household's own
 * recipes come in, as files their recipe agent writes (MM-32).
 *
 * The rules of the file itself are unit-tested (RecipeFileReaderTest); these
 * cover what the page does with one: the committed example arrives with every
 * field, a broken file is refused with every problem named and nothing
 * written, a name already in the vault asks (replace, or save under another
 * name — the household's call), and a file that leaves something to the
 * household opens in the editor and stays out of the picker until saved there.
 */

function exampleFile(string $name = 'recipe.json'): string
{
    return (string) file_get_contents(base_path('docs/examples/'.$name));
}

/**
 * @param  callable(array<string, mixed>): array<string, mixed>  $change
 */
function exampleWith(callable $change, string $name = 'recipe.json'): string
{
    return json_encode($change(json_decode(exampleFile($name), true)));
}

function uploading(string $json, string $filename = 'recipe.json'): Testable
{
    return Livewire::test(RecipeUpload::class)
        ->set('file', UploadedFile::fake()->createWithContent($filename, $json))
        ->call('uploadRecipe');
}

/**
 * How many rows each table a recipe file writes to holds.
 *
 * @return array<string, int>
 */
function vaultCounts(): array
{
    return [
        'recipes' => Recipe::query()->count(),
        'ingredients' => Ingredient::query()->count(),
        'prep steps' => RecipePrepStep::query()->count(),
        'packs' => BulkIngredient::query()->count(),
        'tags' => DB::table('bulk_ingredient_recipe')->count(),
    ];
}

/*
|--------------------------------------------------------------------------
| The page
|--------------------------------------------------------------------------
*/

it('offers an upload on the recipes page, and links the format', function () {
    $this->get(route('recipes'))
        ->assertOk()
        ->assertSeeLivewire(RecipeUpload::class)
        ->assertSee('Upload recipe')
        ->assertSee('recipe-file-format.md');
});

/*
|--------------------------------------------------------------------------
| A good file
|--------------------------------------------------------------------------
*/

it('saves the committed example with every field filled', function () {
    uploading(exampleFile())
        ->assertHasNoErrors()
        ->assertRedirect(route('recipes'));

    $recipe = Recipe::query()->where('name', 'Chicken Fajitas')->firstOrFail();

    expect($recipe->cookable_by)->toBe(CookableBy::Both)
        ->and($recipe->effort_tier)->toBe(EffortTier::Workhorse30)
        ->and($recipe->kid_off_ramp)->toStartWith('Take some chicken out')
        ->and($recipe->source)->toBe('https://www.example.com/recipes/chicken-fajitas')
        ->and($recipe->to_check)->toBeNull()
        ->and($recipe->isRetired())->toBeFalse()
        ->and($recipe->bulkIngredients->pluck('name')->all())->toBe(['Chicken thighs'])
        ->and($recipe->prepSteps->map->only(['description', 'lead_time_hours', 'position'])->all())->toBe([
            ['description' => 'Marinate the chicken in lime, oil and spices', 'lead_time_hours' => 4, 'position' => 0],
        ]);

    $rows = $recipe->ingredients()->orderBy('id')->get();

    expect($rows)->toHaveCount(10)
        ->and($rows[0]->only(['name', 'quantity', 'unit', 'store_section', 'pantry_basic', 'quantity_guessed']))->toBe([
            'name' => 'Chicken thighs', 'quantity' => 1.5, 'unit' => 'lb', 'store_section' => 'Meat', 'pantry_basic' => false, 'quantity_guessed' => false,
        ])
        ->and($rows[6]->only(['name', 'pantry_basic']))->toBe(['name' => 'Chili powder', 'pantry_basic' => true])
        ->and($rows[9]->only(['name', 'quantity', 'unit', 'store_section']))->toBe([
            'name' => 'Salt', 'quantity' => null, 'unit' => null, 'store_section' => null,
        ]);

    expect(session('status'))->toBe('Chicken Fajitas is saved from the file. New bulk pack: Chicken thighs, keeping as long as Settings says until you give it its own fridge life.');

    // Nothing to check, so the picker can choose it straight away.
    expect(collect(MealPool::fromVault()->recipes())->pluck('id')->all())->toContain($recipe->id);
});

it('shows the new recipe on the list after the upload', function () {
    uploading(exampleFile());

    Livewire::test(Recipes::class)
        ->assertSee('Chicken Fajitas')
        ->assertSee('Chicken Fajitas is saved from the file.');
});

it('matches bulk packs and store sections to the ones already kept, ignoring case', function () {
    // The file marks its "Ground beef" row (MM-28).
    $beef = BulkIngredient::factory()->create(['name' => 'ground BEEF', 'fridge_life_days' => 2]);
    Recipe::factory()->create()->ingredients()->create(['name' => 'Carrots', 'store_section' => 'Produce', 'pantry_basic' => false]);

    uploading(exampleFile('recipe-from-a-video.json'));

    $recipe = Recipe::query()->where('name', 'Smash Burgers')->firstOrFail();

    expect(BulkIngredient::query()->count())->toBe(1)
        ->and($recipe->bulkIngredients->modelKeys())->toBe([$beef->id])
        // The file says "produce"; the list already has "Produce".
        ->and($recipe->ingredients()->where('name', 'Onion')->value('store_section'))->toBe('Produce');
});

/*
|--------------------------------------------------------------------------
| What the agent cannot know
|--------------------------------------------------------------------------
*/

it('saves a file that leaves fields to the household, and opens it in the editor to check', function () {
    $component = uploading(exampleFile('recipe-from-a-video.json'))->assertHasNoErrors();

    $recipe = Recipe::query()->where('name', 'Smash Burgers')->firstOrFail();
    $component->assertRedirect(route('recipes.edit', $recipe));

    expect($recipe->to_check)->toBe(['cookable_by', 'kid_off_ramp', 'amounts'])
        // The editor's starting value, flagged, rather than a guess.
        ->and($recipe->cookable_by)->toBe(CookableBy::Both)
        ->and($recipe->effort_tier)->toBe(EffortTier::Chaos15)
        ->and($recipe->kid_off_ramp)->toBeNull()
        ->and($recipe->source)->toBe('YouTube: https://www.youtube.com/watch?v=EXAMPLE')
        ->and($recipe->ingredients()->where('quantity_guessed', true)->pluck('name')->sort()->values()->all())
        ->toBe(['Ground beef', 'Mustard']);

    expect(session('status'))->toContain('Check what is marked below and save it: until then the picker leaves it out.');
});

it('keeps a recipe with something to check out of the picker, until it is saved in the editor', function () {
    uploading(exampleFile('recipe-from-a-video.json'));
    $recipe = Recipe::query()->where('name', 'Smash Burgers')->firstOrFail();

    expect(collect(MealPool::fromVault()->recipes())->pluck('id')->all())->not->toContain($recipe->id);

    Livewire::test(RecipeEditor::class, ['recipe' => $recipe])
        ->set('cookableBy', CookableBy::Partner->value)
        ->set('kidOffRamp', 'Plain patty in a bun.')
        ->call('save')
        ->assertHasNoErrors();

    $recipe->refresh();

    expect($recipe->to_check)->toBeNull()
        ->and($recipe->source)->toBe('YouTube: https://www.youtube.com/watch?v=EXAMPLE')
        ->and($recipe->ingredients()->where('quantity_guessed', true)->count())->toBe(0)
        ->and(collect(MealPool::fromVault()->recipes())->pluck('id')->all())->toContain($recipe->id);
});

it('marks in the editor what the household still has to check', function () {
    uploading(exampleFile('recipe-from-a-video.json'));
    $recipe = Recipe::query()->where('name', 'Smash Burgers')->firstOrFail();

    Livewire::test(RecipeEditor::class, ['recipe' => $recipe])
        ->assertSet('toCheck', ['cookable_by', 'kid_off_ramp', 'amounts'])
        // The upload's own sentence arrives with the household.
        ->assertSee('Smash Burgers is saved from the file.')
        ->assertSee('The recipe file left these for you')
        ->assertSee('Who can cook it — the file could not know this.')
        ->assertSee('Kid off-ramp — the file could not know this.')
        ->assertSee('Amount guessed — check it.')
        ->assertSee('YouTube: https://www.youtube.com/watch?v=EXAMPLE');
});

it('marks a recipe with something to check on the list', function () {
    uploading(exampleFile('recipe-from-a-video.json'));

    Livewire::test(Recipes::class)
        ->assertSeeInOrder(['To check', ': who can cook it, the kid off-ramp and the guessed amounts. Not planned until you save it.']);
});

/*
|--------------------------------------------------------------------------
| A broken file
|--------------------------------------------------------------------------
*/

it('refuses a broken file, names every problem, and writes nothing', function () {
    $before = vaultCounts();

    uploading(exampleWith(function ($file) {
        $file['effort_tier'] = '45_min';
        $file['ingredients'][3]['unit'] = 'handful';

        return $file;
    }))
        ->assertNoRedirect()
        ->assertSee('Chicken Fajitas was not saved. The file has 2 problems:')
        ->assertSee('effort_tier: "45_min" is not an effort tier.')
        ->assertSee('ingredients[3].unit (Lime): "handful" is not a unit.');

    expect(vaultCounts())->toBe($before);
});

it('refuses a recipe with no ingredients, naming the recipe and the field', function () {
    $before = vaultCounts();

    uploading(exampleWith(fn ($file) => [...$file, 'ingredients' => []]))
        ->assertSee('Chicken Fajitas was not saved. The file has 1 problem:')
        ->assertSee('ingredients: the recipe has none.');

    expect(vaultCounts())->toBe($before);
});

it('refuses a file that is not JSON', function () {
    uploading("name: Chili\n", 'chili.yaml')
        ->assertSee('Nothing was saved. The file has 1 problem:')
        ->assertSee('The file is not JSON');

    expect(Recipe::query()->count())->toBe(0);
});

it('asks for a file before uploading', function () {
    Livewire::test(RecipeUpload::class)
        ->call('uploadRecipe')
        ->assertHasErrors(['file' => 'required']);
});

it('refuses a new pack past the most the household can keep, and writes nothing', function () {
    BulkIngredient::factory()->count(RecipeRules::BULK_PACKS_MAX)->create();
    $before = vaultCounts();

    uploading(exampleFile())
        ->assertSee('ingredients[0].bulk_pack (Chicken thighs): "Chicken thighs" would be a new pack, and the household already keeps 60');

    expect(vaultCounts())->toBe($before);

    uploading(exampleWith(function ($f) {
        $f['ingredients'][0]['bulk_pack'] = false;

        return [...$f, 'bulk_packs' => ['Chicken thighs']];
    }))->assertSee('bulk_packs[0]: "Chicken thighs" would be a new pack, and the household already keeps 60');

    expect(vaultCounts())->toBe($before);
});

/*
|--------------------------------------------------------------------------
| A bulk mark on a row (MM-28)
|--------------------------------------------------------------------------
*/

it('makes a pack from a row marked bulk, which the editor then shows marked', function () {
    uploading(exampleFile())->assertHasNoErrors();

    $recipe = Recipe::query()->where('name', 'Chicken Fajitas')->firstOrFail();
    $pack = BulkIngredient::query()->sole();

    expect($pack->name)->toBe('Chicken thighs')
        ->and($pack->fridge_life_days)->toBeNull()
        ->and($recipe->bulkIngredients->modelKeys())->toBe([$pack->id]);

    // The same mark, in the editor: the row, not a tick.
    Livewire::test(RecipeEditor::class, ['recipe' => $recipe])
        ->assertSet('ingredients.0.name', 'Chicken thighs')
        ->assertSet('ingredients.0.bulk_pack', true)
        ->assertSet('bulkIngredientIds', []);
});

it('still takes the packs a file lists in bulk_packs, together with its marked rows', function () {
    $beef = BulkIngredient::factory()->create(['name' => 'Ground beef']);

    uploading(exampleWith(fn ($f) => [...$f, 'bulk_packs' => ['ground beef', 'chicken THIGHS']]))->assertHasNoErrors();

    $recipe = Recipe::query()->where('name', 'Chicken Fajitas')->firstOrFail();

    // "chicken THIGHS" in the list and the marked row are one new pack, spelled
    // as the list spells it; "ground beef" is the pack already kept.
    expect(BulkIngredient::query()->count())->toBe(2)
        ->and($recipe->bulkIngredients->pluck('name')->sort()->values()->all())->toBe(['Ground beef', 'chicken THIGHS'])
        ->and($recipe->bulkIngredients->modelKeys())->toContain($beef->id);
});

it('shares one pack between a file and a recipe typed in the editor', function () {
    Livewire::test(RecipeEditor::class)
        ->set('name', 'Chicken Shawarma')
        ->set('ingredients', [['name' => 'Chicken thighs', 'quantity' => '2', 'unit' => 'lb', 'store_section' => 'Meat', 'pantry_basic' => false]])
        ->set('ingredients.0.bulk_pack', true)
        ->call('save')
        ->assertHasNoErrors();

    uploading(exampleFile())->assertHasNoErrors();

    expect(BulkIngredient::query()->count())->toBe(1)
        ->and(DB::table('bulk_ingredient_recipe')->count())->toBe(2);
});

/*
|--------------------------------------------------------------------------
| A name already in the vault
|--------------------------------------------------------------------------
*/

it('asks before replacing a recipe with the same name, and writes nothing until answered', function () {
    $existing = Recipe::factory()->create(['name' => 'chicken fajitas']);
    $before = vaultCounts();

    uploading(exampleFile())
        ->assertSet('duplicateId', $existing->id)
        ->assertSee('chicken fajitas is already in the vault.')
        ->assertSee('Replace it with this file')
        ->assertSee('Save as a different recipe');

    expect(vaultCounts())->toBe($before);
});

it('replaces the recipe in place, keeping its history, its nights and its name', function () {
    $existing = Recipe::factory()->retired()->create([
        'name' => 'chicken fajitas',
        'cookable_by' => CookableBy::Me,
        'effort_tier' => EffortTier::Project60,
        'kid_off_ramp' => 'Plain tortilla.',
    ]);
    $existing->ingredients()->create(['name' => 'Old thing', 'pantry_basic' => false]);
    MealHistoryEntry::factory()->create(['recipe_id' => $existing->id]);
    $night = PlanNight::factory()->withRecipe($existing)->create();

    uploading(exampleFile())
        ->call('replace')
        ->assertRedirect(route('recipes'));

    $existing->refresh();

    expect(Recipe::query()->count())->toBe(1)
        ->and($existing->name)->toBe('chicken fajitas')
        ->and($existing->cookable_by)->toBe(CookableBy::Both)
        ->and($existing->effort_tier)->toBe(EffortTier::Workhorse30)
        ->and($existing->ingredients()->pluck('name')->all())->not->toContain('Old thing')
        ->and($existing->ingredients()->count())->toBe(10)
        ->and($existing->isRetired())->toBeTrue()
        ->and(MealHistoryEntry::query()->where('recipe_id', $existing->id)->count())->toBe(1)
        ->and($night->fresh()->recipe_id)->toBe($existing->id);

    expect(session('status'))->toStartWith('chicken fajitas is replaced from the file. Its cooking history and the nights it is planned on are unchanged. It is still out of the vault');
});

it('keeps the household\'s own answers when a replacing file leaves them open', function () {
    $existing = Recipe::factory()->create([
        'name' => 'Smash Burgers',
        'cookable_by' => CookableBy::Partner,
        'effort_tier' => EffortTier::Chaos15,
        'kid_off_ramp' => 'Plain patty.',
    ]);

    uploading(exampleFile('recipe-from-a-video.json'))->call('replace');

    $existing->refresh();

    // Who cooks it and the off-ramp were answered; only the guessed amounts are left.
    expect($existing->cookable_by)->toBe(CookableBy::Partner)
        ->and($existing->kid_off_ramp)->toBe('Plain patty.')
        ->and($existing->to_check)->toBe(['amounts']);
});

it('keeps the steps the household wrote when a replacing file has none', function (callable $change) {
    $existing = Recipe::factory()->create(['name' => 'Chicken Fajitas', 'cook_steps' => ['Ours: fry it all.', 'Eat.']]);

    uploading(exampleWith($change))
        ->assertSee('the recipe keeps its own steps')
        ->call('replace')
        ->assertRedirect(route('recipes'));

    expect($existing->fresh()->cook_steps)->toBe(['Ours: fry it all.', 'Eat.'])
        ->and($existing->fresh()->ingredients()->count())->toBe(10)
        ->and(session('status'))->toContain('Kept your answer for how to cook it.');
})->with([
    'left out' => [function ($f) {
        unset($f['cook_steps']);

        return $f;
    }],
    'an empty list' => [fn ($f) => [...$f, 'cook_steps' => []]],
]);

it('replaces the steps when the file has some', function () {
    $existing = Recipe::factory()->create(['name' => 'Chicken Fajitas', 'cook_steps' => ['Ours: fry it all.', 'Eat.']]);

    uploading(exampleWith(fn ($f) => [...$f, 'cook_steps' => ['Fry it, slice it, wrap it.']]))->call('replace');

    expect($existing->fresh()->cook_steps)->toBe(['Fry it, slice it, wrap it.'])
        ->and(session('status'))->not->toContain('how to cook it');
});

it('saves a new recipe from a file with no steps, and stores none', function () {
    uploading(exampleWith(function ($f) {
        unset($f['cook_steps']);

        return $f;
    }))->assertRedirect(route('recipes'));

    $this->assertDatabaseHas('recipes', ['name' => 'Chicken Fajitas', 'cook_steps' => null]);
});

/*
|--------------------------------------------------------------------------
| A health rating (MM-47)
|--------------------------------------------------------------------------
*/

it('saves the rating in the file, and the recipe and its row show it', function (string $value, string $words) {
    uploading(exampleWith(fn ($f) => [...$f, 'healthiness' => $value]))
        ->assertHasNoErrors()
        ->assertRedirect(route('recipes'));

    $recipe = Recipe::query()->where('name', 'Chicken Fajitas')->firstOrFail();

    expect($recipe->healthiness)->toBe(Healthiness::from($value));

    $this->get(route('recipes.show', $recipe))->assertOk()->assertSeeInOrder(['Health rating:', $words]);
    Livewire::test(Recipes::class)->assertSeeInOrder(['Chicken Fajitas', $words]);
})->with([['healthy', 'Healthy'], ['medium', 'Medium'], ['unhealthy', 'Unhealthy']]);

it('takes a file with no rating, and leaves the recipe not rated rather than medium', function (callable $change) {
    uploading(exampleWith($change))->assertHasNoErrors()->assertRedirect(route('recipes'));

    $this->assertDatabaseHas('recipes', ['name' => 'Chicken Fajitas', 'healthiness' => null]);
    $this->get(route('recipes.show', Recipe::query()->sole()))->assertSee('Not rated yet');
})->with('a file with no rating');

dataset('a file with no rating', [
    'left out' => [function ($f) {
        unset($f['healthiness']);

        return $f;
    }],
    'null' => [fn ($f) => [...$f, 'healthiness' => null]],
]);

it('refuses a rating that is not one, naming the field and the three it can be, and writes nothing', function () {
    $before = vaultCounts();

    uploading(exampleWith(fn ($f) => [...$f, 'healthiness' => 'very healthy']))
        ->assertNoRedirect()
        ->assertSee('Chicken Fajitas was not saved. The file has 1 problem:')
        ->assertSee('healthiness: "very healthy" is not a health rating. Use "healthy", "medium" or "unhealthy".');

    expect(vaultCounts())->toBe($before);
});

it('does not hold a recipe back for its rating: it can be planned, and changed in the editor', function () {
    uploading(exampleWith(fn ($f) => [...$f, 'healthiness' => 'unhealthy']));

    $recipe = Recipe::query()->sole();

    expect($recipe->to_check)->toBeNull()
        ->and(collect(MealPool::fromVault()->recipes())->pluck('id')->all())->toContain($recipe->id);

    Livewire::test(RecipeEditor::class, ['recipe' => $recipe])
        ->assertSet('healthiness', 'unhealthy')
        ->set('healthiness', 'medium')
        ->call('save')
        ->assertHasNoErrors();

    expect($recipe->fresh()->healthiness)->toBe(Healthiness::Medium);
});

it('keeps a rating the recipe already has when a file replaces it, and says so', function () {
    $existing = Recipe::factory()->create(['name' => 'Chicken Fajitas', 'healthiness' => Healthiness::Unhealthy]);

    uploading(exampleWith(fn ($f) => [...$f, 'healthiness' => 'healthy']))
        ->assertSee('A health rating the recipe already has stays.')
        ->call('replace')
        ->assertRedirect(route('recipes'));

    expect($existing->fresh()->ingredients()->count())->toBe(10)
        ->and($existing->fresh()->healthiness)->toBe(Healthiness::Unhealthy)
        ->and(session('status'))->toContain('Kept your answer for how healthy it is.');
});

it('says nothing about the rating when the file agrees with it', function () {
    Recipe::factory()->create(['name' => 'Chicken Fajitas', 'healthiness' => Healthiness::Healthy]);

    uploading(exampleWith(fn ($f) => [...$f, 'healthiness' => 'healthy']))->call('replace');

    expect(session('status'))->not->toContain('how healthy it is');
});

it('gives a recipe nobody has rated the file\'s rating when it replaces it', function () {
    $existing = Recipe::factory()->create(['name' => 'Chicken Fajitas', 'healthiness' => null]);

    uploading(exampleWith(fn ($f) => [...$f, 'healthiness' => 'unhealthy']))->call('replace');

    expect($existing->fresh()->healthiness)->toBe(Healthiness::Unhealthy)
        ->and(session('status'))->not->toContain('how healthy it is');
});

it('never clears or invents a rating when a replacing file has none', function (callable $change, ?Healthiness $rating) {
    $existing = Recipe::factory()->create(['name' => 'Chicken Fajitas', 'healthiness' => $rating]);

    uploading(exampleWith($change))->call('replace')->assertRedirect(route('recipes'));

    expect($existing->fresh()->ingredients()->count())->toBe(10)
        ->and($existing->fresh()->healthiness)->toBe($rating);
})->with('a file with no rating')->with(['rated' => [Healthiness::Unhealthy], 'not rated' => [null]]);

it('keeps the file\'s rating when it is saved under another name', function () {
    Recipe::factory()->create(['name' => 'Chicken Fajitas', 'healthiness' => Healthiness::Healthy]);

    uploading(exampleWith(fn ($f) => [...$f, 'healthiness' => 'unhealthy']))
        ->set('newName', 'Sheet-pan Fajitas')
        ->call('saveAsNew');

    expect(Recipe::query()->where('name', 'Sheet-pan Fajitas')->sole()->healthiness)->toBe(Healthiness::Unhealthy);
});

it('saves a different recipe under another name', function () {
    $existing = Recipe::factory()->create(['name' => 'Chicken Fajitas']);

    uploading(exampleFile())
        ->set('newName', 'Sheet-pan Fajitas')
        ->call('saveAsNew')
        ->assertRedirect(route('recipes'));

    expect(Recipe::query()->pluck('name')->sort()->values()->all())->toBe(['Chicken Fajitas', 'Sheet-pan Fajitas'])
        ->and($existing->fresh()->ingredients()->count())->toBe(0)
        ->and(Recipe::query()->where('name', 'Sheet-pan Fajitas')->firstOrFail()->ingredients()->count())->toBe(10);
});

it('refuses another name that is blank, too long, or also taken', function () {
    Recipe::factory()->create(['name' => 'Chicken Fajitas']);
    Recipe::factory()->create(['name' => 'Fajitas']);
    $before = vaultCounts();

    $upload = uploading(exampleFile());

    $upload->set('newName', ' ')->call('saveAsNew')->assertHasErrors(['newName' => 'required']);
    $upload->set('newName', str_repeat('a', RecipeRules::NAME_MAX + 1))->call('saveAsNew')->assertHasErrors(['newName' => 'max']);
    $upload->set('newName', 'fajitas')->call('saveAsNew')->assertHasErrors(['newName' => 'unique']);

    expect(vaultCounts())->toBe($before);
});

it('leaves everything as it was when the household cancels', function () {
    Recipe::factory()->create(['name' => 'Chicken Fajitas']);
    $before = vaultCounts();

    uploading(exampleFile())
        ->call('cancel')
        ->assertSet('duplicateId', null)
        ->assertSet('pending', null)
        ->assertDontSee('is already in the vault');

    expect(vaultCounts())->toBe($before);
});

/*
|--------------------------------------------------------------------------
| The format, from the app
|--------------------------------------------------------------------------
*/

it('shows the format spec in the app, with the agent\'s instructions', function () {
    $this->get(route('recipes.file-format'))
        ->assertOk()
        ->assertSee('The recipe file format')
        ->assertSee('Instructions for the recipe agent')
        ->assertSee('You turn a recipe into a recipe file')
        // The doc's links to its files point at the downloads, not at docs/.
        ->assertSee('href="'.route('recipes.file-format.download', 'recipe-file.schema.json').'"', escape: false)
        ->assertSee('href="'.route('recipes.file-format.download', 'recipe.json').'"', escape: false)
        ->assertDontSee('href="recipe-file.schema.json"', escape: false)
        ->assertDontSee('href="examples/recipe.json"', escape: false);
});

it('downloads the schema and the examples, and nothing else', function () {
    $this->get(route('recipes.file-format.download', 'recipe-file.schema.json'))
        ->assertOk()
        ->assertDownload('recipe-file.schema.json');

    $this->get(route('recipes.file-format.download', 'recipe.json'))->assertDownload('recipe.json');
    $this->get(route('recipes.file-format.download', 'recipe-from-a-video.json'))->assertDownload('recipe-from-a-video.json');

    $this->get('/recipes/file-format/..%2F.env')->assertNotFound();
    $this->get('/recipes/file-format/decisions.md')->assertNotFound();
});

/*
|--------------------------------------------------------------------------
| The MM-29 review
|--------------------------------------------------------------------------
*/

it('asks again on a replace for what the household never answered on an unchecked recipe', function () {
    // The blocker: the placeholder "both" a first upload saved, and the off-ramp it
    // only suggested, were treated as the household's answers by a replace, so the
    // recipe went into the picker as cookable by both, unchecked.
    uploading(exampleWith(fn ($f) => [...$f, 'kid_off_ramp' => 'Plain patty in a bun.'], 'recipe-from-a-video.json'));
    $recipe = Recipe::query()->where('name', 'Smash Burgers')->firstOrFail();
    expect($recipe->to_check)->toBe(['cookable_by', 'kid_off_ramp', 'amounts']);

    // The household walks away without saving, and a revised file with no guesses
    // comes in.
    $revised = exampleWith(function ($f) {
        foreach ($f['ingredients'] as $i => $row) {
            unset($f['ingredients'][$i]['amount_guessed']);
        }

        return [...$f, 'kid_off_ramp' => 'Plain patty, cheese on the side.'];
    }, 'recipe-from-a-video.json');

    uploading($revised)->call('replace');

    $recipe->refresh();

    expect($recipe->to_check)->toBe(['cookable_by', 'kid_off_ramp'])
        ->and($recipe->kid_off_ramp)->toBe('Plain patty, cheese on the side.')
        ->and(session('status'))->not->toContain('Kept your answer')
        ->and(collect(MealPool::fromVault()->recipes())->pluck('id')->all())->not->toContain($recipe->id);
});

it('keeps an answer the household gave even while other fields are still open', function () {
    $recipe = Recipe::factory()->toCheck(['kid_off_ramp'])->create([
        'name' => 'Smash Burgers',
        'cookable_by' => CookableBy::Partner,
        'kid_off_ramp' => 'A suggestion nobody has read.',
    ]);

    uploading(exampleFile('recipe-from-a-video.json'))->call('replace');

    // Who cooks it was answered (it is not in to_check); the off-ramp was not.
    expect($recipe->fresh()->cookable_by)->toBe(CookableBy::Partner)
        ->and($recipe->fresh()->to_check)->toBe(['kid_off_ramp', 'amounts']);
});

it('keeps the recipe\'s source when a replacing file has none', function () {
    $recipe = Recipe::factory()->create(['name' => 'Chicken Fajitas', 'source' => 'https://example.com/ours']);

    uploading(exampleWith(function ($f) {
        unset($f['source']);

        return $f;
    }))->call('replace');

    expect($recipe->fresh()->source)->toBe('https://example.com/ours');
});

it('says in the replace panel that a planned night\'s list follows the new ingredients', function () {
    Recipe::factory()->create(['name' => 'Chicken Fajitas']);

    uploading(exampleFile())
        ->assertSee('A night it is planned on buys the new ingredients: the grocery list for a shop still to come follows.');
});

it('will not let the page be told which recipe to replace, or what file it holds', function (string $property, mixed $value) {
    Recipe::factory()->create(['name' => 'Chicken Fajitas']);

    expect(fn () => uploading(exampleFile())->set($property, $value))
        ->toThrow(CannotUpdateLockedPropertyException::class);
})->with([
    'the recipe' => ['duplicateId', 999],
    'the file' => ['pending', '{}'],
    'the name' => ['duplicateName', 'Chili'],
]);

it('refuses to replace a recipe renamed between the question and the answer', function () {
    $recipe = Recipe::factory()->create(['name' => 'Chicken Fajitas', 'kid_off_ramp' => 'Ours.']);
    $upload = uploading(exampleFile());

    $recipe->update(['name' => 'Grandma\'s Fajitas']);

    $upload->call('replace')
        ->assertNoRedirect()
        ->assertSee('Grandma&#039;s Fajitas is not called Chicken Fajitas any more, so it was not replaced.', escape: false);

    expect($recipe->fresh()->kid_off_ramp)->toBe('Ours.')
        ->and($recipe->fresh()->ingredients()->count())->toBe(0);
});

it('tries again after a deadlock, and then sees the recipe the other upload saved', function () {
    // Two phones uploading the same new name: MySQL picks one to roll back. The
    // retry reads the winner's row and asks about the duplicate, rather than
    // showing a database error. Here the first attempt's name check is the
    // victim, and the winner's row is there by the second check (written inside
    // the test's own transaction, as a commit cannot be).
    $checks = 0;
    DB::beforeExecuting(function (string $sql) use (&$checks) {
        if (! str_starts_with($sql, 'select * from `recipes` where `name` = ?') || ! str_contains($sql, 'for update')) {
            return;
        }

        $checks++;

        if ($checks === 1) {
            throw aMysqlError(1213, '40001', 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
        }

        if ($checks === 2) {
            DB::table('recipes')->insert([
                'name' => 'Chicken Fajitas', 'cookable_by' => 'me', 'effort_tier' => '15_min_chaos',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    });

    uploading(exampleFile())
        ->assertSee('Chicken Fajitas is already in the vault.')
        ->assertDontSee('not saved')
        ->assertNoRedirect();

    expect($checks)->toBe(2);
});

it('says to upload again when the deadlock does not clear, and writes nothing', function () {
    $before = vaultCounts();

    DB::beforeExecuting(function (string $sql) {
        if (str_starts_with($sql, 'insert into `recipes`')) {
            throw aMysqlError(1213, '40001', 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
        }
    });

    uploading(exampleFile())
        ->assertSee('Chicken Fajitas was not saved. The file has 1 problem:')
        ->assertSee('Something else was being saved at the same moment, so nothing from this file was. Upload it again.');

    expect(vaultCounts())->toBe($before);
});

it('throws the uploaded file away once it is read', function () {
    $file = UploadedFile::fake()->createWithContent('recipe.json', exampleFile());
    $page = Livewire::test(RecipeUpload::class)->set('file', $file);
    $stored = $page->get('file')->getRealPath();

    expect(is_file($stored))->toBeTrue();

    $page->call('uploadRecipe');

    expect(is_file($stored))->toBeFalse();
});

it('refuses a file bigger than the reader reads, at the same size', function () {
    expect(RecipeFileFormat::MAX_BYTES)->toBe(200 * 1024);

    Livewire::test(RecipeUpload::class)
        ->set('file', UploadedFile::fake()->create('big.json', 201))
        ->call('uploadRecipe')
        ->assertHasErrors(['file' => 'max']);
});

it('counts only the recipes the picker can choose, and says how many wait for a check', function () {
    Recipe::factory()->count(2)->create();
    Recipe::factory()->toCheck(['cookable_by'])->create();

    Livewire::test(Recipes::class)
        ->assertSee('These are the recipes the picker can choose for a night. 2 of them, and 1 waiting for you to check.');
});
