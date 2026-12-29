<?php

namespace App\Planning;

use App\Enums\EffortTier;
use Carbon\CarbonImmutable;

/**
 * Dinner for one night: every picking rule, in one place.
 *
 * The rules, in the order they are applied (ticket MM-6, AppPlan.md "Smart Meal
 * Randomization"):
 *
 *   1. Nobody cooking? No recipe. That is leftovers or eating out, not a failure.
 *   2. How much time is there? The weekly schedule says, and a solo night for my
 *      partner narrows it (PlanningRules).
 *   3. Who can cook it? My nights take recipes tagged me or both, my partner's
 *      take partner or both, and on a night we cook together anything goes.
 *   4. Does it fit the time? A recipe's effort tier must be at most the time there
 *      is.
 *   5. Is it still free? Nothing is used twice in one window, and a freezer meal
 *      needs a portion left.
 *   6. Then chance, weighted towards meals we haven't cooked recently — so the
 *      vault gets turned over instead of the same three dinners coming up, which
 *      is the whole point of randomizing.
 *   7. No more unhealthy dinners in a row than the household allows (MM-48): a
 *      recipe that would make one too many is left out while anything else fits.
 *      See leaveOutUnhealthy(). It goes before the raw split, because a second
 *      half past its fridge life can still be frozen.
 *   8. Bent towards a raw split (MM-11): a recipe that would share a bulk pack
 *      with a dinner already on the window, inside the pack's fridge life, is
 *      favoured, and one that would be its second half past that life is left
 *      out while another recipe fits. See bendForRawSplits().
 *
 * Nothing fits? Say so, with the reason, and let the rest of the plan go ahead.
 *
 * A freezer meal is spent on my partner's solo nights and on chaos nights (the
 * gate is PlanningRules::allowsFreezerMealOn()). Its recency is the last night
 * one of its portions was spent on, so a stash item draws like a recipe with the
 * same history; it is still only one portion per window, because no meal repeats
 * inside a window.
 */
final class NightPicker
{
    public function __construct(private readonly PlanningRules $rules) {}

    public static function fromSettings(): self
    {
        return new self(PlanningRules::fromSettings());
    }

    public function rules(): PlanningRules
    {
        return $this->rules;
    }

    /**
     * Choose a meal for one night.
     *
     * The chosen meal is taken from the pool, so a later night in the same window
     * cannot pick it again and a freezer portion cannot be double-booked.
     *
     * @param  array<int, string>  $exclude  meal keys this roll must not land on —
     *                                       how a re-roll avoids handing back the
     *                                       same dinner
     * @param  WindowMeals|null  $window  the shopping day and the recipes on the
     *                                    window's other nights, so the draw can
     *                                    prefer a raw split (MM-11). Without it the
     *                                    night is drawn on its own, as before
     * @param  UnhealthyNights  $unhealthy  the nights around this one that already hold
     *                                      an unhealthy dinner, whichever shop they
     *                                      belong to (MM-48)
     */
    public function pick(
        NightBrief $brief,
        MealPool $pool,
        SeededRandom $random,
        array $exclude = [],
        ?WindowMeals $window = null,
        UnhealthyNights $unhealthy = new UnhealthyNights,
    ): Pick {
        if (! $brief->cooks()) {
            // The household's reason stays on the night it belongs to; the
            // planner has nothing of its own to say about a night off (MM-20).
            return Pick::nightOff($brief);
        }

        $timeAvailable = $this->rules->timeAvailableOn($brief);
        $excluded = array_fill_keys($exclude, true);

        $ruledOutByCook = 0;
        $ruledOutByTime = 0;
        $recipesTaken = 0;
        $recipes = [];

        foreach ($pool->recipes() as $option) {
            if (! $option->cookableOn($brief->cook)) {
                $ruledOutByCook++;

                continue;
            }

            if (! $option->fitsIn($timeAvailable)) {
                $ruledOutByTime++;

                continue;
            }

            if ($pool->isUsed($option->key()) || isset($excluded[$option->key()])) {
                $recipesTaken++;

                continue;
            }

            $recipes[] = $option;
        }

        $freezerAllowed = $this->rules->allowsFreezerMealOn($brief);
        $freezerEmpty = 0;
        $freezerTaken = 0;
        $freezerMeals = [];

        if ($freezerAllowed) {
            foreach ($pool->freezerMeals() as $option) {
                if ($pool->portionsAvailable($option) < 1) {
                    $freezerEmpty++;

                    continue;
                }

                if ($pool->isUsed($option->key()) || isset($excluded[$option->key()])) {
                    $freezerTaken++;

                    continue;
                }

                $freezerMeals[] = $option;
            }
        }

        /** @var array<int, MealOption> $candidates */
        $candidates = [...$recipes, ...$freezerMeals];

        if ($candidates === []) {
            return Pick::nothingFits($brief, $this->nothingFitsReason(
                brief: $brief,
                timeAvailable: $timeAvailable,
                recipesInVault: count($pool->recipes()),
                ruledOutByCook: $ruledOutByCook,
                ruledOutByTime: $ruledOutByTime,
                recipesTaken: $recipesTaken,
                freezerInStash: count($pool->freezerMeals()),
                freezerAllowed: $freezerAllowed,
                freezerEmpty: $freezerEmpty,
                freezerTaken: $freezerTaken,
            ));
        }

        $candidates = $this->leaveOutUnhealthy($brief, $candidates, $unhealthy);

        $weights = array_map(
            fn (MealOption $option) => $this->weight($option, $brief->date),
            $candidates,
        );

        if ($window !== null) {
            [$candidates, $weights] = $this->bendForRawSplits($brief, $candidates, $weights, $window);
        }

        $chosen = $candidates[$random->weightedIndex($weights)];

        $pool->take($chosen);

        // The pick carries the time the rules allowed, not the night's budget:
        // that is the number the choice was made against (MM-20).
        return $chosen instanceof FreezerOption
            ? Pick::freezerMeal($brief, $chosen, $timeAvailable)
            : Pick::recipe($brief, $chosen, $timeAvailable);
    }

