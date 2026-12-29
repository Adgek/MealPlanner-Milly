<?php

use App\Vault\CookingSteps;
use App\Vault\RecipeFile\RecipeFileFormat;
use App\Vault\RecipeFile\RecipeFileReader;
use App\Vault\RecipeFile\RecipeFileRefused;
use App\Vault\RecipeRules;
use Opis\JsonSchema\Validator;

/*
 * The contract between the app and the household's recipe agent (MM-32).
 *
 * The agent is the Claude skill in tools/recipe-agent/. In use, the two never
 * talk: the agent writes a file, the household uploads it. So the only thing
 * keeping them in step is this test, and it fails when they part:
 *
 *   - the agent's copy of the schema is the app's, byte for byte;
 *   - the agent's instructions name every field and allowed value the app has,
 *     and the spec's "Instructions for the recipe agent" block is the agent's
 *     rules file word for word;
 *   - every sample the agent wrote from a real recipe uploads through the app's
 *     own reader (RecipeFileReader), not a look-alike;
 *   - the agent's own checker (scripts/check_recipe.py) refuses what the reader
 *     refuses and accepts what it accepts, so "the checker says OK" means "it
 *     uploads";
 *   - the shared ingredient names are names the app takes.
 *
 * The rule (docs/decisions.md, "What MM-32 added"): a format change updates the
 * agent in the same commit, and these tests are what force it.
 *
 * Plain PHP: no database, no framework (AGENTS.md). The checker is run with
 * python3, which the app image carries for this test.
 */

function agentPath(string $path = ''): string
{
    return dirname(__DIR__, 3).'/tools/recipe-agent'.($path === '' ? '' : '/'.$path);
}

function appPath(string $path): string
{
    return dirname(__DIR__, 3).'/'.$path;
}

function readOrFail(string $path): string
{
    expect(is_file($path))->toBeTrue("missing: {$path}");

    return (string) file_get_contents($path);
}

/**
 * @return array<int, string>
 */
function agentExamples(): array
{
    $files = glob(agentPath('examples/*.json')) ?: [];
    sort($files);

    return $files;
}

/**
 * What the app's own reader says of a file: null when it would upload, or the
 * problems it lists.
 */
function appRefusal(string $json): ?string
{
    try {
        (new RecipeFileReader)->read($json);
    } catch (RecipeFileRefused $refused) {
        return $refused->getMessage();
    }

    return null;
}

/**
 * Run the agent's checker over files, and return its exit code and output.
 *
 * @param  array<int, string>  $paths
 * @return array{0: int, 1: string}
 */
function runChecker(array $paths): array
{
    $command = 'python3 '.escapeshellarg(agentPath('scripts/check_recipe.py')).' '
        .implode(' ', array_map('escapeshellarg', $paths)).' 2>&1';
    exec($command, $output, $code);

    return [$code, implode("\n", $output)];
}

/**
 * Whether the agent's checker passes one file's text (warnings allowed).
 */
function checkerAccepts(string $json): bool
{
    $path = tempnam(sys_get_temp_dir(), 'recipe-agent-').'.json';
    file_put_contents($path, $json);

    try {
        [$code, $output] = runChecker([$path]);
    } finally {
        @unlink($path);
    }

    // 0 passes, 1 refuses; anything else is the checker itself failing (no
    // python3, or a schema keyword it doesn't know), and that is a failure here.
    expect($code)->toBeIn([0, 1], "the checker did not run:\n".$output);

    return $code === 0;
}

/**
 * The agent's ingredient names, parsed from its table.
 *
 * @return array<int, array{name: string, section: string, pantry: string, aliases: array<int, string>}>
 */
function agentIngredientNames(): array
{
    $rows = [];
    foreach (explode("\n", readOrFail(agentPath('reference/ingredient-names.md'))) as $line) {
        if (! preg_match('/^\|(.+)\|\s*$/', $line, $match)) {
            continue;
        }
        $cells = array_map('trim', explode('|', $match[1]));
        if (count($cells) !== 4 || $cells[0] === 'Name' || str_starts_with($cells[0], '-')) {
            continue;
        }
        $rows[] = [
            'name' => $cells[0],
            'section' => $cells[1],
            'pantry' => $cells[2],
            'aliases' => $cells[3] === '' ? [] : array_map('trim', explode(',', $cells[3])),
        ];
    }

    return $rows;
}

