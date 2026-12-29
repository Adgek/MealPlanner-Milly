<?php

use App\Vault\RecipeFile\RecipeFileFormat;
use App\Vault\RecipeFile\RecipeFileReader;
use App\Vault\RecipeFile\RecipeFileRefused;
use Opis\JsonSchema\Validator;

/*
 * The recipe file's JSON Schema is the contract the recipe agent (MM-32) carries
 * a copy of. It is generated from the app's rules, so these pin three things:
 *
 *   - the committed docs/recipe-file.schema.json is exactly what the app would
 *     generate now: change a bound or a unit without regenerating it, and this
 *     fails (run `php artisan milly:recipe-schema`);
 *   - the committed example files pass both the schema and the reader;
 *   - the schema and the reader agree on what is refused, case by case, and the
 *     few rules a schema cannot say are the ones the spec lists as "the upload
 *     also checks".
 *
 * Plain PHP: no database, no framework (AGENTS.md).
 */

function repoFile(string $path): string
{
    return (string) file_get_contents(dirname(__DIR__, 3).'/'.$path);
}

/**
 * Whether a file's text is valid against the committed schema.
 */
function schemaAccepts(string $json): bool
{
    $validator = new Validator;
    $validator->setMaxErrors(1);

    return $validator->validate(json_decode($json), repoFile('docs/recipe-file.schema.json'))->isValid();
}

function readerAccepts(string $json): bool
{
    try {
        (new RecipeFileReader)->read($json);
    } catch (RecipeFileRefused) {
        return false;
    }

    return true;
}

/**
 * The committed complete example, decoded, with a change.
 *
 * @param  callable(array<string, mixed>): array<string, mixed>  $change
 */
function theExampleWith(callable $change): string
{
    return json_encode($change(json_decode(repoFile('docs/examples/recipe.json'), true)));
}

it('is committed exactly as the app generates it', function () {
    expect(repoFile('docs/recipe-file.schema.json'))->toBe(RecipeFileFormat::schemaJson());
});

it('accepts the committed examples, in the schema and in the reader', function (string $path) {
    expect(schemaAccepts(repoFile($path)))->toBeTrue()
        ->and(readerAccepts(repoFile($path)))->toBeTrue();
})->with([
    'docs/examples/recipe.json',
    'docs/examples/recipe-from-a-video.json',
]);

