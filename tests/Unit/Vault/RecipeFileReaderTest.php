<?php

use App\Enums\CookableBy;
use App\Enums\EffortTier;
use App\Enums\Healthiness;
use App\Vault\RecipeFile\RecipeFileFormat;
use App\Vault\RecipeFile\RecipeFileReader;
use App\Vault\RecipeFile\RecipeFileRefused;
use App\Vault\RecipeRules;

/*
 * The recipe file (MM-29): what the household's recipe agent writes, and what
 * the upload on /recipes accepts.
 *
 * The reader is the contract MM-32 builds against, so every rule is pinned here
 * as plain values, with no database and no framework (AGENTS.md). Three things
 * matter most:
 *
 *   - a good file comes out as exactly the recipe it describes;
 *   - a bad one is refused with every problem at once, each naming its field
 *     the way the file spells it ("ingredients[3].unit"), so the household or
 *     the agent can fix it in one go;
 *   - the bounds are the recipe editor's (RecipeRules), so a file can never
 *     store a recipe the editor would then refuse to save.
 */

/**
 * A complete, valid recipe file as a PHP array, with some fields changed.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function aRecipeFile(array $overrides = []): array
{
    return array_replace([
        'format' => RecipeFileFormat::FORMAT,
        'name' => 'Chicken Fajitas',
        'source' => 'https://example.com/fajitas',
        'cookable_by' => 'both',
        'effort_tier' => '30_min_workhorse',
        'kid_off_ramp' => 'Plain chicken and a tortilla, no peppers.',
        'waiting_on_household' => [],
        'bulk_packs' => ['Chicken thighs'],
        'ingredients' => [
            ['name' => 'Chicken thighs', 'amount' => 1.5, 'unit' => 'lb', 'store_section' => 'Meat', 'pantry_basic' => false],
            ['name' => 'Bell pepper', 'amount' => 3, 'unit' => 'count', 'store_section' => 'Produce', 'pantry_basic' => false, 'amount_guessed' => true],
            ['name' => 'Salt', 'amount' => null, 'unit' => null, 'store_section' => null, 'pantry_basic' => true],
        ],
        'prep_steps' => [
            ['description' => 'Marinate the chicken', 'hours_ahead' => 4],
        ],
    ], $overrides);
}

/**
 * The problems the reader finds in a file, or [] when it reads.
 *
 * @param  array<string, mixed>|string  $file
 * @return array<int, string>
 */
function problemsIn(array|string $file): array
{
    try {
        (new RecipeFileReader)->read(is_string($file) ? $file : json_encode($file));
    } catch (RecipeFileRefused $refused) {
        return $refused->problems;
    }

    return [];
}

/**
 * @param  array<string, mixed>  $overrides
 * @param  array<string, mixed>  $row
 */
function withIngredient(int $index, array $row): array
{
    $file = aRecipeFile();
    $file['ingredients'][$index] = array_replace($file['ingredients'][$index] ?? [], $row);

    return $file;
}

/*
|--------------------------------------------------------------------------
| A good file
|--------------------------------------------------------------------------
*/

it('reads every field of a good file', function () {
    $recipe = (new RecipeFileReader)->read(json_encode(aRecipeFile()));

    expect($recipe->name)->toBe('Chicken Fajitas')
        ->and($recipe->source)->toBe('https://example.com/fajitas')
        ->and($recipe->cookableBy)->toBe(CookableBy::Both)
        ->and($recipe->effortTier)->toBe(EffortTier::Workhorse30)
        ->and($recipe->kidOffRamp)->toBe('Plain chicken and a tortilla, no peppers.')
        ->and($recipe->waitingOnHousehold)->toBe([])
        ->and($recipe->bulkPacks)->toBe(['Chicken thighs'])
        ->and($recipe->ingredients)->toHaveCount(3)
        ->and($recipe->prepSteps)->toHaveCount(1);

    [$chicken, $pepper, $salt] = $recipe->ingredients;

    expect($chicken->name)->toBe('Chicken thighs')
        ->and($chicken->amount)->toBe(1.5)
        ->and($chicken->unit)->toBe('lb')
        ->and($chicken->storeSection)->toBe('Meat')
        ->and($chicken->pantryBasic)->toBeFalse()
        ->and($chicken->amountGuessed)->toBeFalse()
        ->and($pepper->amount)->toBe(3.0)
        ->and($pepper->amountGuessed)->toBeTrue()
        ->and($salt->amount)->toBeNull()
        ->and($salt->unit)->toBeNull()
        ->and($salt->storeSection)->toBeNull()
        ->and($salt->pantryBasic)->toBeTrue();

    expect($recipe->prepSteps[0]->description)->toBe('Marinate the chicken')
        ->and($recipe->prepSteps[0]->hoursAhead)->toBe(4);
});