// --- The schema ----------------------------------------------------------------

it('carries the app\'s schema byte for byte', function () {
    $copy = readOrFail(agentPath('reference/recipe-file.schema.json'));

    expect($copy)->toBe(readOrFail(appPath('docs/recipe-file.schema.json')))
        ->and($copy)->toBe(RecipeFileFormat::schemaJson());
});

// --- The instructions ----------------------------------------------------------

it('names every field and allowed value of the format in its instructions', function (string $value) {
    $instructions = readOrFail(agentPath('SKILL.md'))."\n".readOrFail(agentPath('reference/rules.md'));

    expect($instructions)->toContain('"'.$value.'"');
})->with(function () {
    $values = [
        RecipeFileFormat::FORMAT,
        ...RecipeFileFormat::FIELDS,
        ...RecipeFileFormat::INGREDIENT_FIELDS,
        ...RecipeFileFormat::PREP_STEP_FIELDS,
        ...RecipeFileFormat::cooks(),
        ...RecipeFileFormat::effortTiers(),
        ...RecipeFileFormat::healthRatings(),
        ...RecipeFileFormat::WAITABLE,
    ];

    return array_combine($values, $values);
});

it('lists exactly the app\'s units in its rules', function () {
    preg_match('/"unit" must be one of: (.*?)\.\n/s', readOrFail(agentPath('reference/rules.md')), $listed);

    expect(preg_replace('/\s+/', ' ', $listed[1] ?? ''))->toBe(implode(', ', RecipeFileFormat::UNITS));
});

it('gives a Claude project the same rules as the skill, in the spec\'s agent block', function () {
    preg_match('/## Instructions for the recipe agent.*?~~~text\n(.*?)~~~/s', readOrFail(appPath('docs/recipe-file-format.md')), $block);

    expect($block[1] ?? '')->toBe(readOrFail(agentPath('reference/rules.md')));
});

it('is a skill Claude can load: a name and a description up front', function () {
    $skill = readOrFail(agentPath('SKILL.md'));

    expect($skill)->toMatch('/\A---\nname: [a-z0-9-]+\ndescription: .{20,1024}\n---\n/s');
});

it('stays self-contained: nothing in the skill reaches for the app', function () {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(agentPath(), FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        $text = (string) file_get_contents($file->getPathname());
        $where = substr($file->getPathname(), strlen(agentPath()) + 1);

        // The schema is the app's own text (it names the artisan command that
        // generates it), checked byte for byte above.
        if ($where === 'reference/recipe-file.schema.json') {
            continue;
        }

        expect($file->getExtension())->not->toBe('php', "{$where}: the skill has no PHP")
            ->and($text)->not->toMatch('#localhost|127\.0\.0\.1|:80\d\d\b|/recipes/upload|artisan#', "{$where} reaches for the app");
    }
});

// --- The samples ---------------------------------------------------------------

it('keeps samples made from real recipes: a video, a web page and a pasted one', function () {
    $examples = agentExamples();
    $sources = array_map(fn (string $path): string => (string) json_decode((string) file_get_contents($path), true)['source'], $examples);

    expect(count($examples))->toBeGreaterThanOrEqual(3)
        ->and(array_filter($sources, fn (string $s): bool => str_starts_with($s, 'YouTube: https://')))->not->toBeEmpty()
        ->and(array_filter($sources, fn (string $s): bool => str_starts_with($s, 'https://')))->not->toBeEmpty()
        ->and(array_filter($sources, fn (string $s): bool => str_starts_with($s, 'Pasted')))->not->toBeEmpty();

    // Each sample says what it was made from, so it can be made again.
    $index = readOrFail(agentPath('examples/README.md'));
    foreach ($examples as $path) {
        expect($index)->toContain(basename($path));
    }
});