it('agrees with the reader on what is refused', function (callable $change) {
    $json = theExampleWith($change);

    expect(readerAccepts($json))->toBeFalse()
        ->and(schemaAccepts($json))->toBeFalse();
})->with([
    'no format' => [function ($f) {
        unset($f['format']);

        return $f;
    }],
    'another format' => [fn ($f) => [...$f, 'format' => 'milly-recipe/2']],
    'no name' => [function ($f) {
        unset($f['name']);

        return $f;
    }],
    'a blank name' => [fn ($f) => [...$f, 'name' => '   ']],
    'a long name' => [fn ($f) => [...$f, 'name' => str_repeat('a', 121)]],
    'a cook that is not one' => [fn ($f) => [...$f, 'cookable_by' => 'grandma']],
    'no cook, not waiting' => [fn ($f) => [...$f, 'cookable_by' => null]],
    'no tier, not waiting' => [function ($f) {
        unset($f['effort_tier']);

        return $f;
    }],
    'a tier that is not one' => [fn ($f) => [...$f, 'effort_tier' => '45_min']],
    'a field that cannot wait' => [fn ($f) => [...$f, 'waiting_on_household' => ['name']]],
    'a field waiting twice' => [fn ($f) => [...$f, 'waiting_on_household' => ['kid_off_ramp', 'kid_off_ramp']]],
    'an unknown field' => [fn ($f) => [...$f, 'serves' => 4]],
    'a long source' => [fn ($f) => [...$f, 'source' => str_repeat('a', 501)]],
    'a long kid off-ramp' => [fn ($f) => [...$f, 'kid_off_ramp' => str_repeat('a', 1001)]],
    'no ingredients' => [fn ($f) => [...$f, 'ingredients' => []]],
    'a unit that is not one' => [function ($f) {
        $f['ingredients'][0]['unit'] = 'handful';

        return $f;
    }],
    'an amount of zero' => [function ($f) {
        $f['ingredients'][0]['amount'] = 0;

        return $f;
    }],
    'an amount as text' => [function ($f) {
        $f['ingredients'][0]['amount'] = '1.5';

        return $f;
    }],
    'an amount too big' => [function ($f) {
        $f['ingredients'][0]['amount'] = 1000000;

        return $f;
    }],
    'a unit with no amount' => [function ($f) {
        $f['ingredients'][0]['amount'] = null;

        return $f;
    }],
    'an amount with no unit' => [function ($f) {
        $f['ingredients'][0]['unit'] = null;

        return $f;
    }],
    'a guess with no amount' => [function ($f) {
        $f['ingredients'][9]['amount_guessed'] = true;

        return $f;
    }],
    'no pantry_basic' => [function ($f) {
        unset($f['ingredients'][0]['pantry_basic']);

        return $f;
    }],
    'no store_section key' => [function ($f) {
        unset($f['ingredients'][0]['store_section']);

        return $f;
    }],
    'an unknown ingredient field' => [function ($f) {
        $f['ingredients'][0]['ammount'] = 1;

        return $f;
    }],
    'a long store section' => [function ($f) {
        $f['ingredients'][0]['store_section'] = str_repeat('a', 61);

        return $f;
    }],
    'a prep step a week and an hour ahead' => [fn ($f) => [...$f, 'prep_steps' => [['description' => 'Soak', 'hours_ahead' => 169]]]],
    'a prep step half an hour ahead' => [fn ($f) => [...$f, 'prep_steps' => [['description' => 'Soak', 'hours_ahead' => 0.5]]]],
    'a prep step with no description' => [fn ($f) => [...$f, 'prep_steps' => [['hours_ahead' => 1]]]],
    'a bulk pack that is not a name' => [fn ($f) => [...$f, 'bulk_packs' => [['name' => 'Beef']]]],
    'not an object' => [fn ($f) => [$f]],
    // Added in the MM-29 review.
    'a negative amount' => [function ($f) {
        $f['ingredients'][0]['amount'] = -1;

        return $f;
    }],
    'an amount of 0.001' => [function ($f) {
        $f['ingredients'][0]['amount'] = 0.001;

        return $f;
    }],
    '81 ingredients' => [fn ($f) => [...$f, 'ingredients' => manyRows(81)]],
    '21 prep steps' => [fn ($f) => [...$f, 'prep_steps' => array_fill(0, 21, ['description' => 'Stir', 'hours_ahead' => 0])]],
    '61 bulk packs' => [fn ($f) => [...$f, 'bulk_packs' => array_map(fn ($i) => 'Pack '.$i, range(1, 61))]],
    'a kid off-ramp that is not text' => [fn ($f) => [...$f, 'kid_off_ramp' => ['Plain']]],
    'a null hours_ahead' => [fn ($f) => [...$f, 'prep_steps' => [['description' => 'Soak', 'hours_ahead' => null]]]],
    'a negative hours_ahead' => [fn ($f) => [...$f, 'prep_steps' => [['description' => 'Soak', 'hours_ahead' => -1]]]],
    'waiting_on_household as a string' => [fn ($f) => [...$f, 'waiting_on_household' => 'cookable_by']],
    'a blank pack name' => [fn ($f) => [...$f, 'bulk_packs' => ['  ']]],
    'null waiting_on_household' => [fn ($f) => [...$f, 'waiting_on_household' => null]],
    'null bulk_packs' => [fn ($f) => [...$f, 'bulk_packs' => null]],
    'null prep_steps' => [fn ($f) => [...$f, 'prep_steps' => null]],
    'a name over 120 only with its spaces' => [fn ($f) => [...$f, 'name' => ' '.str_repeat('a', 120)]],
    'a name that is a no-break space' => [fn ($f) => [...$f, 'name' => "\u{00A0}"]],
    'a name with a control character' => [fn ($f) => [...$f, 'name' => "Chili\u{0007}"]],
    'an ingredient name with a newline' => [function ($f) {
        $f['ingredients'][0]['name'] = "Beef\nmince";

        return $f;
    }],
    // Added in MM-28: the bulk mark on a row.
    'a bulk mark as text' => [function ($f) {
        $f['ingredients'][0]['bulk_pack'] = 'yes';

        return $f;
    }],
    'a null bulk mark' => [function ($f) {
        $f['ingredients'][0]['bulk_pack'] = null;

        return $f;
    }],
    'a bulk mark as a pack name' => [function ($f) {
        $f['ingredients'][0]['bulk_pack'] = 'Chicken thighs';

        return $f;
    }],
    // Added in MM-50: how to cook it.
    'cooking steps as one text' => [fn ($f) => [...$f, 'cook_steps' => 'Fry it.']],
    'null cook_steps' => [fn ($f) => [...$f, 'cook_steps' => null]],
    'a blank cooking step' => [fn ($f) => [...$f, 'cook_steps' => ['Fry it.', ' ']]],
    'a cooking step over two lines' => [fn ($f) => [...$f, 'cook_steps' => ["Fry it.\nEat it."]]],
    'a cooking step of 501' => [fn ($f) => [...$f, 'cook_steps' => [str_repeat('a', 501)]]],
    'a cooking step like a prep step' => [fn ($f) => [...$f, 'cook_steps' => [['description' => 'Fry it']]]],
    '41 cooking steps' => [fn ($f) => [...$f, 'cook_steps' => array_fill(0, 41, 'Stir.')]],
    // Added in MM-47: a health rating.
    'a rating that is not one' => [fn ($f) => [...$f, 'healthiness' => 'very healthy']],
    'a rating with a capital' => [fn ($f) => [...$f, 'healthiness' => 'Healthy']],
    'an empty rating' => [fn ($f) => [...$f, 'healthiness' => '']],
    'a rating as a number' => [fn ($f) => [...$f, 'healthiness' => 3]],
    'a rating left to the household' => [fn ($f) => [...$f, 'waiting_on_household' => ['cookable_by', 'healthiness']]],
]);