it('reads a file with only the required fields', function () {
    $file = aRecipeFile();
    unset($file['source'], $file['kid_off_ramp'], $file['waiting_on_household'], $file['bulk_packs'], $file['prep_steps']);

    $recipe = (new RecipeFileReader)->read(json_encode($file));

    expect($recipe->source)->toBeNull()
        ->and($recipe->kidOffRamp)->toBeNull()
        ->and($recipe->bulkPacks)->toBe([])
        ->and($recipe->prepSteps)->toBe([])
        ->and($recipe->toCheck())->toBe(['amounts']);
});

it('trims text, and reads an empty optional text as none', function () {
    $recipe = (new RecipeFileReader)->read(json_encode(withIngredient(0, ['name' => '  Chicken thighs ', 'store_section' => ' '])
        + []));

    expect($recipe->ingredients[0]->name)->toBe('Chicken thighs')
        ->and($recipe->ingredients[0]->storeSection)->toBeNull();

    $recipe = (new RecipeFileReader)->read(json_encode(aRecipeFile(['name' => ' Fajitas ', 'source' => '', 'kid_off_ramp' => '  '])));

    expect($recipe->name)->toBe('Fajitas')
        ->and($recipe->source)->toBeNull()
        ->and($recipe->kidOffRamp)->toBeNull();
});

it('reads a file with a byte-order mark, as some editors save one', function () {
    expect(problemsIn("\u{FEFF}".json_encode(aRecipeFile())))->toBe([]);
});

it('says what the household still has to check', function () {
    $recipe = (new RecipeFileReader)->read(json_encode(aRecipeFile([
        'cookable_by' => null,
        'kid_off_ramp' => null,
        'waiting_on_household' => ['cookable_by', 'kid_off_ramp'],
    ])));

    expect($recipe->cookableBy)->toBeNull()
        ->and($recipe->waitingOnHousehold)->toBe(['cookable_by', 'kid_off_ramp'])
        ->and($recipe->toCheck())->toBe(['cookable_by', 'kid_off_ramp', 'amounts']);
});

it('keeps a suggestion for a field that is waiting on the household', function () {
    $recipe = (new RecipeFileReader)->read(json_encode(aRecipeFile([
        'effort_tier' => '60_min_project',
        'waiting_on_household' => ['effort_tier'],
    ])));

    expect($recipe->effortTier)->toBe(EffortTier::Project60)
        ->and($recipe->toCheck())->toBe(['effort_tier', 'amounts']);
});

it('has nothing to check when nothing is waiting and nothing is guessed', function () {
    $recipe = (new RecipeFileReader)->read(json_encode(withIngredient(1, ['amount_guessed' => false])));

    expect($recipe->toCheck())->toBe([]);
});

it('accepts every unit, effort tier and cook the spec lists', function () {
    foreach (RecipeFileFormat::UNITS as $unit) {
        expect(problemsIn(withIngredient(0, ['unit' => $unit])))->toBe([], $unit);
    }

    foreach (EffortTier::cases() as $tier) {
        expect(problemsIn(aRecipeFile(['effort_tier' => $tier->value])))->toBe([]);
    }

    foreach (CookableBy::cases() as $cook) {
        expect(problemsIn(aRecipeFile(['cookable_by' => $cook->value])))->toBe([]);
    }
});

