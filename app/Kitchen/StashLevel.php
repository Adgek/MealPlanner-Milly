<?php

namespace App\Kitchen;

/**
 * The freezer stash's two pieces of arithmetic (MM-12): when a freezer meal is
 * running low, and what a finished batch does to the count.
 *
 * The threshold is the household's `low_freezer_stash_portions` setting (MM-4,
 * default 2), which the Settings page already describes as "Warn when the
 * 80%-prepped stash drops to this many portions. Zero means never warn." So:
 *
 *   - low means **at or below** the warning level ("drops to this many");
 *   - a warning level of **0 never warns**, not even for an empty box;
 *   - a freezer meal the household **retired** (MM-15) is never low: its portions
 *     are still counted, but nothing is planned around it, so there is nothing to
 *     restock it for.
 *
 * Plain values, unit-tested with no database (AGENTS.md).
 */
final class StashLevel
{
    /**
     * The most portions one stash item counts. The stash form on /kitchen refuses
     * more (MM-15), and validates every row it saves, so a count pushed past it by
     * a finished batch would make that form unsavable. A batch tops up to here.
     */
    public const MOST_PORTIONS = 99;

    public static function isLow(int $portions, int $threshold, bool $retired = false): bool
    {
        return ! $retired && $threshold > 0 && $portions <= $threshold;
    }

    /**
     * The count after a finished batch goes in, stopping at MOST_PORTIONS. A count
     * already above it (typed before the form refused it) is never lowered.
     */
    public static function restocked(int $portions, int $adding): int
    {
        return max($portions, min(self::MOST_PORTIONS, $portions + max(0, $adding)));
    }
}