/**
 * @return array<int, array<string, mixed>>
 */
function manyRows(int $count): array
{
    return array_map(
        fn (int $i): array => ['name' => 'Thing '.$i, 'amount' => null, 'unit' => null, 'store_section' => null, 'pantry_basic' => false],
        range(1, $count),
    );
}

/*
 * The direction MM-32's contract tests lean on: a file the agent has checked
 * against its copy of the schema uploads. So whatever the schema accepts, the
 * reader accepts — over the edges where the two are most likely to part.
 */
it('accepts what the schema accepts', function (callable $change) {
    $json = theExampleWith($change);

    expect(schemaAccepts($json))->toBeTrue('the schema refused it, so this case proves nothing')
        ->and(readerAccepts($json))->toBeTrue();
})->with([
    'only the required fields' => [fn ($f) => ['format' => $f['format'], 'name' => $f['name'], 'cookable_by' => 'me', 'effort_tier' => '15_min_chaos', 'ingredients' => $f['ingredients']]],
    'a cook and tier left out while waiting' => [function ($f) {
        unset($f['cookable_by'], $f['effort_tier']);

        return [...$f, 'waiting_on_household' => ['cookable_by', 'effort_tier']];
    }],
    'a suggestion for a waiting field' => [fn ($f) => [...$f, 'waiting_on_household' => ['cookable_by', 'effort_tier', 'kid_off_ramp']]],
    'a name of exactly 120' => [fn ($f) => [...$f, 'name' => str_repeat('a', 120)]],
    'a name with accents and an inner double space' => [fn ($f) => [...$f, 'name' => 'Crème  brûlée']],
    'a name with spaces at the ends' => [fn ($f) => [...$f, 'name' => '  Fajitas  ']],
    'empty lists' => [fn ($f) => [...$f, 'waiting_on_household' => [], 'bulk_packs' => [], 'prep_steps' => []]],
    'null source and kid off-ramp' => [fn ($f) => [...$f, 'source' => null, 'kid_off_ramp' => null]],
    'an empty source' => [fn ($f) => [...$f, 'source' => '']],
    'a kid off-ramp over two lines' => [fn ($f) => [...$f, 'kid_off_ramp' => "Plain chicken.\nNo peppers."]],
    'the smallest and largest amounts' => [function ($f) {
        $f['ingredients'][0]['amount'] = 0.01;
        $f['ingredients'][1]['amount'] = 999999.99;

        return $f;
    }],
    'an amount guessed false' => [function ($f) {
        $f['ingredients'][0]['amount_guessed'] = false;

        return $f;
    }],
    'a store section of any text' => [function ($f) {
        $f['ingredients'][0]['store_section'] = 'Aisle 7 (back wall)';

        return $f;
    }],
    'a blank store section' => [function ($f) {
        $f['ingredients'][0]['store_section'] = '';

        return $f;
    }],
    'hours at 0, 168 and 24.0' => [fn ($f) => [...$f, 'prep_steps' => [['description' => 'A', 'hours_ahead' => 0], ['description' => 'B', 'hours_ahead' => 168], ['description' => 'C', 'hours_ahead' => 24.0]]]],
    // Added in MM-28: the bulk mark on a row.
    'a row marked bulk, and no bulk_packs' => [function ($f) {
        unset($f['bulk_packs']);
        $f['ingredients'][0]['bulk_pack'] = true;

        return $f;
    }],
    'a row marked bulk that bulk_packs also lists' => [function ($f) {
        $f['ingredients'][0]['bulk_pack'] = true;

        return [...$f, 'bulk_packs' => [$f['ingredients'][0]['name']]];
    }],
    'a bulk mark false' => [function ($f) {
        $f['ingredients'][1]['bulk_pack'] = false;

        return $f;
    }],
    'a pantry basic with no amount marked bulk' => [function ($f) {
        $f['ingredients'][9]['bulk_pack'] = true;

        return $f;
    }],
    'two rows of one name in two units, both marked' => [function ($f) {
        $f['ingredients'][0]['bulk_pack'] = true;
        $f['ingredients'][] = [...$f['ingredients'][0], 'amount' => 500, 'unit' => 'g'];

        return $f;
    }],
    // Added in MM-50: how to cook it.
    'no cook_steps' => [function ($f) {
        unset($f['cook_steps']);

        return $f;
    }],
    'empty cook_steps' => [fn ($f) => [...$f, 'cook_steps' => []]],
    'one cooking step, a reminder' => [fn ($f) => [...$f, 'cook_steps' => ['Fry it, wrap it.']]],
    '40 cooking steps of 500' => [fn ($f) => [...$f, 'cook_steps' => array_fill(0, 40, str_repeat('é', 500))]],
    'a cooking step that is only a number' => [fn ($f) => [...$f, 'cook_steps' => ['1.', 'Fry it.']]],
    // Added in MM-47: a health rating.
    'rated healthy' => [fn ($f) => [...$f, 'healthiness' => 'healthy']],
    'rated medium' => [fn ($f) => [...$f, 'healthiness' => 'medium']],
    'rated unhealthy' => [fn ($f) => [...$f, 'healthiness' => 'unhealthy']],
    'no rating' => [function ($f) {
        unset($f['healthiness']);

        return $f;
    }],
    'a null rating' => [fn ($f) => [...$f, 'healthiness' => null]],
    '80 ingredients, 20 steps, 60 packs' => [fn ($f) => [...$f, 'ingredients' => manyRows(80), 'prep_steps' => array_map(fn ($i) => ['description' => 'Step '.$i, 'hours_ahead' => 0], range(1, 20)), 'bulk_packs' => array_map(fn ($i) => 'Pack '.$i, range(1, 60))]],
]);

