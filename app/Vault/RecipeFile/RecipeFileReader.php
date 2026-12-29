<?php

namespace App\Vault\RecipeFile;

use App\Enums\CookableBy;
use App\Enums\EffortTier;
use App\Enums\Healthiness;
use App\Support\ListedOnce;
use App\Vault\CookingSteps;
use App\Vault\RecipeRules;
use JsonException;
use stdClass;

/**
 * Reads a recipe file (MM-29) into a RecipeDraft, or refuses it with every
 * problem at once.
 *
 * The one parser and validator for recipe files: the upload on /recipes calls
 * it, and so would any import a later ticket adds, rather than writing it
 * twice. It reads plain text and returns plain values, with no database and no
 * framework, so every rule is a unit test (tests/Unit/Vault/RecipeFileReaderTest).
 *
 * The rules are the recipe editor's (RecipeRules), plus three the editor has no
 * need of, because a person typing is not an agent guessing:
 *
 *   - **units come from a closed list** (RecipeFileFormat::UNITS), so the
 *     grocery list's merge, which matches units by spelling, keeps working;
 *   - **an amount and a unit come together or not at all**: "lb" with no amount
 *     is not a thing to buy, and "3" with no unit merges with nothing;
 *   - **unknown fields are refused**, so a typo ("ammount") is said rather than
 *     quietly dropped.
 *
 * What it cannot know — whether the name is already in the vault, which packs
 * the household already keeps — is RecipeFileImport's.
 */
final class RecipeFileReader
{
    /** @var array<int, string> */
    private array $problems = [];

    /**
     * @throws RecipeFileRefused
     */
    public function read(string $text): RecipeDraft
    {
        $this->problems = [];

        $file = $this->decode($text);

        // The fields left to the household decide whether a missing cook or tier
        // is a problem, so they are read first and said in their own place.
        $waitingProblems = [];
        $waiting = $this->waiting($file, $waitingProblems);

        $this->checkFormat($file);

        $name = $this->text($file, 'name', 'name', RecipeRules::NAME_MAX, required: 'Give the recipe a name.', type: 'should be text.', name: true);
        $source = $this->text($file, 'source', 'source', RecipeRules::SOURCE_MAX, type: 'should be text, like "https://…" or "YouTube: …".');
        $cookableBy = $this->choice($file, 'cookable_by', RecipeFileFormat::cooks(), 'a cook', $waiting);
        $effortTier = $this->choice($file, 'effort_tier', RecipeFileFormat::effortTiers(), 'an effort tier', $waiting);
        $healthiness = $this->choice($file, 'healthiness', RecipeFileFormat::healthRatings(), 'a health rating', optional: true);
        $kidOffRamp = $this->text($file, 'kid_off_ramp', 'kid_off_ramp', RecipeRules::KID_OFF_RAMP_MAX, type: 'should be text.');

        array_push($this->problems, ...$waitingProblems);

        $bulkPacks = $this->bulkPacks($file);
        $ingredients = $this->ingredients($file);
        $prepSteps = $this->prepSteps($file);
        $cookSteps = $this->cookSteps($file);

        foreach (array_keys($file) as $field) {
            if (! in_array($field, RecipeFileFormat::FIELDS, true)) {
                $this->problems[] = sprintf(
                    '%s: not a field a recipe file has. The fields are: %s.',
                    $field,
                    implode(', ', RecipeFileFormat::FIELDS),
                );
            }
        }

        if ($this->problems !== []) {
            throw new RecipeFileRefused($this->problems, $name);
        }

        return new RecipeDraft(
            name: (string) $name,
            cookableBy: $cookableBy === null ? null : CookableBy::from($cookableBy),
            effortTier: $effortTier === null ? null : EffortTier::from($effortTier),
            kidOffRamp: $kidOffRamp,
            source: $source,
            waitingOnHousehold: $waiting,
            bulkPacks: $bulkPacks,
            ingredients: $ingredients,
            prepSteps: $prepSteps,
            cookSteps: $cookSteps,
            healthiness: $healthiness === null ? null : Healthiness::from($healthiness),
        );
    }

