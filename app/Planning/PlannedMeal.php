<?php

namespace App\Planning;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * A recipe on a night of the window: what the raw-split rule pairs (MM-11).
 */
final class PlannedMeal
{
    public readonly CarbonImmutable $date;

    /**
     * The kitchen's date this dinner was put on its night (`plan_nights.meal_chosen_on`,
     * MM-27), or null when that is not known: read as "in time". A split is as old as
     * the later of its two dinners.
     */
    public readonly ?CarbonImmutable $chosenOn;

    public function __construct(DateTimeInterface $date, public readonly RecipeOption $recipe, ?DateTimeInterface $chosenOn = null)
    {
        $this->date = CalendarDate::of($date);
        $this->chosenOn = $chosenOn === null ? null : CalendarDate::of($chosenOn);
    }

    public function label(): string
    {
        return $this->date->format('D j M');
    }
}
