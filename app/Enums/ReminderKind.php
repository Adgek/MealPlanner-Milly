<?php

namespace App\Enums;

/**
 * The four Slack reminders (MM-13), each sent at most once per kitchen day.
 *
 * Stored on `reminder_posts.kind`, so the values are part of the data: renaming
 * one would let a reminder already sent go out again.
 */
enum ReminderKind: string
{
    /** What has to be started ahead — soak, marinate, thaw — at `prep_reminder_time`. */
    case Prep = 'prep';

    /** At the shop's own time, on a shopping day. */
    case Shop = 'shop';

    /** At the start of the prep block, on its weekday. */
    case PrepBlock = 'prep_block';

    /** Tonight's dinner, the cook and the kid off-ramp, at `daily_dinner_reminder_time`. */
    case Dinner = 'dinner';

    /** What a person reads in the preview and the command's sentences. */
    public function label(): string
    {
        return match ($this) {
            self::Prep => 'Prep reminder',
            self::Shop => 'Shopping reminder',
            self::PrepBlock => 'Prep block reminder',
            self::Dinner => 'Dinner reminder',
        };
    }

    /**
     * The values, as `--kind` takes them.
     *
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $kind) => $kind->value, self::cases());
    }
}
