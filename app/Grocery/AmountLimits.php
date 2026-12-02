<?php

namespace App\Grocery;

/**
 * The arithmetic limits a grocery list is stored under (MM-24).
 *
 * No single amount can be typed past ENTERED_MAX: the editors refuse it (MM-15),
 * because that is what an ingredient row's column holds. But a list line is a
 * **sum** of needs, and nothing types a sum. Two dinners that each need the
 * largest amount sum to 1,999,999.98, which the ingredient column never saw and
 * the list's column refused — and a refused list used to roll back the dinner.
 *
 * So the list's column is sized for the worst line the app can make from what
 * it accepts, and worstLine() is the arithmetic that says so. The limits are
 * written here, once, and the editors read them from here, so a change to one of
 * them is a change to the bound that tests pin (tests/Unit/Grocery/AmountLimitsTest.php).
 */
final class AmountLimits
{
    /**
     * The most one ingredient row or kid backup food can hold. decimal(8,2), and
     * refused at the recipe, project and kid-food editors with a sentence rather
     * than a database error.
     */
    public const ENTERED_MAX = 999999.99;

    /**
     * The most one grocery line can hold: `plan_grocery_items.quantity`,
     * decimal(12,2). Sized by worstLine(), not by guesswork.
     */
    public const LISTED_MAX = 9999999999.99;

    /**
     * Nights in one window at most. A window runs from the day after a shop to the
     * next shopping day, so with a shop every day of the week it is seven nights.
     */
    public const NIGHTS_MAX = 7;

    /** Ingredient rows one recipe may hold, as the recipe editor allows. */
    public const INGREDIENT_ROWS_MAX = 80;

    /** Kid backup foods the off-ramp inventory may hold, as its page allows. */
    public const KID_FOOD_ROWS_MAX = 60;

    /**
     * The largest single line a window can produce: every ingredient row of every
     * night's recipe for one thing, plus every kid backup food, each at the
     * largest amount it can hold. Recipes contribute only on a night that has one,
     * so NIGHTS_MAX recipes is the ceiling however often one is repeated.
     */
    public static function worstLine(): float
    {
        return self::ENTERED_MAX
            * (self::NIGHTS_MAX * self::INGREDIENT_ROWS_MAX + self::KID_FOOD_ROWS_MAX);
    }
}
