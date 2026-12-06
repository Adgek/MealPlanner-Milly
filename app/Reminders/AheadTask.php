<?php

namespace App\Reminders;

use App\Planning\CalendarDate;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * One thing that has to be started some hours before a dinner: a recipe's prep
 * step ("Soak the beans", 24 hours ahead) or taking a freezer meal out to thaw.
 *
 * A plain value, so AheadOfDinner can decide which day it is due on with no
 * database behind it (AGENTS.md). PrepReminders builds these from the plan.
 */
final class AheadTask
{
    public const PREP = 'prep';

    public const THAW = 'thaw';

    /** The frozen half of a raw split (MM-11), out of the freezer for its dinner (MM-27). */
    public const THAW_HALF = 'thaw_half';

    /** The dinner's night, as a calendar date. */
    public readonly CarbonImmutable $night;

    /**
     * How many hours before dinner it has to start. 0 or less is part of cooking.
     *
     * At most AheadOfDinner::LONGEST_LEAD_HOURS, a week (MM-27). The editors refuse
     * more, so only SQL or an import (MM-5) can store it; read as stored, the start
     * fell before anything the tablet or Slack reads ahead, and the step silently
     * dropped off both. Read as a week, like MM-25 reads a fridge life out of range,
     * it is said as early as anything can be.
     */
    public readonly int $leadTimeHours;

    public function __construct(
        DateTimeInterface $night,
        /** The dinner it is for: "Chili", "Frozen minestrone". */
        public readonly string $meal,
        /** What to do, in the household's words: "Soak the beans". */
        public readonly string $what,
        int $leadTimeHours,
        /** self::PREP, self::THAW or self::THAW_HALF. */
        public readonly string $kind = self::PREP,
    ) {
        $this->night = CalendarDate::of($night);
        $this->leadTimeHours = min($leadTimeHours, AheadOfDinner::LONGEST_LEAD_HOURS);
    }

    /**
     * A recipe's own prep step, as typed on the recipe editor (MM-15).
     */
    public static function prepStep(DateTimeInterface $night, string $meal, string $description, int $leadTimeHours): self
    {
        return new self($night, $meal, $description, $leadTimeHours, self::PREP);
    }

    /**
     * Taking a freezer meal out to thaw, from its `thaw_lead_time_hours`.
     */
    public static function thaw(DateTimeInterface $night, string $meal, int $thawHours): self
    {
        return new self(
            $night,
            $meal,
            sprintf('Move %s from the freezer to the fridge', $meal),
            $thawHours,
            self::THAW,
        );
    }

    /**
     * Taking the frozen half of a raw split out of the freezer for the dinner that
     * uses it (MM-27): "Ground beef: move the frozen half from the freezer to the
     * fridge", for White Boy Tacos. MM-11's note says "Thaw it the night before";
     * this is that sentence, at the time it has to be done.
     */
    public static function thawHalf(DateTimeInterface $night, string $meal, string $pack, int $thawHours): self
    {
        return new self(
            $night,
            $meal,
            sprintf('%s: move the frozen half from the freezer to the fridge', $pack),
            $thawHours,
            self::THAW_HALF,
        );
    }

    /**
     * A freezer meal coming out to thaw. Its words already name the meal, so it is
     * "for dinner tomorrow"; a frozen half names its pack, so it says the dinner.
     */
    public function isThaw(): bool
    {
        return $this->kind === self::THAW;
    }

    /**
     * Does it need a reminder at all? A step with no lead time is done while
     * cooking, and nobody needs telling to dice the onions.
     */
    public function needsStartingAhead(): bool
    {
        return $this->leadTimeHours > 0;
    }
}
