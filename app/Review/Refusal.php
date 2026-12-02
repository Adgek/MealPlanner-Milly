<?php

namespace App\Review;

use App\Planning\Exceptions\PlanningException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * What the plan page says when a change did not happen.
 *
 * Three things can stop one, and none of them is the household's mistake:
 *
 *   - **the planner refused** (PlanningException), which is how it says no
 *     today — a locked night re-rolled, a night that has gone by, the last
 *     freezer portion taken by the other phone. MM-19 is to redesign that
 *     contract; until then its sentence is already written for a person;
 *   - **the row is gone** (ModelNotFoundException): a night, a freezer item or a
 *     grocery line removed on the other phone between the page being drawn and
 *     the button being pressed;
 *   - **both phones wrote at once**, and MySQL broke the tie (a deadlock, or a
 *     lock-wait timeout against a rebuild holding the window's rows). Nothing
 *     was written, and pressing the button again is the whole fix.
 *
 * Anything else comes back null and is left to be a 500, because an error
 * nobody can see is how a bug lives for months (MM-23 learned that one).
 *
 * A plain class over a Throwable, so every sentence is unit-tested without a
 * database or a framework boot (AGENTS.md).
 */
final class Refusal
{
    /**
     * MySQL's two "you were both writing" errors: lock wait timeout exceeded,
     * and deadlock found.
     */
    private const LOCK_CONFLICTS = [1205, 1213];

    /**
     * The sentence to show the household, or null when this is not something the
     * page should swallow.
     */
    public static function of(Throwable $failure): ?string
    {
        return match (true) {
            $failure instanceof PlanningException => 'Nothing changed. '.$failure->getMessage(),
            $failure instanceof ModelNotFoundException => 'Nothing changed. Something on this page is not '
                .'there any more — this is the plan as it stands.',
            self::isLockConflict($failure) => 'Nothing changed. Both phones were changing the plan at the '
                .'same moment. Try that again.',
            default => null,
        };
    }

    /**
     * The sentence for a grocery list that could not be made again when the page
     * read it (MM-24).
     *
     * The dinner change went through before the list was touched, so the household
     * keeps the dinner. What they are shown is the list as it was last made, and
     * the sentence says so. A lock conflict is the transient case, when the other
     * phone was making the list at the same moment; anything else is a list that
     * really cannot be made from the plan as it stands.
     */
    public static function listNotMade(Throwable $failure): string
    {
        return self::isLockConflict($failure)
            ? 'The list was being made again just then, so this is the stored one. It catches up by itself.'
            : 'The shopping list could not be made again just now, so this is the list as it was last made. '
                .'Nothing you chose has been lost.';
    }

    /**
     * Did the database stop this because something else held what it needed?
     *
     * Read off the driver's error number rather than the message, which is the
     * only part of a QueryException that is not prose.
     */
    public static function isLockConflict(Throwable $failure): bool
    {
        return $failure instanceof QueryException
            && in_array((int) ($failure->errorInfo[1] ?? 0), self::LOCK_CONFLICTS, true);
    }
}
