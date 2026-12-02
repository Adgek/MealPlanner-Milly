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
 * Its recency is the last night one of its portions was spent on (MM-18). Meal
 * history records recipes only, so the stash reads its own record: the night that
 * holds a portion (`plan_nights.holds_freezer_portion`), which is the same record
 * the stash count already moves on. A portion planned for a later night reads as
 * spent that day, the way a recipe eaten that day does.
 */
final class FreezerOption implements MealOption
{
    public readonly ?CarbonImmutable $lastSpentOn;

    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly int $portionsLeft,
        ?DateTimeInterface $lastSpentOn = null,
    ) {
        $this->lastSpentOn = $lastSpentOn === null ? null : CalendarDate::of($lastSpentOn);
    }

    public static function fromModel(FreezerItem $item, ?DateTimeInterface $lastSpentOn = null): self
    {
        return new self(
            id: $item->id,
            name: $item->name,
            portionsLeft: $item->portions_left,
            lastSpentOn: $lastSpentOn,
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
     * The last night a portion of this was spent on, or null if none ever was.
     *
     * The name is the picker's: "last cooked" is what variety is measured against
     * for every meal, and a stash item's version of it is the last night a portion
     * was spent on.
     */
    public function lastCookedOn(): ?CarbonImmutable
    {
        return $this->lastSpentOn;
    }
}
