<?php

namespace App\Kitchen;

use App\Enums\ProjectDueReason;
use App\Enums\Weekday;
use App\Planning\CalendarDate;
use App\Planning\ShoppingWindow;
use App\Settings\HouseholdSettings;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Which prep block a due kitchen project goes on (MM-12).
 *
 * The prep block is one weekday in Settings (MM-4: "the prep block stays a single
 * weekly block"), so there is no weekday written in here: change it to Thursday
 * and the placements follow.
 *
 *   - **A project goes on the first prep block on or after the day it comes
 *     due** (ProjectCadence). One that is overdue, never done, or pulled forward
 *     by a low stash goes on the next block from today; a block that has gone by
 *     is never chosen.
 *   - **A prep block belongs to the shopping window whose nights include its
 *     date**, exactly as a dinner on that date does, so the shop that buys that
 *     night's dinner buys the block's ingredients too. A window is calendar dates
 *     and the shop's time is not part of it (MM-6), so a prep block on a shopping
 *     day is fed by the shop *before*, like that night's dinner. With the starting
 *     settings, Sunday's shop buys Mon–Wed and Monday's prep block.
 *     `ShoppingCalendar::windowCovering($prepDate)` is that window.
 *
 * A window is at most seven nights, so it holds at most one prep block.
 *
 * Plain values, unit-tested with no database (AGENTS.md).
 */
final class PrepBlockPlacement
{
    public function __construct(
        public readonly Weekday $prepDay,
    ) {}

    public static function fromSettings(): self
    {
        return new self(HouseholdSettings::prepBlock()['weekday']);
    }

    /**
     * The night of a window that the prep block falls on, or null when the
     * window has none.
     */
    public function prepDateIn(ShoppingWindow $window): ?CarbonImmutable
    {
        foreach ($window->nights() as $night) {
            if (Weekday::fromDate($night) === $this->prepDay) {
                return $night;
            }
        }

        return null;
    }

    /**
     * The first prep block on or after a date.
     */
    public function nextBlockOnOrAfter(DateTimeInterface $date): CarbonImmutable
    {
        $day = CalendarDate::of($date);

        while (Weekday::fromDate($day) !== $this->prepDay) {
            $day = $day->addDay();
        }

        return $day;
    }

    /**
     * The prep block a project goes on, seen from today: the first one on or
     * after the day it comes due, and never one that has gone by.
     */
    public function blockFor(ProjectCadence $project, DateTimeInterface $today): CarbonImmutable
    {
        $today = CalendarDate::of($today);
        $due = $project->dueOn();
        $from = $due === null || $project->stashLow || $due->lessThan($today) ? $today : $due;

        return $this->nextBlockOnOrAfter($from);
    }

    /**
     * The projects that go on this window's prep block, and why, in the order
     * given. Empty when the window has no prep block.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, ProjectCadence>  $projects
     * @return array<TKey, ProjectDueReason>
     */
    public function dueIn(ShoppingWindow $window, array $projects): array
    {
        $block = $this->prepDateIn($window);

        if ($block === null) {
            return [];
        }

        $due = [];

        foreach ($projects as $key => $project) {
            if (($reason = $project->reasonBy($block)) !== null) {
                $due[$key] = $reason;
            }
        }

        return $due;
    }
}
