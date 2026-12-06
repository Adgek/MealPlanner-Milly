<?php

namespace App\Kitchen;

use DateTimeInterface;
use RuntimeException;

/**
 * A kitchen project refusing, in words the household can act on (MM-12).
 *
 * The plan page passes the message on through App\Review\Refusal, as it does the
 * planner's own PlanningException, so a refusal is a sentence and never a 500.
 */
final class ProjectException extends RuntimeException
{
    /**
     * The second of two phones tapping "done" on the same project.
     */
    public static function alreadyDone(string $project, DateTimeInterface $doneOn, bool $fillsTheFreezer = true): self
    {
        return new self(sprintf(
            '%s was already marked done on %s%s',
            $project,
            $doneOn->format('D j M'),
            $fillsTheFreezer ? ', so its portions are in the freezer count once.' : '.',
        ));
    }

    /**
     * "Done" before the shop that buys for the block: the ingredients are not in
     * the house yet, so it is a mis-tap.
     */
    public static function notYet(string $project, DateTimeInterface $prepDate, DateTimeInterface $shoppingDate): self
    {
        return new self(sprintf(
            '%s is on the %s prep block, and the %s shop buys for it. Mark it done once it is made.',
            $project,
            $prepDate->format('D j M'),
            $shoppingDate->format('D j M'),
        ));
    }

    /**
     * "Done" on a window that is over: the plan page does not show it any more,
     * and the project's editor is where a late record is put right.
     */
    public static function windowOver(string $project, DateTimeInterface $prepDate): self
    {
        return new self(sprintf(
            '%s was on the %s prep block, and that window is over. Set when it was last made on its page under Kitchen.',
            $project,
            $prepDate->format('D j M'),
        ));
    }
}
