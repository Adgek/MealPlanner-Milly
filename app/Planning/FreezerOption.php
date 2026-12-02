<?php

namespace App\Planning;

use App\Models\FreezerItem;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * One line of the freezer stash, as the picker sees it.
 *
 * A freezer meal is the 80%-prepped off-ramp: it needs no cook tag (whoever is
 * on has to be able to heat it) and no effort tier of its own, because thawing
 * and reheating is a chaos-night job by definition (AppPlan.md, "Time / Effort
 * Tier"). What it does have is a portion count, and planning a night spends one.
 *
 * Its recency is the last night one of its portions was spent on, before the night
 * being drawn (MM-18). Meal history records recipes only, so the stash reads its own
 * record: the nights that hold a portion (`plan_nights.holds_freezer_portion`), which
 * is the same record the stash count already moves on. A hold for a night that has
 * not come yet is not a spend for any night before it.
 */
final class FreezerOption implements MealOption
{
    /**
     * Every night a portion of this is held for, oldest first.
     *
     * @var array<int, CarbonImmutable>
     */
    public readonly array $spentOn;

    /**
     * @param  array<int, DateTimeInterface>  $spentOn  the nights holding a portion
     */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly int $portionsLeft,
        array $spentOn = [],
    ) {
        $dates = array_map(fn (DateTimeInterface $date) => CalendarDate::of($date), $spentOn);
        usort($dates, fn (CarbonImmutable $a, CarbonImmutable $b) => $a <=> $b);

        $this->spentOn = $dates;
    }

    /**
     * @param  array<int, DateTimeInterface>  $spentOn
     */
    public static function fromModel(FreezerItem $item, array $spentOn = []): self
    {
        return new self(
            id: $item->id,
            name: $item->name,
            portionsLeft: $item->portions_left,
            spentOn: $spentOn,
        );
    }

    public function key(): string
    {
        return 'freezer:'.$this->id;
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * The latest night strictly before $night that holds a portion of this, or null.
     *
     * A hold on $night itself, or on any later night, is not a spend for $night: the
     * portion is not eaten yet. An earlier spend is still counted even when a later
     * hold exists, so a plan made further ahead cannot hide what was eaten before.
     */
    public function lastCookedBefore(CarbonImmutable $night): ?CarbonImmutable
    {
        $before = null;

        foreach ($this->spentOn as $date) {
            if ($date->greaterThanOrEqualTo($night)) {
                break;
            }

            $before = $date;
        }

        return $before;
    }
}
