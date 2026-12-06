<?php

namespace App\Kitchen;

use App\Enums\Weekday;
use App\Planning\CalendarDate;
use App\Planning\ShoppingWindow;
use App\Settings\HouseholdSettings;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Where the prep block falls (MM-12).
 *
 * The prep block is one weekday in Settings (MM-4: "the prep block stays a single
 * weekly block"), so there is no weekday written in here: change it to Thursday
 * and the placements follow. Which projects go on a block is BlockPlacements'.
 *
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
}