    /**
     * The file as one object's fields, or a refusal that it is not one.
     *
     * Decoded with objects kept as objects, because a JSON list and a JSON object
     * both become a PHP array otherwise, and "[1, 2]" is not a recipe.
     *
     * @return array<string, mixed>
     */
    private function decode(string $text): array
    {
        if (strlen($text) > RecipeFileFormat::MAX_BYTES) {
            throw new RecipeFileRefused([sprintf(
                'The file is bigger than one recipe needs (over %d KB). Is it the right file?',
                intdiv(RecipeFileFormat::MAX_BYTES, 1024),
            )]);
        }

        // A byte-order mark, which some editors put at the start of a UTF-8 file.
        if (str_starts_with($text, "\u{FEFF}")) {
            $text = substr($text, 3);
        }

        try {
            $decoded = json_decode($text, false, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $failure) {
            throw new RecipeFileRefused([sprintf(
                'The file is not JSON (%s). A recipe file is one JSON object.',
                $failure->getMessage(),
            )]);
        }

        if (! $decoded instanceof stdClass) {
            throw new RecipeFileRefused(['The file is JSON, but not one object. A recipe file is one JSON object, starting with {.']);
        }

        return get_object_vars($decoded);
    }

    /**
     * @param  array<string, mixed>  $file
     */
    private function checkFormat(array $file): void
    {
        if (! array_key_exists('format', $file)) {
            $this->problems[] = sprintf('format: missing. A recipe file says "format": "%s".', RecipeFileFormat::FORMAT);

            return;
        }

        if ($file['format'] !== RecipeFileFormat::FORMAT) {
            $this->problems[] = sprintf(
                'format: %s is not a format this app reads. Use "%s".',
                $this->shown($file['format']),
                RecipeFileFormat::FORMAT,
            );
        }
    }

    /**
     * The fields left to the household, in RecipeFileFormat::WAITABLE's order.
     *
     * @param  array<string, mixed>  $file
     * @param  array<int, string>  $problems
     * @return array<int, string>
     */
    private function waiting(array $file, array &$problems): array
    {
        if (! array_key_exists('waiting_on_household', $file)) {
            return [];
        }

        $listed = $file['waiting_on_household'];

        if ($listed === null) {
            $problems[] = 'waiting_on_household: should be a list. Use [] for none.';

            return [];
        }

        if (! is_array($listed)) {
            $problems[] = 'waiting_on_household: should be a list, like ["cookable_by"].';

            return [];
        }

        $seen = [];

        foreach ($listed as $index => $field) {
            $path = "waiting_on_household[{$index}]";

            if (! is_string($field) || ! in_array($field, RecipeFileFormat::WAITABLE, true)) {
                $problems[] = sprintf(
                    '%s: %s cannot wait for the household. Only %s can.',
                    $path,
                    $this->shown($field),
                    $this->either(RecipeFileFormat::WAITABLE),
                );

                continue;
            }

            if (isset($seen[$field])) {
                $problems[] = sprintf('%s: "%s" is listed twice.', $path, $field);

                continue;
            }

            $seen[$field] = true;
        }

        return array_values(array_filter(RecipeFileFormat::WAITABLE, fn (string $field): bool => isset($seen[$field])));
    }

    /**
     * One of a fixed set of values, or null when the household is to choose it, or
     * when it is optional and the file doesn't say.
     *
     * @param  array<string, mixed>  $file
     * @param  array<int, string>  $allowed
     * @param  array<int, string>  $waiting
     */
    private function choice(array $file, string $field, array $allowed, string $what, array $waiting = [], bool $optional = false): ?string
    {
        $value = $file[$field] ?? null;

        if ($value === null) {
            if (! $optional && ! in_array($field, $waiting, true)) {
                $this->problems[] = sprintf(
                    '%s: missing. Use %s, or list "%s" in waiting_on_household for the household to fill in.',
                    $field,
                    $this->either($allowed),
                    $field,
                );
            }

            return null;
        }

        if (! is_string($value) || ! in_array($value, $allowed, true)) {
            $this->problems[] = sprintf('%s: %s is not %s. Use %s.', $field, $this->shown($value), $what, $this->either($allowed));

            return null;
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $file
     * @return array<int, string>
     */
    private function bulkPacks(array $file): array
    {
        if (! array_key_exists('bulk_packs', $file)) {
            return [];
        }

        $listed = $file['bulk_packs'];

        if ($listed === null) {
            $this->problems[] = 'bulk_packs: should be a list. Use [] for none.';

            return [];
        }

        if (! is_array($listed)) {
            $this->problems[] = 'bulk_packs: should be a list of names, like ["Ground beef"].';

            return [];
        }

        if (count($listed) > RecipeRules::BULK_PACKS_MAX) {
            $this->problems[] = sprintf(
                'bulk_packs: %d packs is more than the household keeps (%d at most).',
                count($listed),
                RecipeRules::BULK_PACKS_MAX,
            );

            return [];
        }

        $packs = [];
        $seen = [];

        foreach ($listed as $index => $name) {
            $path = "bulk_packs[{$index}]";

            if (! is_string($name)) {
                $this->problems[] = $path.': should be the pack\'s name, like "Ground beef".';

                continue;
            }

            $written = $name;
            $name = RecipeRules::tidyText($name);

            if ($name === '') {
                $this->problems[] = $path.': missing. Name the pack, like "Ground beef".';

                continue;
            }

            if (mb_strlen($written) > RecipeRules::BULK_PACK_NAME_MAX) {
                $this->problems[] = sprintf('%s: keep it to %d characters or fewer.', $path, RecipeRules::BULK_PACK_NAME_MAX);

                continue;
            }

            if (RecipeRules::hasControlCharacter($name)) {
                $this->problems[] = $path.': has a control character in it. Use plain text.';

                continue;
            }

            // Compared as the bulk_ingredients column compares names (MM-25), so
            // two spellings of one pack are said here rather than merged quietly.
            $key = ListedOnce::key($name);

            if (isset($seen[$key])) {
                $this->problems[] = sprintf('%s: "%s" is the same pack as bulk_packs[%d].', $path, $name, $seen[$key]);

                continue;
            }

            $seen[$key] = $index;
            $packs[] = $name;
        }

        return $packs;
    }

    /**
     * @param  array<string, mixed>  $file
     * @return array<int, IngredientDraft>
     */
    private function ingredients(array $file): array
    {
        $needOne = 'A recipe needs at least one: something already in the cupboard counts, with "pantry_basic": true.';
        $rows = $file['ingredients'] ?? null;

        if ($rows === null) {
            $this->problems[] = 'ingredients: missing. '.$needOne;

            return [];
        }

        if (! is_array($rows)) {
            $this->problems[] = 'ingredients: should be a list of ingredients, like [{"name": "Onion", …}].';

            return [];
        }

        if ($rows === []) {
            // The household's rule (MM-5), as the editor says it.
            $this->problems[] = 'ingredients: the recipe has none. '.$needOne;

            return [];
        }

        if (count($rows) > RecipeRules::INGREDIENT_ROWS_MAX) {
            $this->problems[] = sprintf(
                'ingredients: %d rows is more than one recipe holds (%d at most).',
                count($rows),
                RecipeRules::INGREDIENT_ROWS_MAX,
            );

            return [];
        }

        $ingredients = [];
        $seen = [];

        foreach ($rows as $index => $row) {
            $ingredient = $this->ingredient("ingredients[{$index}]", $row);

            if ($ingredient === null) {
                continue;
            }

            $key = RecipeRules::ingredientKey($ingredient->name, $ingredient->unit);

            if (isset($seen[$key])) {
                $this->problems[] = sprintf(
                    'ingredients[%d].name (%s): already on this recipe%s, at ingredients[%d]. Put the whole amount on one row.',
                    $index,
                    $ingredient->name,
                    $ingredient->unit === null ? '' : ' in '.$ingredient->unit,
                    $seen[$key],
                );

                continue;
            }

            $seen[$key] = $index;
            $ingredients[] = $ingredient;
        }

        return $ingredients;
    }

    private function ingredient(string $path, mixed $row): ?IngredientDraft
    {
        if (! $row instanceof stdClass) {
            $this->problems[] = $path.': should be an object, like {"name": "Onion", "amount": 1, …}.';

            return null;
        }

        $row = get_object_vars($row);
        $before = count($this->problems);

        $name = $this->text($row, 'name', $path.'.name', RecipeRules::INGREDIENT_NAME_MAX, required: 'Name the ingredient.', type: 'should be text.', name: true);
        $at = fn (string $field): string => $path.'.'.$field.($name === null ? '' : ' ('.$name.')');

        $amount = $this->amount($row, $at('amount'));
        $unit = $this->unit($row, $at('unit'));

        // An amount and a unit come together, or not at all. Judged only once
        // both are known to be well-formed, so a bad one is said once.
        if ($amount !== false && $unit !== false) {
            if ($amount === null && $unit !== null) {
                $this->problems[] = sprintf(
                    '%s: "%s" has no amount. Give the amount too, or make both null for something nobody measures.',
                    $at('unit'),
                    $unit,
                );
            } elseif ($amount !== null && $unit === null) {
                $this->problems[] = $at('unit').': missing. An amount needs a unit: use "count" for things you count, like 3 onions.';
            }
        }

        if (! array_key_exists('store_section', $row)) {
            $this->problems[] = $at('store_section').': missing. Give the aisle, like "Produce", or null if unsure.';
            $section = null;
        } else {
            $section = $this->text($row, 'store_section', $at('store_section'), RecipeRules::STORE_SECTION_MAX, type: 'should be text, like "Produce", or null.');
        }

        $pantryBasic = $this->flag($row, 'pantry_basic', $at('pantry_basic'), 'missing. Say true for something the household probably already has, false for something to buy.');
        $guessed = $this->flag($row, 'amount_guessed', $at('amount_guessed')) ?? false;
        // MM-28: "this row is a bulk pack named like the row". Optional, so every
        // file written before it still reads.
        $bulkPack = $this->flag($row, 'bulk_pack', $at('bulk_pack')) ?? false;

        if ($guessed && $amount === null && array_key_exists('amount', $row)) {
            $this->problems[] = $at('amount_guessed').': true, but there is no amount to guess. Give the amount you guessed, or leave amount_guessed out.';
        }

        foreach (array_keys($row) as $field) {
            if (! in_array($field, RecipeFileFormat::INGREDIENT_FIELDS, true)) {
                $this->problems[] = sprintf(
                    '%s: not a field an ingredient has. The fields are: %s.',
                    $at((string) $field),
                    implode(', ', RecipeFileFormat::INGREDIENT_FIELDS),
                );
            }
        }

        if (count($this->problems) > $before) {
            return null;
        }

        return new IngredientDraft(
            name: (string) $name,
            amount: $amount === false ? null : $amount,
            unit: $unit === false ? null : $unit,
            storeSection: $section,
            pantryBasic: (bool) $pantryBasic,
            amountGuessed: $guessed,
            bulkPack: $bulkPack,
        );
    }

    /**
     * The amount, null for "not measured", or false when it is wrong (said).
     *
     * @param  array<string, mixed>  $row
     */
    private function amount(array $row, string $path): float|false|null
    {
        if (! array_key_exists('amount', $row)) {
            $this->problems[] = $path.': missing. Give a number, or null for something nobody measures.';

            return false;
        }

        $amount = $row['amount'];

        if ($amount === null) {
            return null;
        }

        if (! is_int($amount) && ! is_float($amount)) {
            $this->problems[] = $path.': should be a number, like 1.5, or null. The unit goes in "unit".';

            return false;
        }

        $amount = (float) $amount;

        if ($amount <= 0) {
            $this->problems[] = $path.': has to be more than zero. Use null, with a null unit, for something nobody measures.';

            return false;
        }

        // The column keeps two places, and the editor refuses a third rather than
        // round it away (MM-15). The JSON text is gone by now, so the value is
        // judged: 1.005 is not 1.00 or 1.01.
        if (abs(round($amount, RecipeRules::AMOUNT_DECIMALS) - $amount) > 1e-9) {
            $this->problems[] = $path.': has more than two decimal places. Round it first.';

            return false;
        }

        if ($amount > RecipeRules::AMOUNT_MAX) {
            $this->problems[] = sprintf('%s: is bigger than an amount can be (%s at most).', $path, RecipeRules::AMOUNT_MAX);

            return false;
        }

        return $amount;
    }

    /**
     * The unit, null for none, or false when it is wrong (said).
     *
     * @param  array<string, mixed>  $row
     */
    private function unit(array $row, string $path): string|false|null
    {
        if (! array_key_exists('unit', $row)) {
            $this->problems[] = $path.': missing. Give a unit, or null when the amount is null.';

            return false;
        }

        $unit = $row['unit'];

        if ($unit === null) {
            return null;
        }

        if (! is_string($unit) || ! in_array($unit, RecipeFileFormat::UNITS, true)) {
            $this->problems[] = sprintf(
                '%s: %s is not a unit. Use one of: %s.',
                $path,
                $this->shown($unit),
                implode(', ', RecipeFileFormat::UNITS),
            );

            return false;
        }

        return $unit;
    }

    /**
     * @param  array<string, mixed>  $file
     * @return array<int, PrepStepDraft>
     */
    private function prepSteps(array $file): array
    {
        if (! array_key_exists('prep_steps', $file)) {
            return [];
        }

        $rows = $file['prep_steps'];

        if ($rows === null) {
            $this->problems[] = 'prep_steps: should be a list. Use [] for none.';

            return [];
        }

        if (! is_array($rows)) {
            $this->problems[] = 'prep_steps: should be a list of steps, like [{"description": "Soak the beans", "hours_ahead": 24}].';

            return [];
        }

        if (count($rows) > RecipeRules::PREP_STEPS_MAX) {
            $this->problems[] = sprintf(
                'prep_steps: %d steps is more than one recipe needs (%d at most).',
                count($rows),
                RecipeRules::PREP_STEPS_MAX,
            );

            return [];
        }

        $steps = [];

        foreach ($rows as $index => $row) {
            $path = "prep_steps[{$index}]";

            if (! $row instanceof stdClass) {
                $this->problems[] = $path.': should be an object, like {"description": "Soak the beans", "hours_ahead": 24}.';

                continue;
            }

            $row = get_object_vars($row);
            $before = count($this->problems);

            $description = $this->text($row, 'description', $path.'.description', RecipeRules::PREP_STEP_MAX, required: 'Say what the step is, like "Soak the beans".', type: 'should be text.');
            $at = fn (string $field): string => $path.'.'.$field.($description === null ? '' : ' ('.$description.')');

            $hours = $this->hours($row['hours_ahead'] ?? null, $at('hours_ahead'));

            foreach (array_keys($row) as $field) {
                if (! in_array($field, RecipeFileFormat::PREP_STEP_FIELDS, true)) {
                    $this->problems[] = sprintf(
                        '%s: not a field a prep step has. The fields are: %s.',
                        $at((string) $field),
                        implode(', ', RecipeFileFormat::PREP_STEP_FIELDS),
                    );
                }
            }

            if (count($this->problems) === $before && $description !== null && $hours !== null) {
                $steps[] = new PrepStepDraft($description, $hours);
            }
        }

        return $steps;
    }

    /**
     * How to cook it (MM-50): one line per step, or one line as a reminder. Optional,
     * so every file written before it still reads.
     *
     * @param  array<string, mixed>  $file
     * @return array<int, string>
     */
    private function cookSteps(array $file): array
    {
        if (! array_key_exists('cook_steps', $file)) {
            return [];
        }

        $rows = $file['cook_steps'];

        if ($rows === null) {
            $this->problems[] = 'cook_steps: should be a list. Use [] for none.';

            return [];
        }

        if (! is_array($rows)) {
            $this->problems[] = 'cook_steps: should be a list of steps, like ["Brown the beef.", "Add the beans."].';

            return [];
        }

        if (count($rows) > RecipeRules::COOK_STEPS_MAX) {
            $this->problems[] = sprintf(
                'cook_steps: %d steps is more than one recipe holds (%d at most). Join some of them.',
                count($rows),
                RecipeRules::COOK_STEPS_MAX,
            );

            return [];
        }

        $steps = [];

        foreach ($rows as $index => $row) {
            $step = $this->text(
                ['step' => $row],
                'step',
                "cook_steps[{$index}]",
                RecipeRules::COOK_STEP_MAX,
                required: 'Write the step, or leave it out.',
                type: 'should be text, like "Brown the beef."',
                name: true,
            );

            // As the editor reads a line, so a "1. " in the file isn't numbered twice.
            array_push($steps, ...CookingSteps::fromText((string) $step));
        }

        return $steps;
    }

    private function hours(mixed $hours, string $path): ?int
    {
        if ($hours === null) {
            $this->problems[] = $path.': missing. Say how many hours before dinner it happens; 0 for the night of.';

            return null;
        }

        // 24.0 is 24: some writers put a point on every number. A whole number
        // too big for an integer (1e30) is still a whole number, and too many
        // hours is the reason to give.
        if (is_float($hours) && is_finite($hours) && floor($hours) === $hours) {
            if (abs($hours) > RecipeRules::LEAD_TIME_HOURS_MAX) {
                $this->problems[] = $hours < 0
                    ? $path.': cannot be negative. Use 0 for the night of.'
                    : sprintf(
                        '%s: %s is more than a week. A prep reminder goes at most %d hours ahead.',
                        $path,
                        $this->shown($hours),
                        RecipeRules::LEAD_TIME_HOURS_MAX,
                    );

                return null;
            }

            $hours = (int) $hours;
        }

        if (! is_int($hours)) {
            $this->problems[] = $path.': should be a whole number of hours. Use 0 for the night of.';

            return null;
        }

        if ($hours < 0) {
            $this->problems[] = $path.': cannot be negative. Use 0 for the night of.';

            return null;
        }

        if ($hours > RecipeRules::LEAD_TIME_HOURS_MAX) {
            $this->problems[] = sprintf(
                '%s: %d is more than a week. A prep reminder goes at most %d hours ahead.',
                $path,
                $hours,
                RecipeRules::LEAD_TIME_HOURS_MAX,
            );

            return null;
        }

        return $hours;
    }

    /**
     * A piece of text, with invisible space off its ends, or null when it is
     * absent, null or only space.
     *
     * Its length is counted as written, spaces included, as the schema's
     * maxLength counts it, so the two refuse the same text (MM-29 review). A
     * name may not hold a control character: it is one line on the plan.
     *
     * With `required`, absent or blank is a problem, worded by the caller.
     *
     * @param  array<string, mixed>  $fields
     */
    private function text(array $fields, string $field, string $path, int $max, ?string $required = null, string $type = 'should be text.', bool $name = false): ?string
    {
        $value = $fields[$field] ?? null;

        if ($value !== null && ! is_string($value)) {
            $this->problems[] = $path.': '.$type;

            return null;
        }

        $written = (string) $value;
        $value = RecipeRules::tidyText($written);

        if ($value === '') {
            if ($required !== null) {
                $this->problems[] = $path.': missing. '.$required;
            }

            return null;
        }

        if (mb_strlen($written) > $max) {
            $this->problems[] = sprintf('%s: keep it to %d characters or fewer.', $path, $max);

            return null;
        }

        if ($name && RecipeRules::hasControlCharacter($value)) {
            $this->problems[] = $path.': has a control character in it. Use plain text.';

            return null;
        }

        return $value;
    }

    /**
     * true or false, or null when absent (and a problem, when `required`).
     *
     * @param  array<string, mixed>  $fields
     */
    private function flag(array $fields, string $field, string $path, ?string $required = null): ?bool
    {
        if (! array_key_exists($field, $fields)) {
            if ($required !== null) {
                $this->problems[] = $path.': '.$required;
            }

            return null;
        }

        if (! is_bool($fields[$field])) {
            $this->problems[] = $path.': should be true or false.';

            return null;
        }

        return $fields[$field];
    }

    /**
     * A value as the file wrote it: "handful" with its quotes, 5 without.
     */
    private function shown(mixed $value): string
    {
        $shown = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($shown === false) {
            return 'that';
        }

        return mb_strlen($shown) > 60 ? mb_substr($shown, 0, 57).'…' : $shown;
    }

    /**
     * "a", "b" or "c".
     *
     * @param  array<int, string>  $values
     */
    private function either(array $values): string
    {
        $quoted = array_map(fn (string $value): string => '"'.$value.'"', $values);
        $last = array_pop($quoted);

        return $quoted === [] ? (string) $last : implode(', ', $quoted).' or '.$last;
    }
}
