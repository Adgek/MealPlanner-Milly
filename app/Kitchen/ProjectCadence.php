<?php

namespace App\Kitchen;

use App\Enums\ProjectDueReason;
use App\Planning\CalendarDate;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * One kitchen project as the scheduling rule sees it (MM-12): when it was last
 * done, how often it comes round, and whether the freezer meal it restocks is
 * running low.
 *
 * Plain values, so "when is a project due" is unit-tested with no database
 * (AGENTS.md). All the dates are calendar dates (CalendarDate), so a clock change
 * or a late evening in UTC cannot move a due date.
 *
 * The rule:
 *
 *   - **never done** is due from the start, which is what makes a fresh list of
 *     projects show up on the first prep block (MM-3);
 *   - otherwise it is due **every X days from the day it was last done**;
 *   - and a project whose freezer meal is **running low** (StashLevel) is due now,
 *     whatever the calendar says. That is the ticket's "flag it so its project can
 *     be scheduled sooner": the next prep block that is planned gets it.
 */
final class ProjectCadence
{
    public readonly ?CarbonImmutable $lastDoneOn;

    public function __construct(
        ?DateTimeInterface $lastDoneOn,
        public readonly int $everyDays,
        public readonly bool $stashLow = false,
    ) {
        $this->lastDoneOn = $lastDoneOn === null ? null : CalendarDate::of($lastDoneOn);
    }

    /**
     * The day it next comes due on the calendar, or null when it has never been
     * done (due from the start). The stash does not move this date: it says when
     * the cadence comes round, and reasonBy() says whether a low stash got there
     * first.
     */
    public function dueOn(): ?CarbonImmutable
    {
        return $this->lastDoneOn?->addDays($this->everyDays);
    }

    /**
     * Why it is due by this date, or null when it is not.
     *
     * The calendar is named before the stash: "never done" or "due since Fri 9
     * Jan" says more than "the soup is low" when both are true.
     */
    public function reasonBy(DateTimeInterface $date): ?ProjectDueReason
    {
        $due = $this->dueOn();

        return match (true) {
            $due === null => ProjectDueReason::NeverDone,
            $due->lessThanOrEqualTo(CalendarDate::of($date)) => ProjectDueReason::Due,
            $this->stashLow => ProjectDueReason::StashLow,
            default => null,
        };
    }

    public function isDueBy(DateTimeInterface $date): bool
    {
        return $this->reasonBy($date) !== null;
    }
}
