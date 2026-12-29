<?php

namespace App\Vault\RecipeFile;

use App\Enums\CookableBy;
use App\Enums\EffortTier;
use App\Enums\Healthiness;
use App\Vault\RecipeRules;

/**
 * The recipe file format, `milly-recipe/1` (MM-29).
 *
 * One JSON object per recipe. The household's recipe agent (MM-32) writes it;
 * the upload on /recipes reads it with RecipeFileReader. The two never talk, so
 * this is a contract, and it is kept in one place:
 *
 *   - the values the format allows (units, cooks, effort tiers, the fields that
 *     can wait for the household) are the constants below, and the bounds are
 *     the recipe editor's own (RecipeRules);
 *   - schema() builds the JSON Schema from exactly those, and the copy committed
 *     at docs/recipe-file.schema.json is that output byte for byte
 *     (`php artisan milly:recipe-schema` writes it; RecipeFileSchemaTest fails
 *     when the two differ). The agent carries a copy of that file.
 *
 * What the schema cannot say, the reader still checks, and the spec lists:
 * two decimal places, the same ingredient and unit twice, and the same bulk
 * pack twice.
 *
 * **Adding to it.** A new optional field (MM-28's `bulk_pack` on an ingredient
 * row, then MM-50's `cook_steps` and MM-47's `healthiness`) keeps the format at
 * `/1`: every file written before still reads. Only a change that makes an old
 * file wrong — a field renamed, removed or newly required, a value no longer
 * allowed — moves it to `/2`. See docs/decisions.md.
 */
final class RecipeFileFormat
{
    /** What a file says it is, in its `format` field. */
    public const FORMAT = 'milly-recipe/1';

    /**
     * The most a file may weigh: 200 KB of 1024 bytes, which is what the upload
     * form's `max:200` means. One recipe is a few KB.
     */
    public const MAX_BYTES = 200 * 1024;

    /**
     * The units an amount may be in, spelled exactly like this.
     *
     * A closed list in the file, where the editor's box is free text: the grocery
     * list adds amounts up only when the units are spelled the same (MM-7), and an
     * agent left to itself writes "tbsp", "Tbsp" and "tablespoons" in three
     * recipes. These are the spellings the sample recipes already use, plus the
     * common rest. Nothing converts: "1 lb" and "500 g" stay two lines.
     */
    public const UNITS = [
        'g', 'kg', 'oz', 'lb',
        'ml', 'l', 'tsp', 'tbsp', 'cup',
        'count', 'clove', 'slice', 'bunch', 'head', 'stalk',
        'can', 'jar', 'bottle', 'tub', 'packet', 'bag', 'box', 'loaf',
    ];

    /**
     * The recipe fields a file may leave to the household: what an agent reading
     * a web page cannot know. Saved, flagged in the editor, and not planned until
     * the household has saved it there (MM-29).
     */
    public const WAITABLE = ['cookable_by', 'effort_tier', 'kid_off_ramp'];

    /**
     * The pattern a name matches in the schema: one line (no control
     * characters) with at least one character that shows (not space, a no-break
     * space or a zero-width one). A cooking step is one line too. The reader's own rule is RecipeRules::tidyText()
     * and hasControlCharacter(); RecipeFileSchemaTest keeps them agreeing.
     * The characters are in the pattern themselves, written in the JSON file as
     * \u escapes of the JSON string, not of the regex: regex `\uXXXX` is
     * ECMA-262 only, and PCRE (PHP's validators) refuses it, so this way every
     * validator an agent might use reads the same pattern.
     */
    public const NAME_PATTERN = "^[^\u{0000}-\u{001F}\u{007F}]*[^\\s\u{0000}-\u{001F}\u{007F}\u{200B}-\u{200D}\u{2060}\u{FEFF}][^\u{0000}-\u{001F}\u{007F}]*$";

    /** At least one character that shows: a prep step's description. */
    public const VISIBLE_PATTERN = "[^\\s\u{200B}-\u{200D}\u{2060}\u{FEFF}]";

    /** What toCheck() says when an amount was guessed. */
    public const GUESSED_AMOUNTS = 'amounts';

    /** The fields of the file, in the order the spec and the problems list them. */
    public const FIELDS = [
        'format', 'name', 'source', 'cookable_by', 'effort_tier', 'healthiness',
        'kid_off_ramp', 'waiting_on_household', 'bulk_packs', 'ingredients',
        'prep_steps', 'cook_steps',
    ];

    /**
     * The fields every file must have. cookable_by and effort_tier are required
     * too, unless they are waiting on the household (schema(): allOf).
     */
    public const REQUIRED_FIELDS = ['format', 'name', 'ingredients'];

    public const INGREDIENT_FIELDS = ['name', 'amount', 'unit', 'store_section', 'pantry_basic', 'amount_guessed', 'bulk_pack'];

