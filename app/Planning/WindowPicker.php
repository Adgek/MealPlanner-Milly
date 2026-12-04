<?php

namespace App\Planning;

use DateTimeInterface;

/**
 * Dinner for every night of a shopping window.
 *
 * The window is where the rules that span nights live: a meal is used once, a
 * freezer portion is spoken for once, and a night the household has locked keeps
 * what it has while still counting against the rest.
 *
 * Nights are picked in date order, so the plan reads the way it is cooked and the
 * same seed always produces the same window.
 */
final class WindowPicker
{
    public function __construct(private readonly NightPicker $nights) {}

    public static function fromSettings(): self
    {
        return new self(NightPicker::fromSettings());
    }

    public function nightPicker(): NightPicker
    {
        return $this->nights;
    }

    /**
     * Pick for each night given, keeping the picks the household already owns.
     *
     * @param  array<int, NightBrief>  $briefs  the nights to pick for, in date order
     * @param  array<int, Pick>  $keep  picks that stay as they are — locked nights, and
     *                                  on a first roll any night already planned. Their
     *                                  meals are counted, so nothing repeats, but their
     *                                  freezer portions are left alone: those were taken
     *                                  out of the stash when the night was planned.
     * @param  DateTimeInterface|null  $shoppingDate  the shop the window is for. Given, the
     *                                                draw prefers dinners that split a
     *                                                bulk pack inside its fridge life
     *                                                (MM-11); left out, every night is
     *                                                drawn on its own, as MM-6 did
     * @return array<int, Pick> one per night given, in date order
     */
    public function pick(array $briefs, MealPool $pool, SeededRandom $random, array $keep = [], ?DateTimeInterface $shoppingDate = null): array
    {
        $window = $shoppingDate === null ? null : new WindowMeals($shoppingDate);

        foreach ($keep as $kept) {
            if (($key = $kept->mealKey()) !== null) {
                $pool->markUsed($key);
            }

            $window = $this->withMeal($window, $pool, $kept);
        }

        $picks = [];

        foreach ($this->inDateOrder($briefs) as $brief) {
            $pick = $this->nights->pick($brief, $pool, $random, window: $window);
            $window = $this->withMeal($window, $pool, $pick);
            $picks[] = $pick;
        }

        return $picks;
    }

    /**
     * The window with one more night's recipe on it, so the nights after it can
     * pair with it. A freezer meal, a night off and a recipe no longer in the vault
     * carry no packs the pool knows of, and add nothing.
     */
    private function withMeal(?WindowMeals $window, MealPool $pool, Pick $pick): ?WindowMeals
    {
        if ($window === null || $pick->recipeId === null) {
            return $window;
        }

        $option = $pool->option('recipe:'.$pick->recipeId);

        return $option instanceof RecipeOption
            ? $window->with(new PlannedMeal($pick->night->date, $option))
            : $window;
    }

    /**
     * @param  array<int, NightBrief>  $briefs
     * @return array<int, NightBrief>
     */
    private function inDateOrder(array $briefs): array
    {
        usort($briefs, fn (NightBrief $a, NightBrief $b) => $a->date <=> $b->date);

        return $briefs;
    }
}