it('accepts the bounds exactly', function () {
    expect(problemsIn(aRecipeFile(['name' => str_repeat('a', RecipeRules::NAME_MAX)])))->toBe([])
        ->and(problemsIn(withIngredient(0, ['amount' => RecipeRules::AMOUNT_MAX])))->toBe([])
        ->and(problemsIn(withIngredient(0, ['amount' => 0.01])))->toBe([])
        ->and(problemsIn(withIngredient(0, ['amount' => 2.25])))->toBe([])
        ->and(problemsIn(aRecipeFile(['prep_steps' => [['description' => 'Thaw', 'hours_ahead' => RecipeRules::LEAD_TIME_HOURS_MAX]]])))->toBe([])
        ->and(problemsIn(aRecipeFile(['prep_steps' => [['description' => 'Dice', 'hours_ahead' => 0]]])))->toBe([]);
});

/*
|--------------------------------------------------------------------------
| A file that is not a recipe file at all
|--------------------------------------------------------------------------
*/

it('refuses a file that is not JSON', function () {
    expect(problemsIn("name: Chili\n"))->toBe(['The file is not JSON (Syntax error). A recipe file is one JSON object.']);
});

it('refuses JSON that is not one object', function () {
    expect(problemsIn('[1, 2]'))->toBe(['The file is JSON, but not one object. A recipe file is one JSON object, starting with {.'])
        ->and(problemsIn('"Chili"'))->toBe(['The file is JSON, but not one object. A recipe file is one JSON object, starting with {.']);
});

it('refuses a file of a format it does not read', function () {
    expect(problemsIn(aRecipeFile(['format' => 'milly-recipe/9'])))
        ->toBe(['format: "milly-recipe/9" is not a format this app reads. Use "milly-recipe/1".']);

    $file = aRecipeFile();
    unset($file['format']);

    expect(problemsIn($file))->toBe(['format: missing. A recipe file says "format": "milly-recipe/1".']);
});

it('refuses a file too big to be one recipe', function () {
    expect(problemsIn(str_repeat(' ', RecipeFileFormat::MAX_BYTES + 1)))
        ->toBe(['The file is bigger than one recipe needs (over 200 KB). Is it the right file?']);
});

/*
|--------------------------------------------------------------------------
| The recipe's own fields
|--------------------------------------------------------------------------
*/

it('names every problem in a broken file at once, by its field', function () {
    $file = aRecipeFile([
        'name' => '',
        'effort_tier' => '45_min',
        'cookable_by' => 'grandma',
    ]);
    $file['ingredients'][2]['unit'] = 'handful';
    $file['ingredients'][2]['amount'] = 1;

    expect(problemsIn($file))->toBe([
        'name: missing. Give the recipe a name.',
        'cookable_by: "grandma" is not a cook. Use "me", "partner" or "both".',
        'effort_tier: "45_min" is not an effort tier. Use "15_min_chaos", "30_min_workhorse" or "60_min_project".',
        'ingredients[2].unit (Salt): "handful" is not a unit. Use one of: '.implode(', ', RecipeFileFormat::UNITS).'.',
    ]);
});

it('refuses a name longer than the editor allows', function () {
    expect(problemsIn(aRecipeFile(['name' => str_repeat('a', RecipeRules::NAME_MAX + 1)])))
        ->toBe(['name: keep it to 120 characters or fewer.']);
});

it('refuses a missing cook or effort tier unless it is waiting on the household', function () {
    expect(problemsIn(aRecipeFile(['cookable_by' => null, 'effort_tier' => null])))->toBe([
        'cookable_by: missing. Use "me", "partner" or "both", or list "cookable_by" in waiting_on_household for the household to fill in.',
        'effort_tier: missing. Use "15_min_chaos", "30_min_workhorse" or "60_min_project", or list "effort_tier" in waiting_on_household for the household to fill in.',
    ]);

    $file = aRecipeFile(['waiting_on_household' => ['cookable_by', 'effort_tier']]);
    unset($file['cookable_by'], $file['effort_tier']);

    expect(problemsIn($file))->toBe([]);
});

it('refuses a field the household cannot be asked about, or one listed twice', function () {
    expect(problemsIn(aRecipeFile(['waiting_on_household' => ['name', 'cookable_by', 'cookable_by']])))->toBe([
        'waiting_on_household[0]: "name" cannot wait for the household. Only "cookable_by", "effort_tier" or "kid_off_ramp" can.',
        'waiting_on_household[2]: "cookable_by" is listed twice.',
    ]);

    expect(problemsIn(aRecipeFile(['waiting_on_household' => 'cookable_by'])))
        ->toBe(['waiting_on_household: should be a list, like ["cookable_by"].']);
});

