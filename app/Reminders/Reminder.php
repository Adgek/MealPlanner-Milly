<?php

namespace App\Reminders;

use App\Enums\ReminderKind;
use Carbon\CarbonImmutable;

/**
 * One reminder as it would be sent (MM-13): its slot on the kitchen clock and its
 * text, or why there is nothing to send.
 *
 * The scheduled send, the send-now, the dry run and the seven-day preview all get
 * these from DailyReminders::compose(), so none of them can say something the
 * others would not.
 */
final class Reminder
{
    public function __construct(
        public readonly ReminderSlot $slot,
        /** The text as it is sent (before SlackBot's escaping), or null when it is skipped. */
        public readonly ?string $text,
        /** Why nothing is sent, when $text is null. */
        public readonly ?string $skipped = null,
        /**
         * A prep reminder only: the moment its list runs to, recorded when it is sent
         * so the next one starts there (MM-13 review, B1).
         */
        public readonly ?CarbonImmutable $coversUntil = null,
    ) {}

    public static function skipped(ReminderSlot $slot, string $why): self
    {
        return new self($slot, null, $why);
    }

    public function isSkipped(): bool
    {
        return $this->text === null;
    }

    public function kind(): ReminderKind
    {
        return $this->slot->kind;
    }

    public function day(): CarbonImmutable
    {
        return $this->slot->day;
    }

    /** "the dinner reminder for Tue 13 Jan", for a sentence. */
    public function describe(): string
    {
        return self::describeOf($this->kind(), $this->day());
    }

    public static function describeOf(ReminderKind $kind, CarbonImmutable $day): string
    {
        return 'the '.lcfirst($kind->label()).' for '.$day->format('D j M');
    }
}
