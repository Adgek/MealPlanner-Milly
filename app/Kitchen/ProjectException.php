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
}