it('refuses text that is too long or not text', function () {
    expect(problemsIn(aRecipeFile([
        'kid_off_ramp' => str_repeat('a', RecipeRules::KID_OFF_RAMP_MAX + 1),
        'source' => ['https://example.com'],
    ])))->toBe([
        'source: should be text, like "https://…" or "YouTube: …".',
        'kid_off_ramp: keep it to 1000 characters or fewer.',
    ]);

    expect(problemsIn(aRecipeFile(['source' => str_repeat('a', RecipeRules::SOURCE_MAX + 1)])))
        ->toBe(['source: keep it to 500 characters or fewer.']);
});

it('refuses a field the format does not have, so a typo is not thrown away', function () {
    expect(problemsIn(aRecipeFile(['serves' => 4])))
        ->toBe(['serves: not a field a recipe file has. The fields are: format, name, source, cookable_by, effort_tier, healthiness, kid_off_ramp, waiting_on_household, bulk_packs, ingredients, prep_steps, cook_steps.']);

    expect(problemsIn(withIngredient(0, ['ammount' => 2])))
        ->toBe(['ingredients[0].ammount (Chicken thighs): not a field an ingredient has. The fields are: name, amount, unit, store_section, pantry_basic, amount_guessed, bulk_pack.']);
});

/*
|--------------------------------------------------------------------------
| Ingredients
|--------------------------------------------------------------------------
*/

it('refuses a recipe with no ingredients, as the editor does (MM-5)', function () {
    expect(problemsIn(aRecipeFile(['ingredients' => []])))
        ->toBe(['ingredients: the recipe has none. A recipe needs at least one: something already in the cupboard counts, with "pantry_basic": true.']);

    $file = aRecipeFile();
    unset($file['ingredients']);

    expect(problemsIn($file))
        ->toBe(['ingredients: missing. A recipe needs at least one: something already in the cupboard counts, with "pantry_basic": true.']);
});

it('refuses more ingredient rows than the editor allows', function () {
    $rows = [];

    for ($i = 0; $i <= RecipeRules::INGREDIENT_ROWS_MAX; $i++) {
        $rows[] = ['name' => 'Thing '.$i, 'amount' => null, 'unit' => null, 'store_section' => null, 'pantry_basic' => false];
    }

    expect(problemsIn(aRecipeFile(['ingredients' => $rows])))
        ->toBe(['ingredients: 81 rows is more than one recipe holds (80 at most).']);
});

it('refuses an amount the editor would refuse', function (mixed $amount, string $problem) {
    expect(problemsIn(withIngredient(0, ['amount' => $amount])))->toBe(['ingredients[0].amount (Chicken thighs): '.$problem]);
})->with([
    'zero' => [0, 'has to be more than zero. Use null, with a null unit, for something nobody measures.'],
    'negative' => [-1, 'has to be more than zero. Use null, with a null unit, for something nobody measures.'],
    'three decimals' => [1.005, 'has more than two decimal places. Round it first.'],
    'too big' => [1000000, 'is bigger than an amount can be (999999.99 at most).'],
    'text' => ['1 1/2', 'should be a number, like 1.5, or null. The unit goes in "unit".'],
    'true' => [true, 'should be a number, like 1.5, or null. The unit goes in "unit".'],
]);

it('wants an amount and a unit together, or neither', function () {
    expect(problemsIn(withIngredient(0, ['amount' => null])))
        ->toBe(['ingredients[0].unit (Chicken thighs): "lb" has no amount. Give the amount too, or make both null for something nobody measures.']);

    expect(problemsIn(withIngredient(0, ['unit' => null])))
        ->toBe(['ingredients[0].unit (Chicken thighs): missing. An amount needs a unit: use "count" for things you count, like 3 onions.']);
});