it('writes samples that upload, through the app\'s own reader', function (string $path) {
    $json = readOrFail($path);

    expect(appRefusal($json))->toBeNull();

    $validator = new Validator;
    expect($validator->validate(json_decode($json), readOrFail(appPath('docs/recipe-file.schema.json')))->isValid())->toBeTrue();
})->with(fn () => array_combine(array_map('basename', agentExamples()), agentExamples()));

it('always fills in the source and leaves the cook to the household', function (string $path) {
    $file = json_decode(readOrFail($path), true);

    expect(trim((string) ($file['source'] ?? '')))->not->toBe('')
        ->and($file['cookable_by'] ?? null)->toBeNull()
        ->and($file['waiting_on_household'] ?? [])->toContain('cookable_by', 'kid_off_ramp');
})->with(fn () => array_combine(array_map('basename', agentExamples()), agentExamples()));

it('says how to cook every sample, without numbering the steps itself', function (string $path) {
    $steps = json_decode(readOrFail($path), true)['cook_steps'] ?? [];

    expect($steps)->not->toBeEmpty()
        ->and(CookingSteps::fromText(implode("\n", $steps)))->toBe($steps);
})->with(fn () => array_combine(array_map('basename', agentExamples()), agentExamples()));

it('calls a burger unhealthy, in the rules and in the example the agent is given', function () {
    // The household's call: by ingredients alone the guide made a cheeseburger medium.
    $example = json_decode(file_get_contents(dirname(__DIR__, 3).'/docs/examples/recipe-from-a-video.json'), true);

    expect(file_get_contents(dirname(__DIR__, 3).'/tools/recipe-agent/reference/rules.md'))->toContain('"unhealthy": a burger')
        ->and($example['name'])->toBe('Smash Burgers')
        ->and($example['healthiness'])->toBe('unhealthy');
});

it('rates every sample, and leaves none of the ratings to the household', function (string $path) {
    $file = json_decode(readOrFail($path), true);

    expect($file['healthiness'] ?? null)->toBeIn(RecipeFileFormat::healthRatings())
        ->and($file['waiting_on_household'])->not->toContain('healthiness');
})->with(fn () => array_combine(array_map('basename', agentExamples()), agentExamples()));

it('uses the shared ingredient names in its samples', function (string $path) {
    $aliases = [];
    foreach (agentIngredientNames() as $row) {
        foreach ($row['aliases'] as $alias) {
            $aliases[mb_strtolower($alias)] = $row['name'];
        }
    }

    foreach (json_decode(readOrFail($path), true)['ingredients'] as $ingredient) {
        $said = mb_strtolower($ingredient['name']);
        expect($aliases)->not->toHaveKey($said, "\"{$ingredient['name']}\" should be \"".($aliases[$said] ?? '').'"');
    }
})->with(fn () => array_combine(array_map('basename', agentExamples()), agentExamples()));

it('tags only the bulk packs the household keeps, on rows named like them', function (string $path) {
    preg_match_all('/^- (.+)$/m', readOrFail(agentPath('bulk-packs.md')), $kept);
    $kept = array_map('mb_strtolower', $kept[1]);
    $file = json_decode(readOrFail($path), true);

    // The way the rules ask for it (MM-28's row mark), and nothing in the list.
    expect($file['bulk_packs'] ?? [])->toBe([]);

    foreach ($file['ingredients'] as $row) {
        if (($row['bulk_pack'] ?? false) === true) {
            expect($kept)->toContain(mb_strtolower($row['name']));
        }
    }
})->with(fn () => array_combine(array_map('basename', agentExamples()), agentExamples()));

// --- The checker ---------------------------------------------------------------

it('has python3 to run the agent\'s checker with', function () {
    exec('python3 --version 2>&1', $output, $code);

    expect($code)->toBe(0, 'python3 is missing: the app image carries it since MM-32. Run `docker compose build`.');
});