it('leaves three rules to the reader, the ones the spec lists as "the upload also checks"', function (callable $change) {
    $json = theExampleWith($change);

    expect(schemaAccepts($json))->toBeTrue()
        ->and(readerAccepts($json))->toBeFalse();
})->with([
    'three decimal places' => [function ($f) {
        $f['ingredients'][0]['amount'] = 1.005;

        return $f;
    }],
    'the same ingredient and unit twice' => [function ($f) {
        $f['ingredients'][] = $f['ingredients'][1];

        return $f;
    }],
    'the same bulk pack twice' => [fn ($f) => [...$f, 'bulk_packs' => ['Chicken thighs', 'chicken THIGHS']]],
]);

/*
 * The spec is what the household pastes into Claude, so its lists must be the
 * app's: a unit added to the code and not to the agent's instructions would be a
 * unit the agent never uses, and one removed would be refused on upload.
 */

it('lists exactly the app\'s units, in the field list and in the agent\'s instructions', function () {
    $spec = repoFile('docs/recipe-file-format.md');
    $units = implode(', ', RecipeFileFormat::UNITS);

    // The "Allowed values" list, wrapped over lines and in backticks.
    preg_match('/\*\*Units \(`unit`\)\.\*\*.*?\n\n(.*?)\n\n/s', $spec, $allowed);
    expect(preg_replace('/\s+/', ' ', str_replace('`', '', $allowed[1] ?? '')))->toBe($units);

    // The agent block.
    preg_match('/"unit" must be one of: (.*?)\.\n/s', $spec, $agent);
    expect(preg_replace('/\s+/', ' ', $agent[1] ?? ''))->toBe($units);
});

it('shows the committed example in the spec, as it is', function () {
    preg_match('/## A complete example.*?```json\n(.*?)```/s', repoFile('docs/recipe-file-format.md'), $example);

    expect($example[1] ?? '')->toBe(repoFile('docs/examples/recipe.json'));
});

it('names the effort tiers, cooks, health ratings and waitable fields the app has', function () {
    $spec = repoFile('docs/recipe-file-format.md');

    foreach ([...RecipeFileFormat::effortTiers(), ...RecipeFileFormat::cooks(), ...RecipeFileFormat::healthRatings(), ...RecipeFileFormat::WAITABLE] as $value) {
        expect($spec)->toContain('"'.$value.'"');
    }

    expect($spec)->toContain(RecipeFileFormat::FORMAT);
});