it('refuses a guessed amount with no amount', function () {
    expect(problemsIn(withIngredient(2, ['amount_guessed' => true])))
        ->toBe(['ingredients[2].amount_guessed (Salt): true, but there is no amount to guess. Give the amount you guessed, or leave amount_guessed out.']);

    expect(problemsIn(withIngredient(0, ['amount_guessed' => 'yes'])))
        ->toBe(['ingredients[0].amount_guessed (Chicken thighs): should be true or false.']);
});

it('wants every ingredient to say whether it is a pantry basic', function () {
    $file = aRecipeFile();
    unset($file['ingredients'][0]['pantry_basic']);

    expect(problemsIn($file))->toBe(['ingredients[0].pantry_basic (Chicken thighs): missing. Say true for something the household probably already has, false for something to buy.']);

    expect(problemsIn(withIngredient(0, ['pantry_basic' => 'no'])))
        ->toBe(['ingredients[0].pantry_basic (Chicken thighs): should be true or false.']);
});

it('wants every ingredient row to have its keys, even as null', function () {
    expect(problemsIn(aRecipeFile(['ingredients' => [['name' => 'Rice', 'pantry_basic' => true]]])))->toBe([
        'ingredients[0].amount (Rice): missing. Give a number, or null for something nobody measures.',
        'ingredients[0].unit (Rice): missing. Give a unit, or null when the amount is null.',
        'ingredients[0].store_section (Rice): missing. Give the aisle, like "Produce", or null if unsure.',
    ]);
});

it('refuses an ingredient row that is not an object, or has no name', function () {
    expect(problemsIn(aRecipeFile(['ingredients' => ['2 lb beef']])))
        ->toBe(['ingredients[0]: should be an object, like {"name": "Onion", "amount": 1, …}.']);

    expect(problemsIn(withIngredient(0, ['name' => ' '])))
        ->toBe(['ingredients[0].name: missing. Name the ingredient.']);

    expect(problemsIn(withIngredient(0, ['name' => str_repeat('a', RecipeRules::INGREDIENT_NAME_MAX + 1)])))
        ->toBe(['ingredients[0].name: keep it to 120 characters or fewer.']);
});

it('refuses a store section longer than the editor allows', function () {
    expect(problemsIn(withIngredient(0, ['store_section' => str_repeat('a', RecipeRules::STORE_SECTION_MAX + 1)])))
        ->toBe(['ingredients[0].store_section (Chicken thighs): keep it to 60 characters or fewer.']);
});

it('refuses the same ingredient in the same unit twice, as the editor does', function () {
    $file = aRecipeFile();
    $file['ingredients'][] = ['name' => 'chicken THIGHS', 'amount' => 1, 'unit' => 'lb', 'store_section' => 'Meat', 'pantry_basic' => false];
    $file['ingredients'][] = ['name' => 'Chicken thighs', 'amount' => 2, 'unit' => 'count', 'store_section' => 'Meat', 'pantry_basic' => false];

    expect(problemsIn($file))
        ->toBe(['ingredients[3].name (chicken THIGHS): already on this recipe in lb, at ingredients[0]. Put the whole amount on one row.']);
});

/*
|--------------------------------------------------------------------------
| A bulk mark on a row (MM-28)
|--------------------------------------------------------------------------
|
| "bulk_pack": true on an ingredient row means "this row is a bulk pack named
| like the row", as the editor's mark does. The recipe's packs are the marked
| rows and bulk_packs together, each pack once (BulkMarks::union()).
*/

it('reads a row marked as a bulk pack, and counts it among the recipe\'s packs', function () {
    $recipe = (new RecipeFileReader)->read(json_encode(aRecipeFile([
        'bulk_packs' => [],
        'ingredients' => [
            ['name' => 'Ground beef', 'amount' => 1, 'unit' => 'lb', 'store_section' => 'Meat', 'pantry_basic' => false, 'bulk_pack' => true],
            ['name' => 'Onion', 'amount' => 1, 'unit' => 'count', 'store_section' => 'Produce', 'pantry_basic' => false, 'bulk_pack' => false],
            ['name' => 'Rice', 'amount' => null, 'unit' => null, 'store_section' => null, 'pantry_basic' => true],
        ],
    ])));

    expect(array_map(fn ($row) => $row->bulkPack, $recipe->ingredients))->toBe([true, false, false])
        ->and($recipe->bulkPacks)->toBe([])
        ->and($recipe->packs())->toBe(['ingredients[0].bulk_pack (Ground beef)' => 'Ground beef']);
});

