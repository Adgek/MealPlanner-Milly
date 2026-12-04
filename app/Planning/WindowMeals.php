<?php

namespace App\Planning;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * What the picker knows about the rest of the window when it draws one night
 * (MM-11): the shopping day the fridge life counts from, and the recipes already on
 * the window's other nights.
 *
 * It is how a pair is seen from one night: Monday's bulgogi is on the window when
 * Tuesday is drawn, and so are Tuesday's tacos when Monday alone is re-rolled.
 */
final class WindowMeals
{
    public readonly CarbonImmutable $shoppingDate;

    /**
     * @param  array<int, PlannedMeal>  $meals
     */
    public function __construct(DateTimeInterface $shoppingDate, public readonly array $meals = [])
    {
        $this->shoppingDate = CalendarDate::of($shoppingDate);
    }

    public function with(PlannedMeal $meal): self
    {
        return new self($this->shoppingDate, [...$this->meals, $meal]);
    }

    /**
     * What this dinner on this night would do to the window's packs.
     */
    public function fitOf(PlannedMeal $candidate): SplitFit
    {
        return RawSplitPairing::fitOf($this->meals, $candidate, $this->shoppingDate);
    }
}