    /**
     * Would this night take this meal at all?
     *
     * Only the rules that depend on the night — who is cooking and how long they
     * have. Used when a one-off override changes a night under a meal that was
     * already chosen: a 60-minute project survives my Saturday becoming a
     * 30-minute night only if it still fits, which it doesn't.
     */
    public function accepts(NightBrief $brief, MealOption $option): bool
    {
        if (! $brief->cooks()) {
            return false;
        }

        $timeAvailable = $this->rules->timeAvailableOn($brief);

        return match (true) {
            $option instanceof RecipeOption => $option->cookableOn($brief->cook)
                && $option->fitsIn($timeAvailable),
            $option instanceof FreezerOption => $this->rules->allowsFreezerMealOn($brief),
            default => false,
        };
    }

    /**
     * How strongly chance should favour this meal.
     *
     * One more day since we last ate it is one more ticket in the draw, up to the
     * household's lookback; anything older than that, or never cooked at all, is
     * as favoured as it gets. For a freezer meal "last cooked" is the last night a
     * portion was spent on (MM-18). Everything keeps at least one ticket, so a vault
     * we cooked through yesterday still produces dinner.
     */
    private function weight(MealOption $option, CarbonImmutable $night): int
    {
        $lookback = max(0, $this->rules->varietyLookbackDays);
        $lastCooked = $option->lastCookedBefore($night);

        if ($lastCooked === null) {
            return $lookback + 1;
        }

        return 1 + max(0, min(CalendarDate::daysBetween($lastCooked, $night), $lookback));
    }

    /**
     * Leave the unhealthy recipes out on a night where one more would be too many in a
     * row (MM-48).
     *
     * A strong preference, not a ban: when only unhealthy recipes fit, they all stay in,
     * because a night with an unhealthy dinner beats a night with none. A freezer meal
     * counts as something else that fits, so this can spend a portion that the draw
     * alone would have left in the box (docs/decisions.md, "What MM-48 added").
     *
     * With the rule off, or nothing to leave out, the candidates come back untouched, so
     * the same seed draws the same dinner it always did.
     *
     * @param  array<int, MealOption>  $candidates
     * @return array<int, MealOption>
     */
    private function leaveOutUnhealthy(NightBrief $brief, array $candidates, UnhealthyNights $unhealthy): array
    {
        if (! $unhealthy->tooManyWith($brief->date, $this->rules->unhealthyDinnersInARow)) {
            return $candidates;
        }

        $others = array_values(array_filter(
            $candidates,
            fn (MealOption $option) => ! ($option instanceof RecipeOption && $option->isUnhealthy()),
        ));

        return $others === [] ? $candidates : $others;
    }

