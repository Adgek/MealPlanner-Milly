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

    public function __construct(DateTimeInterface $date, public readonly RecipeOption $recipe)
    {
        $this->date = CalendarDate::of($date);
    }

    public function label(): string
    {
        return $this->date->format('D j M');
    }
}