it('takes the packs from bulk_packs and the marked rows together, each pack once', function () {
    $recipe = (new RecipeFileReader)->read(json_encode(aRecipeFile([
        'bulk_packs' => ['Chicken thighs', 'Tortillas'],
        'ingredients' => [
            // Marked and listed: one pack, as bulk_packs spells it.
            ['name' => 'chicken thighs', 'amount' => 1.5, 'unit' => 'lb', 'store_section' => 'Meat', 'pantry_basic' => false, 'bulk_pack' => true],
            ['name' => 'Chorizo', 'amount' => 1, 'unit' => 'packet', 'store_section' => 'Meat', 'pantry_basic' => false, 'bulk_pack' => true],
            // One name in two units is one pack.
            ['name' => 'Chorizo', 'amount' => 200, 'unit' => 'g', 'store_section' => 'Meat', 'pantry_basic' => false, 'bulk_pack' => true],
        ],
    ])));

    expect($recipe->packs())->toBe([
        'bulk_packs[0]' => 'Chicken thighs',
        'bulk_packs[1]' => 'Tortillas',
        'ingredients[1].bulk_pack (Chorizo)' => 'Chorizo',
    ]);
});

it('refuses a bulk mark that is not true or false', function () {
    expect(problemsIn(withIngredient(0, ['bulk_pack' => 'yes'])))
        ->toBe(['ingredients[0].bulk_pack (Chicken thighs): should be true or false.'])
        ->and(problemsIn(withIngredient(0, ['bulk_pack' => null])))
        ->toBe(['ingredients[0].bulk_pack (Chicken thighs): should be true or false.']);
});

it('keeps a file with no bulk marks reading as it did', function () {
    $recipe = (new RecipeFileReader)->read(json_encode(aRecipeFile()));

    expect(array_map(fn ($row) => $row->bulkPack, $recipe->ingredients))->toBe([false, false, false])
        ->and($recipe->packs())->toBe(['bulk_packs[0]' => 'Chicken thighs']);
});

/*
|--------------------------------------------------------------------------
| Prep steps and bulk packs
|--------------------------------------------------------------------------
*/

it('refuses a prep step the editor would refuse', function () {
    expect(problemsIn(aRecipeFile(['prep_steps' => [
        ['description' => '', 'hours_ahead' => 2],
        ['description' => 'Soak', 'hours_ahead' => 169],
        ['description' => 'Thaw', 'hours_ahead' => 1.5],
        ['description' => 'Brine', 'hours_ahead' => -1],
        ['description' => str_repeat('a', RecipeRules::PREP_STEP_MAX + 1), 'hours_ahead' => 0],
        ['description' => 'Marinate'],
    ]])))->toBe([
        'prep_steps[0].description: missing. Say what the step is, like "Soak the beans".',
        'prep_steps[1].hours_ahead (Soak): 169 is more than a week. A prep reminder goes at most 168 hours ahead.',
        'prep_steps[2].hours_ahead (Thaw): should be a whole number of hours. Use 0 for the night of.',
        'prep_steps[3].hours_ahead (Brine): cannot be negative. Use 0 for the night of.',
        'prep_steps[4].description: keep it to 255 characters or fewer.',
        'prep_steps[5].hours_ahead (Marinate): missing. Say how many hours before dinner it happens; 0 for the night of.',
    ]);

    expect(problemsIn(aRecipeFile(['prep_steps' => [['description' => 'Soak', 'hours_ahead' => 24.0]]])))->toBe([]);
});

it('refuses more prep steps than the editor allows', function () {
    $steps = array_fill(0, RecipeRules::PREP_STEPS_MAX + 1, ['description' => 'Stir', 'hours_ahead' => 0]);

    expect(problemsIn(aRecipeFile(['prep_steps' => $steps])))
        ->toBe(['prep_steps: 21 steps is more than one recipe needs (20 at most).']);
});