it('passes every sample in its own checker', function () {
    [$code, $output] = runChecker(agentExamples());

    expect($code)->toBe(0, $output);
});

/**
 * The first sample, decoded, with a change: the checker and the reader must say
 * the same of it.
 *
 * @param  callable(array<string, mixed>): array<string, mixed>  $change
 */
function aSampleWith(callable $change): string
{
    return (string) json_encode($change(json_decode(readOrFail(agentExamples()[0]), true)), JSON_UNESCAPED_UNICODE);
}

it('refuses what the app refuses', function (callable $change) {
    $json = aSampleWith($change);

    expect(appRefusal($json))->not->toBeNull('the app accepts this, so the case proves nothing')
        ->and(checkerAccepts($json))->toBeFalse();
})->with([
    'another format' => [fn ($f) => [...$f, 'format' => 'milly-recipe/2']],
    'no name' => [function ($f) {
        unset($f['name']);

        return $f;
    }],
    'a name that is only a no-break space' => [fn ($f) => [...$f, 'name' => "\u{00A0}"]],
    'a name with a newline' => [fn ($f) => [...$f, 'name' => "Steak\nGyros"]],
    'a name of 121' => [fn ($f) => [...$f, 'name' => str_repeat('a', 121)]],
    'an invented cook' => [fn ($f) => [...$f, 'cookable_by' => 'grandma']],
    'no cook, not waiting' => [fn ($f) => [...$f, 'waiting_on_household' => ['kid_off_ramp']]],
    'no tier, not waiting' => [function ($f) {
        unset($f['effort_tier']);

        return [...$f, 'waiting_on_household' => ['cookable_by']];
    }],
    'a tier that is not one' => [fn ($f) => [...$f, 'effort_tier' => '45_min']],
    'a field waiting twice' => [fn ($f) => [...$f, 'waiting_on_household' => ['cookable_by', 'cookable_by']]],
    'an unknown field' => [fn ($f) => [...$f, 'serves' => 4]],
    'null for a list' => [fn ($f) => [...$f, 'prep_steps' => null]],
    'no ingredients' => [fn ($f) => [...$f, 'ingredients' => []]],
    'a unit that is not one' => [function ($f) {
        $f['ingredients'][0]['unit'] = 'handful';

        return $f;
    }],
    'an amount as text' => [function ($f) {
        $f['ingredients'][0]['amount'] = '1 1/2';

        return $f;
    }],
    'an amount of zero' => [function ($f) {
        $f['ingredients'][0]['amount'] = 0;

        return $f;
    }],
    'a unit with no amount' => [function ($f) {
        $f['ingredients'][0]['amount'] = null;

        return $f;
    }],
    'a guess with no amount' => [function ($f) {
        $f['ingredients'][0]['amount'] = null;
        $f['ingredients'][0]['unit'] = null;
        $f['ingredients'][0]['amount_guessed'] = true;

        return $f;
    }],
    'an ingredient with no store_section key' => [function ($f) {
        unset($f['ingredients'][0]['store_section']);

        return $f;
    }],
    'an unknown ingredient field' => [function ($f) {
        $f['ingredients'][0]['notes'] = 'finely chopped';

        return $f;
    }],
    'a prep step a week and an hour ahead' => [fn ($f) => [...$f, 'prep_steps' => [['description' => 'Marinate', 'hours_ahead' => 169]]]],
    'a prep step half an hour ahead' => [fn ($f) => [...$f, 'prep_steps' => [['description' => 'Marinate', 'hours_ahead' => 0.5]]]],
    '81 ingredients' => [fn ($f) => [...$f, 'ingredients' => array_map(fn ($i) => ['name' => 'Thing '.$i, 'amount' => null, 'unit' => null, 'store_section' => null, 'pantry_basic' => false], range(1, 81))]],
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
    // The three the schema can't say, which the checker has to know itself.
    'three decimal places' => [function ($f) {
        $f['ingredients'][0]['amount'] = 1.005;

        return $f;
    }],
    'the same ingredient and unit twice' => [function ($f) {
        $f['ingredients'][] = [...$f['ingredients'][0], 'name' => mb_strtoupper($f['ingredients'][0]['name']).'  '];

        return $f;
    }],
    'the same bulk pack twice' => [fn ($f) => [...$f, 'bulk_packs' => ['Crème fraîche', 'CREME FRAICHE']]],
]);

