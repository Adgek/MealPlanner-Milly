<?php

namespace App\Kitchen;

use App\Planning\CalendarDate;
use Carbon\CarbonImmutable;

/**
 * Which kitchen projects go on a plan's prep block (MM-12): the rule
 * KitchenProjects::placeOn() writes down, over plain values, unit-tested with no
 * database (AGENTS.md, tests/Unit/Kitchen/BlockPlacementsTest.php).
 *
 *   - A plan that has gone by, or a block that has gone by, is left alone: what
 *     was on it is the record of it.
 *   - A window with no block keeps the projects that are done and loses the ones
 *     not done whose block is still ahead (the shopping days or the prep day moved).
 *   - **The plan holding the block wins it**: other plans' unfinished rows for the
 *     same date come off them, as a night does (MM-6), and those projects are
 *     judged here like any other.
 *   - A project **done** on this block stays, whatever its cadence says now.
 *   - A project **not done yet** is re-judged: still due, it stays (with its reason
 *     refreshed); not due any more, it comes off.
 *   - A project **not on it yet** goes on when it is due by the block
 *     (ProjectCadence) — unless it is still waiting on another plan's block, today
 *     or later: **one upcoming block at a time**, so it is not bought for twice.
 */
final class BlockPlacements
{
    /**
     * @template TKey of array-key
     *
     * @param  CarbonImmutable|null  $block  the night of the window on the prep weekday (PrepBlockPlacement::prepDateIn())
     * @param  array<TKey, ProjectCadence>  $projects  every project, in the order they should be placed
     * @param  array<TKey, array{done: bool, prepDate: CarbonImmutable}>  $ours  this plan's placements
     * @param  array<int, TKey>  $waitingElsewhere  projects with an unfinished placement on another plan, today or later
     * @param  array<int, TKey>  $othersOnTheBlock  projects with an unfinished placement on another plan for this same block
     * @return BlockChanges<TKey>
     */
    public static function decide(
        ?CarbonImmutable $block,
        CarbonImmutable $today,
        bool $planHasPassed,
        array $projects,
        array $ours = [],
        array $waitingElsewhere = [],
        array $othersOnTheBlock = [],
    ): BlockChanges {
        $today = CalendarDate::of($today);

        if ($planHasPassed) {
            return new BlockChanges;
        }

        if ($block === null) {
            $remove = [];

            foreach ($ours as $key => $row) {
                if (! $row['done'] && ! CalendarDate::of($row['prepDate'])->lessThan($today)) {
                    $remove[] = $key;
                }
            }

            return new BlockChanges(remove: $remove);
        }

        $block = CalendarDate::of($block);

        if ($block->lessThan($today)) {
            return new BlockChanges;
        }

        // Taken from the other plans, so no longer waiting there.
        $waiting = array_flip(array_diff($waitingElsewhere, $othersOnTheBlock));
        $add = [];
        $refresh = [];
        $remove = [];

        foreach ($projects as $key => $project) {
            $row = $ours[$key] ?? null;

            if ($row !== null && $row['done']) {
                continue;
            }

            $reason = $project->reasonBy($block);

            match (true) {
                $row !== null && $reason === null => $remove[] = $key,
                $row !== null => $refresh[$key] = $reason,
                $reason === null, isset($waiting[$key]) => null,
                default => $add[$key] = $reason,
            };
        }

        return new BlockChanges($add, $refresh, $remove, takeTheBlock: $othersOnTheBlock !== []);
    }
}