    public const REQUIRED_INGREDIENT_FIELDS = ['name', 'amount', 'unit', 'store_section', 'pantry_basic'];

    public const PREP_STEP_FIELDS = ['description', 'hours_ahead'];

    /**
     * @return array<int, string>
     */
    public static function cooks(): array
    {
        return array_column(CookableBy::cases(), 'value');
    }

    /**
     * @return array<int, string>
     */
    public static function effortTiers(): array
    {
        return array_column(EffortTier::cases(), 'value');
    }

    /**
     * @return array<int, string>
     */
    public static function healthRatings(): array
    {
        return array_column(Healthiness::cases(), 'value');
    }

    /**
     * The JSON Schema for the format, built from the constants above and the
     * editor's bounds.
     *
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        $oneOf = fn (array $values): string => '"'.implode('", "', $values).'"';

        return [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'title' => 'Milly recipe file ('.self::FORMAT.')',
            'description' => 'One recipe for the household meal planner. Written by the recipe agent, uploaded on /recipes. '
                .'Generated from the app (php artisan milly:recipe-schema); do not edit by hand. The upload also refuses: '
                .'an amount with more than two decimal places, the same ingredient in the same unit twice, and the same bulk '
                .'pack twice (case and accents ignored).',
            'type' => 'object',
            'additionalProperties' => false,
            'required' => self::REQUIRED_FIELDS,
            'properties' => [
                'format' => [
                    'description' => 'Always '.self::FORMAT.'.',
                    'const' => self::FORMAT,
                ],
                'name' => [
                    'description' => 'What the household calls the dinner. Unique in the vault: a name already there asks to replace it.',
                    'type' => 'string',
                    'minLength' => 1,
                    'maxLength' => RecipeRules::NAME_MAX,
                    'pattern' => self::NAME_PATTERN,
                ],
                'source' => [
                    'description' => 'Where the recipe came from: the page\'s URL, "YouTube: <url>", or a note like "Grandma\'s card".',
                    'type' => ['string', 'null'],
                    'maxLength' => RecipeRules::SOURCE_MAX,
                ],
                'cookable_by' => [
                    'description' => 'Who is willing to cook it: '.$oneOf(self::cooks()).'. "me" and "partner" are the two cooks '
                        .'named in the app\'s Settings, in that order. Null only when listed in waiting_on_household.',
                    'enum' => [...self::cooks(), null],
                ],
                'effort_tier' => [
                    'description' => 'How much cooking it is: '.$oneOf(self::effortTiers()).'. Null only when listed in waiting_on_household.',
                    'enum' => [...self::effortTiers(), null],
                ],
                'healthiness' => [
                    'description' => 'How healthy the dinner is: '.$oneOf(self::healthRatings()).'. A starting point the household can change; '
                        .'it is never something to check. Left out or null, the recipe is not rated yet. '
                        .'A recipe being replaced keeps a rating it already has.',
                    'enum' => [...self::healthRatings(), null],
                ],
                'kid_off_ramp' => [
                    'description' => 'How to adapt it for the kids: what to pull out early, what to leave off.',
                    'type' => ['string', 'null'],
                    'maxLength' => RecipeRules::KID_OFF_RAMP_MAX,
                ],
                'waiting_on_household' => [
                    'description' => 'Fields only the household can answer. The recipe is saved, these are flagged in the editor, '
                        .'and it is not planned until the household has saved it there. A value given anyway is kept as a suggestion.',
                    'type' => 'array',
                    'items' => ['enum' => self::WAITABLE],
                    'uniqueItems' => true,
                ],
                'bulk_packs' => [
                    'description' => 'Shared ingredients bought in bulk and split between two dinners, by name (e.g. "Ground beef"), '
                        .'for a pack no ingredient row is named like. A row named like its pack is marked with "bulk_pack": true instead. '
                        .'The recipe\'s packs are both together, each once. Matched to the household\'s packs ignoring case; a new name makes a new pack.',
                    'type' => 'array',
                    'maxItems' => RecipeRules::BULK_PACKS_MAX,
                    'items' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'maxLength' => RecipeRules::BULK_PACK_NAME_MAX,
                        'pattern' => self::NAME_PATTERN,
                    ],
                ],
                'ingredients' => [
                    'description' => 'What to buy, or check for. At least one: a cupboard-only dinner lists its ingredients with pantry_basic true.',
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => RecipeRules::INGREDIENT_ROWS_MAX,
                    'items' => ['$ref' => '#/$defs/ingredient'],
                ],
                'prep_steps' => [
                    'description' => 'What has to happen before the night of, in order. Steps done while cooking are not prep steps.',
                    'type' => 'array',
                    'maxItems' => RecipeRules::PREP_STEPS_MAX,
                    'items' => ['$ref' => '#/$defs/prep_step'],
                ],
                'cook_steps' => [
                    'description' => 'How to cook it on the night, one string per step, in order. A single string is a short reminder. '
                        .'Read at the stove, never sent as a reminder: what starts ahead goes in prep_steps. '
                        .'Left out or [], a recipe being replaced keeps the steps it has.',
                    'type' => 'array',
                    'maxItems' => RecipeRules::COOK_STEPS_MAX,
                    'items' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'maxLength' => RecipeRules::COOK_STEP_MAX,
                        'pattern' => self::NAME_PATTERN,
                    ],
                ],
            ],
            'allOf' => [
                self::nullOnlyWhenWaiting('cookable_by'),
                self::nullOnlyWhenWaiting('effort_tier'),
            ],
            '$defs' => [
                'ingredient' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => self::REQUIRED_INGREDIENT_FIELDS,
                    'properties' => [
                        'name' => [
                            'description' => 'The ingredient as it goes on the grocery list, e.g. "Ground beef".',
                            'type' => 'string',
                            'minLength' => 1,
                            'maxLength' => RecipeRules::INGREDIENT_NAME_MAX,
                            'pattern' => self::NAME_PATTERN,
                        ],
                        'amount' => [
                            'description' => 'A number with at most two decimal places, or null for something nobody measures (then unit is null too).',
                            'type' => ['number', 'null'],
                            'minimum' => RecipeRules::AMOUNT_MIN,
                            'maximum' => RecipeRules::AMOUNT_MAX,
                        ],
                        'unit' => [
                            'description' => 'One of the listed units, spelled exactly. Null exactly when amount is null. Use "count" for things you count.',
                            'enum' => [...self::UNITS, null],
                        ],
                        'store_section' => [
                            'description' => 'The aisle, e.g. "Produce", "Meat", "Dairy", "Pantry", "Dry goods", "Frozen", "Bakery". Null if unsure.',
                            'type' => ['string', 'null'],
                            'maxLength' => RecipeRules::STORE_SECTION_MAX,
                        ],
                        'pantry_basic' => [
                            'description' => 'True for something the household probably already has (salt, oil, rice); it goes under "Check you have".',
                            'type' => 'boolean',
                        ],
                        'amount_guessed' => [
                            'description' => 'True when the amount is a guess (a video that never says how much). Flagged for the household to check.',
                            'type' => 'boolean',
                        ],
                        'bulk_pack' => [
                            'description' => 'True when this row is a bulk pack, bought in bulk and split between two dinners: the pack is named like the row '
                                .'(matched to the household\'s packs ignoring case; a new name makes a new pack). Rows of one name are one pack.',
                            'type' => 'boolean',
                        ],
                    ],
                    'allOf' => [
                        [
                            'if' => ['properties' => ['amount' => ['type' => 'null']]],
                            'then' => ['properties' => ['unit' => ['type' => 'null']]],
                            'else' => ['properties' => ['unit' => ['type' => 'string']]],
                        ],
                        [
                            'if' => [
                                'properties' => ['amount_guessed' => ['const' => true]],
                                'required' => ['amount_guessed'],
                            ],
                            'then' => ['properties' => ['amount' => ['type' => 'number']]],
                        ],
                    ],
                ],
                'prep_step' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => self::PREP_STEP_FIELDS,
                    'properties' => [
                        'description' => [
                            'description' => 'What to do, e.g. "Soak the beans".',
                            'type' => 'string',
                            'minLength' => 1,
                            'maxLength' => RecipeRules::PREP_STEP_MAX,
                            'pattern' => self::VISIBLE_PATTERN,
                        ],
                        'hours_ahead' => [
                            'description' => 'How many hours before dinner it starts: 0 for the night of, 24 for the night before.',
                            'type' => 'integer',
                            'minimum' => 0,
                            'maximum' => RecipeRules::LEAD_TIME_HOURS_MAX,
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * The schema exactly as committed at docs/recipe-file.schema.json.
     */
    public static function schemaJson(): string
    {
        $json = json_encode(self::schema(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        // DEL and the zero-width characters in the patterns would be invisible in the
        // file; written as JSON escapes they read the same and can be seen.
        foreach (["\u{007F}", "\u{200B}", "\u{200C}", "\u{200D}", "\u{2060}", "\u{FEFF}"] as $invisible) {
            $json = str_replace($invisible, sprintf('\\u%04x', mb_ord($invisible)), $json);
        }

        return $json."\n";
    }

    /**
     * @return array<string, mixed>
     */
    private static function nullOnlyWhenWaiting(string $field): array
    {
        return [
            'if' => [
                'not' => [
                    'required' => ['waiting_on_household'],
                    'properties' => ['waiting_on_household' => ['contains' => ['const' => $field]]],
                ],
            ],
            'then' => [
                'required' => [$field],
                'properties' => [$field => ['type' => 'string']],
            ],
        ];
    }
}