    /**
     * Lean the draw towards a raw split, and away from one past the fridge life
     * (MM-11, AppPlan.md "Bulk Ingredient Synergy").
     *
     * A preference, not a rule, so it bends the weights rather than replacing them:
     *
     *   - a recipe that would split a bulk pack with a dinner already on the window,
     *     with the raw half still good on the second night, gets the household's
     *     `raw_split_preference` (PlanningRules, 10 to start) times its tickets.
     *     At 1 there is no preference, and the draw is the plain one. Recency still counts: a partner cooked last night is
     *     two tickets, so twenty, against twenty-two for a dinner never cooked;
     *   - a recipe that would be the second half past the pack's fridge life is
     *     left out of the draw, **as long as another recipe fits the night**. When
     *     none does it stays in, because a dinner beats a preference, and the plan
     *     then tells the first night to freeze the second half (RawSplit).
     *
     * **The freezer's share of the draw does not move** (MM-18: pairing must not
     * quietly drain or close the stash). Only recipes are weighed against recipes,
     * so the stash's weights are scaled by the same factor the recipes' total moved
     * by, and the chance of a freezer meal is exactly what the plain draw gives it.
     * Everything is multiplied through by the recipes' old total instead of divided,
     * to stay in whole tickets.
     *
     * When no candidate would split anything, the candidates and weights come back
     * untouched, so the same seed draws the same dinner it always did.
     *
     * @param  array<int, MealOption>  $candidates
     * @param  array<int, int>  $weights
     * @return array{0: array<int, MealOption>, 1: array<int, int>}
     */
    private function bendForRawSplits(NightBrief $brief, array $candidates, array $weights, WindowMeals $window): array
    {
        $fits = [];

        foreach ($candidates as $i => $option) {
            $fits[$i] = $option instanceof RecipeOption
                ? $window->fitOf(new PlannedMeal($brief->date, $option))
                : SplitFit::Unpaired;
        }

        if (! in_array(SplitFit::KeepsRaw, $fits, true) && ! in_array(SplitFit::PastFridgeLife, $fits, true)) {
            return [$candidates, $weights];
        }

        $isRecipe = fn (int $i) => $candidates[$i] instanceof RecipeOption;

        $anotherRecipeFits = false;

        foreach ($fits as $i => $fit) {
            if ($isRecipe($i) && $fit !== SplitFit::PastFridgeLife) {
                $anotherRecipeFits = true;
            }
        }

        $recipesBefore = 0;
        $recipesAfter = 0;
        $bent = [];

        foreach ($candidates as $i => $option) {
            if (! $isRecipe($i)) {
                continue;
            }

            $recipesBefore += $weights[$i];

            $bent[$i] = match (true) {
                $fits[$i] === SplitFit::PastFridgeLife && $anotherRecipeFits => 0,
                $fits[$i] === SplitFit::KeepsRaw => $weights[$i] * max(1, $this->rules->rawSplitPreference),
                default => $weights[$i],
            };

            $recipesAfter += $bent[$i];
        }

        // Past the fridge life with nothing else to cook, and nothing to pair:
        // the draw is the plain one, seed for seed.
        if ($bent === array_intersect_key($weights, $bent)) {
            return [$candidates, $weights];
        }

        $keptCandidates = [];
        $keptWeights = [];

        foreach ($candidates as $i => $option) {
            if ($isRecipe($i)) {
                if ($bent[$i] === 0) {
                    continue;
                }

                $keptCandidates[] = $option;
                $keptWeights[] = $bent[$i] * $recipesBefore;

                continue;
            }

            $keptCandidates[] = $option;
            $keptWeights[] = $weights[$i] * $recipesAfter;
        }

        return [$keptCandidates, $keptWeights];
    }

    /**
     * Why nothing fitted: the counts, not a sentence.
     *
     * The reason names the cook, and what the household calls the two cooks is a
     * setting (MM-4). Rendering it here would mean reading the database from the
     * one class that must not, and storing the result would bake a name into a row
     * that a later rename could never repair. So the picker counts, and whatever
     * shows a person the reason renders it (NothingFitsReason::render()).
     */
    private function nothingFitsReason(
        NightBrief $brief,
        EffortTier $timeAvailable,
        int $recipesInVault,
        int $ruledOutByCook,
        int $ruledOutByTime,
        int $recipesTaken,
        int $freezerInStash,
        bool $freezerAllowed,
        int $freezerEmpty,
        int $freezerTaken,
    ): NothingFitsReason {
        return new NothingFitsReason(
            cook: $brief->cook,
            timeAvailable: $timeAvailable,
            // Only when the solo rule actually narrowed the night, so "needs more
            // than 15 min" doesn't look like a mistake on a 60-minute Saturday.
            cappedFrom: $brief->isPartnerSolo() && $timeAvailable !== $brief->timeBudget
                ? $brief->timeBudget
                : null,
            recipesInVault: $recipesInVault,
            ruledOutByCook: $ruledOutByCook,
            ruledOutByTime: $ruledOutByTime,
            recipesTaken: $recipesTaken,
            freezerInStash: $freezerInStash,
            freezerAllowed: $freezerAllowed,
            freezerEmpty: $freezerEmpty,
            freezerTaken: $freezerTaken,
        );
    }
}
