<?php

namespace App\Planning;

use App\Grocery\MergeKey;
use DateTimeInterface;

/**
 * The raw-split rule (MM-11): which dinners of a window split a bulk pack, and
 * whether the raw half keeps for the second.
 *
 * Plain values in and out, no database (AGENTS.md). The picker asks it what a
 * candidate would do (fitOf()), and the planner asks it what a saved window says
 * (pairs()), so the preference the picker leans on and the notes the household
 * reads are the same rule.
 *
 * The rule, per pack:
 *
 *   - the dinners on the window that use the pack, in night order, split it two
 *     at a time: the first two share one pack, the next two the next. "Pair two
 *     meals" is the ticket's word, so a third dinner on the same pack is a pack of
 *     its own and gets no note;
 *   - a split keeps raw when its second dinner falls within the pack's fridge
 *     life, counted from the shopping day (BulkPack::keepsRawOn());
 *   - a dinner that uses two packs (tacos: beef and tortillas) is paired on each
 *     of them separately.
 *
 * Pairing in night order is also the best pairing there is: if the second of two
 * consecutive dinners is past the fridge life, every later one is too.
 */
final class RawSplitPairing
{
    /**
     * Every split on a window, ordered by the first half's night, then pack name.
     *
     * @param  array<int, PlannedMeal>  $meals  the recipes on the window, any order
     * @param  DateTimeInterface|null  $today  the kitchen's date, so a note never names a
     *                                         shopping day gone by as the day to freeze (MM-27)
     * @return array<int, RawSplit>
     */
    public static function pairs(array $meals, DateTimeInterface $shoppingDate, ?DateTimeInterface $today = null): array
    {
        $byPack = [];
        $packs = [];

        foreach (self::inNightOrder($meals) as $meal) {
            foreach ($meal->recipe->bulkPacks as $pack) {
                $packs[$pack->id] ??= $pack;
                $byPack[$pack->id][] = $meal;
            }
        }

        $splits = [];

        foreach ($byPack as $packId => $using) {
            $pack = $packs[$packId];

            for ($i = 0; $i + 1 < count($using); $i += 2) {
                $splits[] = new RawSplit(
                    pack: $pack,
                    first: $using[$i],
                    second: $using[$i + 1],
                    keepsRaw: $pack->keepsRawOn($shoppingDate, $using[$i + 1]->date),
                    keepsUntil: $pack->keepsRawUntil($shoppingDate),
                    shoppingDate: $shoppingDate,
                    today: $today,
                );
            }
        }

        usort($splits, fn (RawSplit $a, RawSplit $b) => [$a->first->date, $a->pack->name] <=> [$b->first->date, $b->pack->name]);

        return $splits;
    }

    /**
     * What a candidate dinner would do to the window's packs, judged by the same
     * rule as the saved window: put it on its night beside the meals already there,
     * pair the lot, and see which splits it lands in.
     *
     * Past the fridge life on any pack outranks keeping raw on another: a dinner
     * that would leave raw tortillas a day too long is not a good pair because the
     * beef would have kept.
     *
     * @param  array<int, PlannedMeal>  $planned  the other nights' recipes
     */
    public static function fitOf(array $planned, PlannedMeal $candidate, DateTimeInterface $shoppingDate): SplitFit
    {
        if ($candidate->recipe->bulkPacks === []) {
            return SplitFit::Unpaired;
        }

        $fit = SplitFit::Unpaired;

        foreach (self::pairs([...$planned, $candidate], $shoppingDate) as $split) {
            if ($split->first !== $candidate && $split->second !== $candidate) {
                continue;
            }

            if (! $split->keepsRaw) {
                return SplitFit::PastFridgeLife;
            }

            $fit = SplitFit::KeepsRaw;
        }

        return $fit;
    }

    /**
     * The planner's split notes, one string per night, keyed "YYYY-MM-DD".
     *
     * A night that halves two packs gets both sentences, in pack order.
     *
     * @param  array<int, RawSplit>  $splits
     * @return array<string, string>
     */
    public static function notesByDate(array $splits): array
    {
        $notes = [];

        foreach ($splits as $split) {
            foreach ([$split->first, $split->second] as $half) {
                $notes[$half->date->toDateString()][] = (string) $split->noteFor($half->date);
            }
        }

        ksort($notes);

        return array_map(fn (array $sentences) => implode(' ', $sentences), $notes);
    }

    /**
     * How a grocery line for this ingredient names the dinner on this night, when
     * the ingredient is a pack being split that night: "Beef Bulgogi Mon". Null
     * otherwise, and the line names the dinner as it always has.
     *
     * The line is the ingredient named like the pack, compared the way the list
     * compares names (MergeKey), so "ground beef" on a recipe is the "Ground beef"
     * pack.
     *
     * @param  array<int, RawSplit>  $splits
     */
    public static function listLabel(array $splits, string $ingredient, DateTimeInterface $night): ?string
    {
        return self::splitFor($splits, $ingredient, $night)?->listLabelFor($night);
    }

    /**
     * The split this ingredient is half of on this night: the ingredient named like
     * the pack (MergeKey), on one of its two nights. Null when it is no split's.
     *
     * @param  array<int, RawSplit>  $splits
     */
    public static function splitFor(array $splits, string $ingredient, DateTimeInterface $night): ?RawSplit
    {
        $name = MergeKey::normalise($ingredient);

        foreach ($splits as $split) {
            if (MergeKey::normalise($split->pack->name) === $name && $split->involves($night)) {
                return $split;
            }
        }

        return null;
    }

    /**
     * @param  array<int, PlannedMeal>  $meals
     * @return array<int, PlannedMeal>
     */
    private static function inNightOrder(array $meals): array
    {
        // Stable, so two meals on one date (never on a real window) keep the order given.
        uasort($meals, fn (PlannedMeal $a, PlannedMeal $b) => $a->date <=> $b->date);

        return array_values($meals);
    }
}
