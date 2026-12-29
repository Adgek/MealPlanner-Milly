<?php

namespace App\Planning;

use DateTimeInterface;

/**
 * The nights with an unhealthy dinner on them, and how many of those come in a row
 * (MM-48, decided in MM-43).
 *
 * "In a row" is consecutive calendar dates, whichever shop the nights belong to. A
 * night that isn't in the set ends the row: a healthy or medium dinner, one nobody has
 * rated, a freezer meal, a night off, or a night with nothing planned.
 *
 * It is the one place that counts. The picker asks it before a draw, about a night it
 * is about to fill. The plan page's warning (MM-49) asks it about dinners already
 * there. Plain dates in, numbers out, no database (AGENTS.md).
 */
final class UnhealthyNights
{
    /** @var array<string, true> keyed "YYYY-MM-DD" */
    private array $dates = [];

    /**
     * @param  iterable<DateTimeInterface>  $nights  in any order; repeats count once
     */
    public function __construct(iterable $nights = [])
    {
        foreach ($nights as $night) {
            $this->dates[$night->format('Y-m-d')] = true;
        }
    }

    public function with(DateTimeInterface $night): self
    {
        $updated = clone $this;
        $updated->dates[$night->format('Y-m-d')] = true;

        return $updated;
    }

    public function has(DateTimeInterface $night): bool
    {
        return isset($this->dates[$night->format('Y-m-d')]);
    }

    /**
     * Where an unhealthy dinner on this night comes in its row, counting from the
     * first: 2 is "the second unhealthy dinner in a row". The nights after it don't
     * count. The night itself does, whether it is in the set or not.
     */
    public function placeInRow(DateTimeInterface $night): int
    {
        return 1 + $this->countFrom($night, -1);
    }

    /**
     * How long the whole row is with an unhealthy dinner on this night, looking at the
     * nights before and after it. The night itself counts, in the set or not.
     */
    public function inARowWith(DateTimeInterface $night): int
    {
        return $this->placeInRow($night) + $this->countFrom($night, 1);
    }

    /**
     * Would an unhealthy dinner on this night make more in a row than the household
     * allows? Never when they allow 0, which is how the rule is turned off.
     */
    public function tooManyWith(DateTimeInterface $night, int $allowed): bool
    {
        return $allowed > 0 && $this->inARowWith($night) > $allowed;
    }

    /**
     * Is there an unhealthy dinner on this night that takes its row past what the
     * household allows (MM-49)? The nights before it in the row are not past it, so
     * a warning lands on the dinner that went over. Never when they allow 0.
     */
    public function isPastLimitOn(DateTimeInterface $night, int $allowed): bool
    {
        return $allowed > 0 && $this->has($night) && $this->placeInRow($night) > $allowed;
    }

    /**
     * The nights in the set next to this one, going one way until the first gap.
     */
    private function countFrom(DateTimeInterface $night, int $step): int
    {
        $count = 0;
        $date = CalendarDate::of($night)->addDays($step);

        while ($this->has($date)) {
            $count++;
            $date = $date->addDays($step);
        }

        return $count;
    }
}
