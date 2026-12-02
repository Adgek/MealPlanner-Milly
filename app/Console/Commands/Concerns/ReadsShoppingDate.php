<?php

namespace App\Console\Commands\Concerns;

use App\Planning\CalendarDate;
use App\Planning\MealPlanner;
use App\Planning\ShoppingWindow;
use InvalidArgumentException;

/**
 * The `--shopping-date` option `milly:plan` and `milly:groceries` share.
 *
 * Only a real YYYY-MM-DD date is read (MM-20). Both commands used to hand the
 * option to a parser that reads almost anything: "tomorrow" was accepted, and
 * "05/01/2026" planned the 1st of May, because PHP reads slashes US-style — so
 * the household could be shown, and have saved, a plan for a shop they did not
 * mean, with nothing to say so. Now anything else is refused with a sentence
 * that says how to write the date.
 */
trait ReadsShoppingDate
{
    /**
     * The window the command is about: the one the next shop is for, or the one
     * a shop on `--shopping-date` covers.
     *
     * @throws InvalidArgumentException when the date is not written YYYY-MM-DD
     */
    private function window(MealPlanner $planner): ShoppingWindow
    {
        $written = $this->option('shopping-date');

        // The flag with no date after it reads as null, exactly like no flag at
        // all — so ask whether it was typed. Somebody who typed
        // `--shopping-date` meant a particular shop, and being handed the next
        // one instead, saved, is the mistake this trait exists to stop.
        if (! $this->input->hasParameterOption('--shopping-date')) {
            return $planner->nextWindow();
        }

        if ($written === null || trim((string) $written) === '') {
            throw new InvalidArgumentException(
                '--shopping-date takes a date written YYYY-MM-DD, like 2026-01-14, and none was given.',
            );
        }

        try {
            $date = CalendarDate::parse((string) $written);
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException(sprintf(
                '--shopping-date takes a date written YYYY-MM-DD, like 2026-01-14. "%s" is not one.',
                $written,
            ));
        }

        return $planner->windowFor($date);
    }
}