it('accepts what the app accepts', function (callable $change) {
    $json = aSampleWith($change);

    expect(appRefusal($json))->toBeNull()
        ->and(checkerAccepts($json))->toBeTrue();
})->with([
    'as it is' => [fn ($f) => $f],
    'a cook given' => [fn ($f) => [...$f, 'cookable_by' => 'both', 'waiting_on_household' => ['kid_off_ramp']]],
    'a name with accents and spaces at the ends' => [fn ($f) => [...$f, 'name' => '  Crème  brûlée ']],
    'a name of exactly 120' => [fn ($f) => [...$f, 'name' => str_repeat('a', 120)]],
    'the same ingredient in two units' => [function ($f) {
        $f['ingredients'][] = [...$f['ingredients'][0], 'unit' => 'kg', 'amount' => 1];

        return $f;
    }],
    'the smallest and largest amounts' => [function ($f) {
        $f['ingredients'][0]['amount'] = 0.01;
        $f['ingredients'][1]['amount'] = 999999.99;

        return $f;
    }],
    'two decimals that floats round badly' => [function ($f) {
        $f['ingredients'][0]['amount'] = 0.29;
        $f['ingredients'][1]['amount'] = 1.15;

        return $f;
    }],
    'a whole number written with a point' => [function ($f) {
        $f['ingredients'][0]['amount'] = 2.0;

        return $f;
    }],
    'prep steps at 0 and 168 hours' => [fn ($f) => [...$f, 'prep_steps' => [['description' => 'A', 'hours_ahead' => 0], ['description' => 'B', 'hours_ahead' => 168]]]],
    'a kid off-ramp over two lines' => [fn ($f) => [...$f, 'kid_off_ramp' => "Plain steak.\nNo jalapeño."]],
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
]);

it('is stricter than the app about the source: the agent always fills it in', function (mixed $source) {
    $json = aSampleWith(fn ($f) => [...$f, 'source' => $source]);

    expect(appRefusal($json))->toBeNull()
        ->and(checkerAccepts($json))->toBeFalse();
})->with(['empty' => '', 'blank' => '   ', 'null' => null]);

it('is stricter than the app about the health rating: the agent always gives one', function (callable $change) {
    $json = aSampleWith($change);

    expect(appRefusal($json))->toBeNull()
        ->and(checkerAccepts($json))->toBeFalse();
})->with([
    'left out' => [function ($f) {
        unset($f['healthiness']);

        return $f;
    }],
    'null' => [fn ($f) => [...$f, 'healthiness' => null]],
]);

// --- The shared ingredient names ----------------------------------------------

it('keeps a short list of ingredient names the app takes', function () {
    $rows = agentIngredientNames();
    $sections = ['Produce', 'Meat', 'Seafood', 'Dairy', 'Bakery', 'Frozen', 'Pantry', 'Dry goods'];
    $seen = [];

    expect(count($rows))->toBeGreaterThan(50);

    foreach ($rows as $row) {
        $key = mb_strtolower($row['name']);
        expect($seen)->not->toHaveKey($key, "\"{$row['name']}\" is listed twice")
            ->and(RecipeRules::tidyText($row['name']))->toBe($row['name'])
            ->and(mb_strlen($row['name']))->toBeLessThanOrEqual(RecipeRules::NAME_MAX)
            ->and($row['section'])->toBeIn($sections)
            ->and($row['pantry'])->toBeIn(['yes', 'no']);
        $seen[$key] = true;
    }

    foreach ($rows as $row) {
        foreach ($row['aliases'] as $alias) {
            expect($seen)->not->toHaveKey(mb_strtolower($alias), "\"{$alias}\" is both a name and another name's alias");
        }
    }
});
