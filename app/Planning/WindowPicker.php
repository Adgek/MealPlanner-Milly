<?php

namespace App\Planning;

use DateTimeInterface;

/**
 * Dinner for every night of a shopping window.
 *
 * The window is where the rules that span nights live: a meal is used once, a
 * freezer portion is spoken for once, unhealthy dinners don't pile up in a row
 * (MM-48), and a night the household has locked keeps what it has while still
 * counting against the rest.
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
     * @param  array<int, PlannedMeal>  $keptMeals  the kept nights' recipes as the nights
     *                                              hold them, packs included (MM-27). A
     *                                              locked night can hold a recipe the
     *                                              household has since retired, which the
     *                                              pool no longer knows; its beef is still
     *                                              bought, so the draw has to pair with
     *                                              it. A kept recipe not given here is
     *                                              looked up in the pool, as before
     * @param  UnhealthyNights  $unhealthy  the nights that already hold an unhealthy
     *                                      dinner (MM-48): the nights either side of the
     *                                      window, and the window's own kept nights
     * @return array<int, Pick> one per night given, in date order
     */
    public function pick(
        array $briefs,
        MealPool $pool,
        SeededRandom $random,
        array $keep = [],
        ?DateTimeInterface $shoppingDate = null,
        array $keptMeals = [],
        UnhealthyNights $unhealthy = new UnhealthyNights,
    ): array {
        $window = $shoppingDate === null ? null : new WindowMeals($shoppingDate);
        $kept = [];

        foreach ($keptMeals as $meal) {
            $kept[$meal->date->toDateString().' '.$meal->recipe->id] = $meal;
        }

        foreach ($keep as $pick) {
            if (($key = $pick->mealKey()) !== null) {
                $pool->markUsed($key);
            }

            $meal = $pick->recipeId === null ? null : ($kept[$pick->night->date->toDateString().' '.$pick->recipeId] ?? null);

            [$window, $unhealthy] = $this->withMeal($window, $unhealthy, $pool, $pick, $meal);
        }

        $picks = [];

        foreach ($this->inDateOrder($briefs) as $brief) {
            $pick = $this->nights->pick($brief, $pool, $random, window: $window, unhealthy: $unhealthy);
            [$window, $unhealthy] = $this->withMeal($window, $unhealthy, $pool, $pick);
            $picks[] = $pick;
        }

        return $picks;
    }

    /**
     * Count a kept dinner just like a fresh pick. A retired recipe on a lock
     * comes from the night itself, because the pool no longer knows it.
     * Only the split needs a shopping date.
     *
     * @return array{?WindowMeals, UnhealthyNights}
     */
    private function withMeal(?WindowMeals $window, UnhealthyNights $unhealthy, MealPool $pool, Pick $pick, ?PlannedMeal $meal = null): array
    {
        if ($meal === null && $pick->recipeId !== null) {
            $option = $pool->option('recipe:'.$pick->recipeId);

            if ($option instanceof RecipeOption) {
                $meal = new PlannedMeal($pick->night->date, $option);
            }
        }

        if ($meal === null) {
            return [$window, $unhealthy];
        }

        return [
            $window?->with($meal),
            $meal->recipe->isUnhealthy() ? $unhealthy->with($meal->date) : $unhealthy,
        ];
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
