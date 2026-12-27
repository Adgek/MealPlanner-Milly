<?php

namespace App\Reminders;

use App\Planning\CalendarDate;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * A prep step or a thaw, placed on the kitchen clock: what to do, and when it has
 * to be started by. AheadOfDinner makes these; the dashboard shows them, and
 * MM-13's reminders will post them.
 */
final class DueAhead
{
    public function __construct(
        public readonly AheadTask $task,
        /** The moment to start by, in the household's time zone. */
        public readonly CarbonImmutable $startBy,
    ) {}

    /**
     * The kitchen day it is due on. $startBy is already on the kitchen clock, so
     * its date is the household's date, not UTC's.
     */
    public function day(): CarbonImmutable
    {
        return CalendarDate::of($this->startBy);
    }

    /**
     * Does it have to be started on an earlier day than the dinner itself?
     *
     * Read from the real start, not from the lead time alone: 20 hours before a
     * 6:00 pm dinner is the evening before. MM-13's "upstream prep nudge" is the
     * reminders where this is true.
     */
    public function isAheadOfTheDay(): bool
    {
        return $this->day()->lessThan($this->task->night);
    }

    public function what(): string
    {
        return $this->task->what;
    }

    /**
     * "Start by 6:00 pm".
     */
    public function startByLabel(): string
    {
        return 'Start by '.$this->startBy->format('g:i a');
    }

    /**
     * Has the moment to start by gone by? Not on the minute itself: at 6:00 pm a
     * 6:00 pm start is on time. One rule for the tablet and Slack (MM-27).
     */
    public function isOverdueAt(DateTimeInterface $now): bool
    {
        return $this->startBy->lessThan($now);
    }

    /**
     * "Start by 6:00 pm", or once that has gone by, "Overdue: it should have
     * started by 6:00 pm": the prep reminder's words (MM-13), on the tablet too.
     */
    public function startLabelAt(DateTimeInterface $now): string
    {
        return $this->isOverdueAt($now)
            ? 'Overdue: it should have started by '.$this->startBy->format('g:i a')
            : $this->startByLabel();
    }

    /**
     * The same words with the day in them, for a page that lists every night of a
     * window rather than today's and tomorrow's (`/plan`, MM-37): "Start by
     * 6:00 pm on Sun 11 Jan", or "Overdue: it should have started by 6:00 pm on
     * Sun 11 Jan".
     */
    public function datedStartLabelAt(DateTimeInterface $now): string
    {
        return $this->startLabelAt($now).' on '.$this->startBy->format('D j M');
    }

    /**
     * Which dinner it is for, from where today stands: "for Chili tomorrow",
     * "for Beef Bulgogi tonight", "for Chili on Fri 16 Jan". A thaw names the
     * meal already, so it says "for dinner tomorrow".
     */
    public function forWhat(DateTimeInterface $today): string
    {
        $days = CalendarDate::daysBetween($today, $this->task->night);

        $when = match ($days) {
            0 => 'tonight',
            1 => 'tomorrow',
            default => 'on '.$this->task->night->format('D j M'),
        };

        return 'for '.($this->task->isThaw() ? 'dinner' : $this->task->meal).' '.$when;
    }
}