it('reads how to cook it, one step or many, and none when the file does not say', function () {
    $read = fn (array $file): array => (new RecipeFileReader)->read(json_encode($file))->cookSteps;

    expect($read(aRecipeFile()))->toBe([])
        ->and($read(aRecipeFile(['cook_steps' => []])))->toBe([])
        ->and($read(aRecipeFile(['cook_steps' => ['Fry it, wrap it.']])))->toBe(['Fry it, wrap it.'])
        ->and($read(aRecipeFile(['cook_steps' => ['1. Fry it. ', '2. Wrap it.']])))->toBe(['Fry it.', 'Wrap it.']);
});

it('keeps the cooking steps apart from the prep steps', function () {
    $recipe = (new RecipeFileReader)->read(json_encode(aRecipeFile(['cook_steps' => ['Fry it.', 'Wrap it.']])));

    expect($recipe->prepSteps)->toHaveCount(1)
        ->and($recipe->named('Other')->cookSteps)->toBe(['Fry it.', 'Wrap it.']);
});

it('refuses cooking steps the editor would refuse', function () {
    expect(problemsIn(aRecipeFile(['cook_steps' => 'Fry it.'])))->toBe(['cook_steps: should be a list of steps, like ["Brown the beef.", "Add the beans."].'])
        ->and(problemsIn(aRecipeFile(['cook_steps' => ['Fry it.', '  ', 3, "Two\nlines", str_repeat('a', 501)]])))->toBe([
            'cook_steps[1]: missing. Write the step, or leave it out.',
            'cook_steps[2]: should be text, like "Brown the beef."',
            'cook_steps[3]: has a control character in it. Use plain text.',
            'cook_steps[4]: keep it to 500 characters or fewer.',
        ])
        ->and(problemsIn(aRecipeFile(['cook_steps' => array_fill(0, 41, 'Stir.')])))->toBe(['cook_steps: 41 steps is more than one recipe holds (40 at most). Join some of them.']);
});

it('reads the health rating, and nothing when the file has none (MM-47)', function () {
    $read = fn (array $file): ?Healthiness => (new RecipeFileReader)->read(json_encode($file))->healthiness;

    expect($read(aRecipeFile()))->toBeNull()
        ->and($read(aRecipeFile(['healthiness' => null])))->toBeNull()
        ->and($read(aRecipeFile(['healthiness' => 'healthy'])))->toBe(Healthiness::Healthy)
        ->and($read(aRecipeFile(['healthiness' => 'medium'])))->toBe(Healthiness::Medium)
        ->and($read(aRecipeFile(['healthiness' => 'unhealthy'])))->toBe(Healthiness::Unhealthy);
});

it('refuses any other health rating, naming the three it can be', function (mixed $value, string $shown) {
    expect(problemsIn(aRecipeFile(['healthiness' => $value])))
        ->toBe(["healthiness: {$shown} is not a health rating. Use \"healthy\", \"medium\" or \"unhealthy\"."]);
})->with([
    'another word' => ['very healthy', '"very healthy"'],
    'a capital' => ['Healthy', '"Healthy"'],
    'a space' => ['healthy ', '"healthy "'],
    'empty' => ['', '""'],
    'a number' => [3, '3'],
    'true' => [true, 'true'],
    'a list' => [['healthy'], '["healthy"]'],
]);

it('carries the rating under another name, and never as something to check', function () {
    $recipe = (new RecipeFileReader)->read(json_encode(aRecipeFile(['healthiness' => 'unhealthy'])));

    expect($recipe->named('Other')->healthiness)->toBe(Healthiness::Unhealthy)
        ->and((new RecipeFileReader)->read(json_encode([...aRecipeFile(['healthiness' => 'unhealthy']), 'ingredients' => [
            ['name' => 'Salt', 'amount' => null, 'unit' => null, 'store_section' => null, 'pantry_basic' => true],
        ]]))->toCheck())->toBe([])
        ->and(problemsIn(aRecipeFile(['waiting_on_household' => ['healthiness']])))
        ->toBe(['waiting_on_household[0]: "healthiness" cannot wait for the household. Only "cookable_by", "effort_tier" or "kid_off_ramp" can.']);
});

