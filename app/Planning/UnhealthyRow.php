<?php

namespace App\Planning;

use DateTimeInterface;

/**
 * How the plan page says that unhealthy dinners land in a row (MM-49): the warning on a
 * night, and the mark beside a meal in the "Put a dinner on by hand" list.
 *
 * Words only, over plain values. Whether there is anything to say is UnhealthyNights',
 * the same count the picker goes by (MM-48).
 */
final class UnhealthyRow
{
    private const ORDINALS = [2 => 'Second', 'Third', 'Fourth', 'Fifth', 'Sixth', 'Seventh'];

    /**
     * "Second unhealthy dinner in a row, after Quick Pasta on Mon 7 Dec."
     *
     * @param  int  $place  UnhealthyNights::placeInRow(), 2 or more
     * @param  string  $before  the dinner on the night before
     */
    public static function warning(int $place, string $before, DateTimeInterface $nightBefore): string
    {
        return sprintf(
            '%s in a row, after %s on %s.',
            self::isLongerThanCounted($place)
                ? 'More than '.PlanningRules::MOST_UNHEALTHY_DINNERS_IN_A_ROW.' unhealthy dinners'
                : self::ORDINALS[$place].' unhealthy dinner',
            $before,
            $nightBefore->format('D j M'),
        );
    }

    /**
     * "makes 2 unhealthy in a row", for a meal that would go over the limit.
     *
     * The whole row and not the night's place in it: beside Monday's choices, Tuesday's
     * dinner is what makes it two.
     *
     * @param  int  $inARow  UnhealthyNights::inARowWith()
     */
    public static function mark(int $inARow): string
    {
        return sprintf(
            'makes %s unhealthy in a row',
            self::isLongerThanCounted($inARow)
                ? 'more than '.PlanningRules::MOST_UNHEALTHY_DINNERS_IN_A_ROW
                : $inARow,
        );
    }

    /**
     * MealPlanner::unhealthyNightsAround() reads as many nights either side as the
     * longest row Settings allows. A row longer than that may have started earlier
     * still, so its number isn't said. "More than" is always true.
     */
    private static function isLongerThanCounted(int $nights): bool
    {
        return $nights > PlanningRules::MOST_UNHEALTHY_DINNERS_IN_A_ROW;
    }
}
