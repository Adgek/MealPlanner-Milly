<?php

namespace App\Vault;

use App\Grocery\AmountLimits;
use App\Reminders\AheadOfDinner;

/**
 * The bounds a recipe is held to, wherever it comes from (MM-29).
 *
 * Two doors let a recipe in: the recipe editor, where the household types it
 * (MM-15), and the recipe file, which their recipe agent writes (MM-29, MM-32).
 * Both must refuse the same things, or a file could store a recipe the editor
 * then refuses to save, and the household would be stuck with it. So the numbers
 * are written here once, and the editor's Laravel rules, the file reader and the
 * JSON Schema the agent carries are all built from them.
 *
 * Some limits belong to other rules and are only named here, so a change to them
 * reaches the file too: the amount ceiling and the row count are the grocery
 * list's (AmountLimits, MM-24), the lead time is the reminders' (AheadOfDinner).
 *
 * Plain constants and one plain function, so it is unit-tested with no database
 * (AGENTS.md).
 */
final class RecipeRules
{
    /** A recipe's name: it is on the plan, the post and the dashboard. */
    public const NAME_MAX = 120;

    public const KID_OFF_RAMP_MAX = 1000;

    /**
     * Where the recipe came from: a web address, or "YouTube: …", or "Grandma's
     * card". Long enough for a real URL with its tracking tail.
     */
    public const SOURCE_MAX = 500;

    public const INGREDIENT_ROWS_MAX = AmountLimits::INGREDIENT_ROWS_MAX;

    public const INGREDIENT_NAME_MAX = 120;

    public const UNIT_MAX = 40;

    public const STORE_SECTION_MAX = 60;

    /** The smallest amount there is: the column holds two decimal places. */
    public const AMOUNT_MIN = 0.01;

    public const AMOUNT_MAX = AmountLimits::ENTERED_MAX;

    /** Decimal places an amount may have: what `ingredients.quantity` stores. */
    public const AMOUNT_DECIMALS = 2;

    public const PREP_STEPS_MAX = 20;

    public const PREP_STEP_MAX = 255;

    /** A week: further ahead is a typo, not a reminder (MM-15, MM-14). */
    public const LEAD_TIME_HOURS_MAX = AheadOfDinner::LONGEST_LEAD_HOURS;

    /** A bulk pack's name, as the bulk-ingredients page allows. */
    public const BULK_PACK_NAME_MAX = 120;

    /**
     * Bulk packs the household may keep, as the bulk-ingredients page allows. A
     * recipe file that names new packs cannot take the vault past it either.
     */
    public const BULK_PACKS_MAX = 60;

    /**
     * What the grocery list would merge an ingredient row on (MM-7): its name
     * and its unit, case and spacing at the ends ignored.
     *
     * Two rows of one recipe with the same key become one line of double the
     * amount with nothing on the recipe saying why, so both doors refuse the
     * second one (MM-15). Two different units stay two rows: "2 clove" and
     * "1 tbsp" of garlic are two things to buy.
     */
    public static function ingredientKey(mixed $name, mixed $unit): string
    {
        return mb_strtolower(trim(is_scalar($name) ? (string) $name : ''))
            .'|'.mb_strtolower(trim(is_scalar($unit) ? (string) $unit : ''));
    }
}