it('refuses a bulk pack named twice, however it is spelled', function () {
    expect(problemsIn(aRecipeFile(['bulk_packs' => ['Crème fraîche', 'creme fraiche', '']])))->toBe([
        'bulk_packs[1]: "creme fraiche" is the same pack as bulk_packs[0].',
        'bulk_packs[2]: missing. Name the pack, like "Ground beef".',
    ]);

    expect(problemsIn(aRecipeFile(['bulk_packs' => [['name' => 'Ground beef']]])))
        ->toBe(['bulk_packs[0]: should be the pack\'s name, like "Ground beef".']);
});

/*
|--------------------------------------------------------------------------
| The refusal itself
|--------------------------------------------------------------------------
*/

it('says which recipe was not saved, and how many problems it has', function () {
    try {
        (new RecipeFileReader)->read(json_encode(aRecipeFile(['ingredients' => [], 'cookable_by' => 'x'])));
    } catch (RecipeFileRefused $refused) {
        expect($refused->recipeName)->toBe('Chicken Fajitas')
            ->and($refused->headline())->toBe('Chicken Fajitas was not saved. The file has 2 problems:');

        return;
    }

    test()->fail('The file was read.');
});

it('says so plainly when the file has no recipe name to give', function () {
    try {
        (new RecipeFileReader)->read('nope');
    } catch (RecipeFileRefused $refused) {
        expect($refused->recipeName)->toBeNull()
            ->and($refused->headline())->toBe('Nothing was saved. The file has 1 problem:');

        return;
    }

    test()->fail('The file was read.');
});

/*
|--------------------------------------------------------------------------
| Settled with the schema (MM-29 review)
|--------------------------------------------------------------------------
|
| What the schema accepts, the reader must accept, or a file the agent checked
| against its copy fails on upload. These are the places the two used to differ.
*/

it('refuses null for a list, as the schema does: an empty list is []', function (string $field) {
    expect(problemsIn(aRecipeFile([$field => null])))
        ->toBe([$field.': should be a list. Use [] for none.']);
})->with(['waiting_on_household', 'bulk_packs', 'prep_steps']);

it('counts a name\'s length as written, spaces at the ends included, as the schema does', function () {
    $name = '  '.str_repeat('a', RecipeRules::NAME_MAX - 1).'  ';

    expect(problemsIn(aRecipeFile(['name' => $name])))->toBe(['name: keep it to 120 characters or fewer.']);
});

it('refuses a name that is only invisible space, which would save a recipe nobody can read', function (string $blank) {
    expect(problemsIn(aRecipeFile(['name' => $blank])))->toBe(['name: missing. Give the recipe a name.'])
        ->and(problemsIn(withIngredient(0, ['name' => $blank])))->toBe(['ingredients[0].name: missing. Name the ingredient.'])
        ->and(problemsIn(aRecipeFile(['bulk_packs' => [$blank]])))->toBe(['bulk_packs[0]: missing. Name the pack, like "Ground beef".']);
})->with([
    'a no-break space' => ["\u{00A0}"],
    'a zero-width no-break space' => ["\u{FEFF}"],
    'an ideographic space' => ["\u{3000}"],
    'a tab and a newline' => ["\t\n"],
]);

it('trims invisible space from the ends of a name', function () {
    $recipe = (new RecipeFileReader)->read(json_encode(aRecipeFile(['name' => "\u{00A0}Fajitas\u{00A0}"])));

    expect($recipe->name)->toBe('Fajitas');
});

it('refuses a control character in a name', function () {
    expect(problemsIn(aRecipeFile(['name' => "Chili\u{0007}"])))
        ->toBe(['name: has a control character in it. Use plain text.'])
        ->and(problemsIn(withIngredient(0, ['name' => "Beef\nmince"])))
        ->toBe(['ingredients[0].name: has a control character in it. Use plain text.']);
});

it('gives the right reason for an hours_ahead too large to be a whole number in PHP', function () {
    expect(problemsIn(aRecipeFile(['prep_steps' => [['description' => 'Soak', 'hours_ahead' => 1e30]]])))
        ->toBe(['prep_steps[0].hours_ahead (Soak): 1.0e+30 is more than a week. A prep reminder goes at most 168 hours ahead.']);
});
