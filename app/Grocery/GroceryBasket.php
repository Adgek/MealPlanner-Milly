<?php

namespace App\Grocery;

use App\Enums\NightSelection;
use App\Planning\Pick;
use App\Planning\RawSplit;
use App\Planning\RawSplitPairing;

/**
 * Everything a window asks for, before any of it is merged.
 *
 * It takes the picks (MM-6's `Pick` — the night and what was chosen) and the
 * ingredients of the recipes they chose, and says which of them the shop has to
 * cover. Plain values on both sides, so "a freezer night adds nothing" is a unit
 * test rather than something you find out at the till (AGENTS.md).
 */
final class GroceryBasket
{
    /**
     * The needs of one window.
     *
     * Only a night with a recipe on it contributes:
     *
     *   - a **freezer meal** needs no shopping. It was cooked and frozen weeks
     *     ago, and the portion it holds is the record of that (MM-6);
     *   - a **night off** is leftovers, travel or eating out — there is no dinner
     *     to buy for;
     *   - a night **nothing fitted** has no meal, and must not quietly fall
     *     through as if it had one: MM-6 stores that as a real state, and the
     *     household is being asked to add a recipe, not to buy ingredients for a
     *     dinner that does not exist;
     *   - a night **nobody has planned yet** likewise.
     *
     * Each need is labelled with the meal that wants it, so the list can show
     * which dinners each line is for.
     *
     * $alwaysNeeded — the kid backup foods — goes on the end, after the meals, so
     * that anything a recipe also asks for keeps the recipe's spelling and its
     * store section when the two merge.
     *
     * @param  array<int, Pick>  $picks  the window's nights, in order
     * @param  array<int, array<int, IngredientNeed>>  $needsByRecipe  keyed by recipe id
     *                                                                 **A bulk pack split between two dinners names each with its night** (MM-11):
     *                                                                 the need for the pack's ingredient is labelled "Beef Bulgogi Mon" rather than
     *                                                                 "Beef Bulgogi", so the merged line reads "Ground beef — 2 lb (Beef Bulgogi
     *                                                                 Mon, White Boy Tacos Tue)": one pack, which half is for which night. It is
     *                                                                 the line's existing `meals`, extended, not a second note beside it. Only the
     *                                                                 label changes: the amounts are the recipes' own, added up as before, so a
     *                                                                 split can never make a line bigger than AmountLimits::worstLine() allows.
     * @param  array<int, IngredientNeed>  $alwaysNeeded
     * @param  array<int, RawSplit>  $splits  the window's raw splits (MealPlanner::splitsFor())
     * @param  array<int, IngredientNeed>  $projectNeeds  the ingredients of the kitchen projects on the window's
     *                                                    prep block (MM-12), already labelled with projectLabel().
     *                                                    They go after the dinners, so a line a dinner also wants
     *                                                    keeps the dinner's spelling and section, and before the
     *                                                    kid backups. They merge by the same key as everything else.
     * @return array<int, IngredientNeed>
     */
    public static function needs(
        array $picks,
        array $needsByRecipe,
        array $alwaysNeeded = [],
        array $splits = [],
        array $projectNeeds = [],
    ): array {
        $needs = [];

        foreach ($picks as $pick) {
            if ($pick->selection !== NightSelection::Recipe || $pick->recipeId === null) {
                continue;
            }

            foreach ($needsByRecipe[$pick->recipeId] ?? [] as $need) {
                $split = RawSplitPairing::splitFor($splits, $need->name, $pick->night->date);

                $needs[] = $need->withMeal($split === null
                    ? $pick->mealName
                    : self::splitLabel($split, $need, $pick->night->date, $needsByRecipe));
            }
        }

        return [...$needs, ...array_values($projectNeeds), ...array_values($alwaysNeeded)];
    }

    /**
     * How a split pack's half names its dinner on the list: "Beef Bulgogi Mon".
     *
     * When the other half is measured in another unit (a pound here, 500 g there),
     * the two can never merge (MM-7: units never convert), so the pack is two
     * lines. Then each says whose the other half is — "Beef Bulgogi Mon, one pack
     * with White Boy Tacos Tue" — so the shopper buys one pack, not two (MM-27).
     * Only the label: the amounts are the recipes' own, as before.
     *
     * @param  array<int, array<int, IngredientNeed>>  $needsByRecipe
     */
    private static function splitLabel(RawSplit $split, IngredientNeed $need, \DateTimeInterface $night, array $needsByRecipe): string
    {
        $label = (string) $split->listLabelFor($night);
        $partner = $split->partnerOf($night);

        foreach ($needsByRecipe[$partner?->recipe->id] ?? [] as $theirs) {
            if ($theirs->mergeKey() === $need->mergeKey()) {
                return $label;
            }
        }

        return $partner === null
            ? $label
            : $label.', one pack with '.$partner->recipe->name.' '.$partner->date->format('D');
    }

    /**
     * What a kitchen project's needs say they are for on the list (MM-12):
     * "Mon prep: Big batch minestrone", so a line reads "Carrots — 4 (Chili, Mon
     * prep: Big batch minestrone)" and nobody wonders which dinner wants it.
     */
    public static function projectLabel(string $project, \DateTimeInterface $prepDate): string
    {
        return $prepDate->format('D').' prep: '.$project;
    }

    /**
     * The recipes a window actually needs the ingredients of.
     *
     * @param  array<int, Pick>  $picks
     * @return array<int, int>
     */
    public static function recipeIds(array $picks): array
    {
        $ids = [];

        foreach ($picks as $pick) {
            if ($pick->selection === NightSelection::Recipe && $pick->recipeId !== null) {
                $ids[$pick->recipeId] = true;
            }
        }

        return array_keys($ids);
    }
}
