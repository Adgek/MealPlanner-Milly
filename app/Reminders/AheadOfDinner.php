<?php

namespace App\Reminders;

use App\Planning\CalendarDate;
use App\Settings\HouseholdSettings;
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
 * Lead time is counted in real hours, so across a clock change a 24-hour soak
 * starts at 5:00 pm on the kitchen clock rather than 6:00: the beans soak for 24
 * hours either way.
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
     * Dinner on a night, as a moment in the kitchen. The same reading of a
     * stored "HH:MM" as HouseholdSettings::at(), which needs the database for the
     * zone; this has it handed in.
     */
    public function dinnerOn(DateTimeInterface $night): CarbonImmutable
    {
        [$hour, $minute] = array_pad(explode(':', $this->dinnerTime, 2), 2, '0');
        $date = CalendarDate::of($night);

        return CarbonImmutable::create(
            $date->year,
            $date->month,
            $date->day,
            (int) $hour,
            (int) $minute,
            0,
            $this->timeZone,
        );
    }

    /**
     * When a task has to be started, on the kitchen clock.
     */
    public function startBy(AheadTask $task): CarbonImmutable
    {
        return $this->dinnerOn($task->night)
            ->utc()
            ->subHours($task->leadTimeHours)
            ->setTimezone($this->timeZone);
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
