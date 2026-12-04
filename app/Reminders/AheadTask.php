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

    /** The dinner's night, as a calendar date. */
    public readonly CarbonImmutable $night;

    public function __construct(
        DateTimeInterface $night,
        /** The dinner it is for: "Chili", "Frozen minestrone". */
        public readonly string $meal,
        /** What to do, in the household's words: "Soak the beans". */
        public readonly string $what,
        /** How many hours before dinner it has to start. 0 or less is part of cooking. */
        public readonly int $leadTimeHours,
        /** self::PREP or self::THAW. */
        public readonly string $kind = self::PREP,
    ) {
        $this->night = CalendarDate::of($night);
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
