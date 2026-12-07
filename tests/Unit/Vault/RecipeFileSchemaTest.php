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

it('names the effort tiers, cooks and waitable fields the app has', function () {
    $spec = repoFile('docs/recipe-file-format.md');

    foreach ([...RecipeFileFormat::effortTiers(), ...RecipeFileFormat::cooks(), ...RecipeFileFormat::WAITABLE] as $value) {
        expect($spec)->toContain('"'.$value.'"');
    }

    expect($spec)->toContain(RecipeFileFormat::FORMAT);
});
