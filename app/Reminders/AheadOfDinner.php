<?php

namespace App\Reminders;

use App\Planning\CalendarDate;
use App\Settings\HouseholdSettings;
use App\Settings\TimeOfDay;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Which prep steps and thaws are due on which day (MM-14).
 *
 * The rule: a task has to start at **dinner time on its night, less its lead time
 * in real hours**, and it is due on the kitchen day that moment falls on. So with
 * dinner at 6:00 pm, Wednesday's 24-hour bean soak is due on Tuesday at 6:00 pm,
 * a two-hour marinade on Wednesday at 4:00 pm, and a 24-hour thaw the evening
 * before — which is the "thaw reminder the night before" docs/decisions.md
 * proposed, worked out rather than assumed. A task with no lead time is part of
 * cooking and never due.
 *
 * Constructed from plain values so it is unit-tested with no database
 * (AGENTS.md); fromSettings() reads `dinner_time` and `time_zone`. The dashboard
 * shows today's and tomorrow's; MM-13's Slack reminders should call the same rule
 * (through PrepReminders) rather than work out their own.
 *
 * **Across a clock change the start is the earlier of two readings** (MM-13,
 * settling the MM-14 review's item a): the lead in real hours, and the same
 * kitchen-clock time counted back in days and hours. So a task always gets at
 * least its lead in real hours, and never starts later on the kitchen clock than
 * counting back would say:
 *
 *   - spring forward (Sun 8 Mar 2026): a 24-hour soak for Sunday's 6:00 pm dinner
 *     starts at 5:00 pm Saturday, 24 real hours ahead (the clock reading would
 *     give 6:00 pm, only 23 hours);
 *   - fall back (Sun 1 Nov 2026): a 24-hour thaw for Sunday's dinner starts at
 *     6:00 pm Saturday, 25 real hours ahead. Real hours alone said 7:00 pm, which
 *     is after Saturday's own dinner: "the night before" has to be by dinner time
 *     the night before, as on every other weekend.
 *
 * An hour longer to soak or thaw is harmless; an hour shorter, or a reminder that
 * lands after the previous dinner, is not.
 */
final class AheadOfDinner
{
    /**
     * The longest lead time the editors accept, for a prep step and for a thaw
     * (MM-15): a week. Longer is a typo, not a reminder. The recipe editor and the
     * stash form read it from here, so the rule always looks far enough ahead.
     */
    public const LONGEST_LEAD_HOURS = 168;

    public function __construct(
        /** Dinner time as "HH:MM", the `dinner_time` setting. */
        private readonly string $dinnerTime,
        /** The household's time zone, the `time_zone` setting. */
        private readonly string $timeZone,
    ) {}

    public static function fromSettings(): self
    {
        return new self(HouseholdSettings::dinnerTime(), HouseholdSettings::timeZone());
    }

    /**
     * Dinner on a night, as a moment in the kitchen: TimeOfDay::on(), the one
     * reading of a stored "HH:MM" that HouseholdSettings::at() also uses.
     */
    public function dinnerOn(DateTimeInterface $night): CarbonImmutable
    {
        return TimeOfDay::on($this->dinnerTime, CalendarDate::of($night), $this->timeZone);
    }

    /**
     * When a task has to be started, on the kitchen clock: the earlier of the lead
     * in real hours and the lead counted back on the kitchen clock (see the class).
     * They differ only when a clock change falls inside the lead.
     */
    public function startBy(AheadTask $task): CarbonImmutable
    {
        $dinner = $this->dinnerOn($task->night);

        $realHours = $dinner->utc()->subHours($task->leadTimeHours)->setTimezone($this->timeZone);

        // The kitchen clock with no clock change: the dinner's wall time, counted
        // back as if every day had 24 hours, then read in the zone again.
        $wall = CarbonImmutable::create(
            $dinner->year, $dinner->month, $dinner->day, $dinner->hour, $dinner->minute, 0, 'UTC',
        )->subHours($task->leadTimeHours);
        $onTheClock = TimeOfDay::on($wall->format('H:i'), $wall, $this->timeZone);

        return $onTheClock->lessThan($realHours) ? $onTheClock : $realHours;
    }

    /**
     * Everything due on one kitchen day, in the order it has to start; two that
     * start together go by night, then in the order they were given (a recipe's
     * own step order).
     *
     * @param  iterable<AheadTask>  $tasks
     * @return array<int, DueAhead>
     */
    public function dueOn(iterable $tasks, DateTimeInterface $day): array
    {
        $day = CalendarDate::of($day);
        $due = [];

        foreach ($tasks as $task) {
            if (! $task->needsStartingAhead()) {
                continue;
            }

            $item = new DueAhead($task, $this->startBy($task));

            if ($item->day()->equalTo($day)) {
                $due[] = $item;
            }
        }

        usort($due, fn (DueAhead $a, DueAhead $b) => [$a->startBy->getTimestamp(), $a->task->night->getTimestamp()]
            <=> [$b->startBy->getTimestamp(), $b->task->night->getTimestamp()]);

        return $due;
    }

    /**
     * The last night whose tasks could fall on or before $through: a week's lead,
     * plus a day for a dinner just after midnight and an hour lost to the clocks.
     * Read nights from the first day wanted through this, and nothing due is missed.
     */
    public function lastNightToRead(DateTimeInterface $through): CarbonImmutable
    {
        return CalendarDate::of($through)->addDays(intdiv(self::LONGEST_LEAD_HOURS, 24) + 1);
    }
}
