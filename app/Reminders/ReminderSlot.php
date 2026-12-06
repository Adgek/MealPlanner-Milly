<?php

namespace App\Reminders;

use App\Enums\ReminderKind;
use App\Planning\CalendarDate;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * One reminder's place on the kitchen clock (MM-13): which kind, for which kitchen
 * day, and the span it is due in. Due from `$from`, late but never early, until
 * `$until`, when it is no use any more.
 *
 * `kind` and `day` together are the once-only key (`reminder_posts`, unique on
 * both): each kind goes out at most once per kitchen day.
 */
final class ReminderSlot
{
    public readonly CarbonImmutable $day;

    public function __construct(
        public readonly ReminderKind $kind,
        DateTimeInterface $day,
        /** When it is first due, on the kitchen clock. */
        public readonly CarbonImmutable $from,
        /** When it stops being due: dinner, the end of the block, or midnight. */
        public readonly CarbonImmutable $until,
    ) {
        $this->day = CalendarDate::of($day);
    }

    /**
     * Is it due at this moment? From its time, up to but not at its end.
     */
    public function isDueAt(DateTimeInterface $now): bool
    {
        $now = CarbonImmutable::instance($now);

        return $now->greaterThanOrEqualTo($this->from) && $now->lessThan($this->until);
    }

    /** "dinner 2026-01-13": the kind and the day, as stored. */
    public function key(): string
    {
        return $this->kind->value.' '.$this->day->toDateString();
    }
}
