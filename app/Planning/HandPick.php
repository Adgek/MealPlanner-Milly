<?php

namespace App\Planning;

/**
 * What a hand-pick may not do, and how each refusal reads (MM-19).
 *
 * A hand-pick is the household saying what they want, so it outranks the picking
 * rules: the cook, the time, the solo-night gate on the freezer, and "no meal twice
 * in one window" all give way to it. docs/decisions.md ("What MM-19 added") has the
 * reasoning. Two things do not give way, because neither is a preference:
 *
 *   - a meal the household has taken out of circulation (MM-15). Retiring it is the
 *     household saying they are not making it again, and choosing it would quietly
 *     bring it back;
 *   - a freezer portion that is not in the box. Planning one spends a real portion,
 *     and a count that goes below nothing is a number MM-12's low-stash warning
 *     would be measuring against.
 *
 * Plain values in, a sentence or null out, so every rule and its wording is
 * unit-tested with no database behind it (AGENTS.md). MealPlanner reads the rows
 * and asks this class; the night being past is checked by the planner first, since
 * it is the one refusal that is about the night and not the meal.
 *
 * The wording follows the rest of the plan page: the night is named the way the
 * page writes it ("Tue 13 Jan"), the meal by its name, and the sentence says why in
 * the household's words, so a refused tap reads as an answer rather than an error.
 */
final class HandPick
{
    /**
     * Why a meal cannot go on a night, or null when it can.
     *
     * @param  string  $meal  the meal's name, as the household knows it
     * @param  bool  $isFreezer  true for a freezer meal, false for a recipe
     * @param  string  $night  the night, as the page writes it ("Tue 13 Jan")
     * @param  bool  $isRetired  the household has taken the meal out of circulation
     * @param  int|null  $portionsLeft  portions in the box for a freezer meal, as the box stands
     *                                  (a portion this night holds is not in it); null for a recipe
     * @param  bool  $heldByThisNight  the night already holds one of this meal's portions. Choosing
     *                                 the meal again hands that portion back first, so it counts
     */
    public static function refusal(
        string $meal,
        bool $isFreezer,
        string $night,
        bool $isRetired,
        ?int $portionsLeft,
        bool $heldByThisNight = false,
    ): ?string {
        if ($isRetired) {
            return sprintf(
                "%s is out of %s, so it can't go on %s. Bring it back to choose it.",
                $meal,
                $isFreezer ? 'the stash' : 'the vault',
                $night,
            );
        }

        if ($isFreezer && $portionsLeft !== null
            && self::portionsAvailable($portionsLeft, $heldByThisNight) < 1) {
            return self::noPortionsLeft($meal, $night);
        }

        return null;
    }

    /**
     * How many portions a night can take from the box: what is in it, plus the one
     * the night itself is holding, which a choice hands back before it takes one.
     * The list and the refusal both read it from here, so they cannot disagree.
     */
    public static function portionsAvailable(int $portionsLeft, bool $heldByThisNight): int
    {
        return $portionsLeft + ($heldByThisNight ? 1 : 0);
    }

    /**
     * The refusal for a freezer meal with nothing in the box.
     */
    public static function noPortionsLeft(string $meal, string $night): string
    {
        return sprintf(
            "There are no portions of %s left in the freezer, so it can't go on %s.",
            $meal,
            $night,
        );
    }

    /**
     * What a choice list says about a meal already on other nights of the window:
     * "already on Tue 13 Jan", or "already on Mon 12 Jan and Wed 14 Jan". Null when
     * it is not on any other night, so an unrepeated meal is labelled as before.
     *
     * A repeat is allowed. The note is there so the household sees it before they
     * tap, not after.
     *
     * @param  array<int, string>  $nights  the other nights holding it, in date order
     */
    public static function alreadyOn(array $nights): ?string
    {
        $count = count($nights);

        if ($count === 0) {
            return null;
        }

        if ($count === 1) {
            return 'already on '.$nights[0];
        }

        $last = array_key_last($nights);

        return 'already on '.implode(', ', array_slice($nights, 0, $last)).' and '.$nights[$last];
    }
}
