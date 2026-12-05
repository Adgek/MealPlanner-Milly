<?php

namespace App\Planning;

use App\Models\BulkIngredient;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * A bulk pack as the picker and the raw-split rule see it (MM-11): the shared
 * ingredient two dinners can split, and how long its raw second half keeps.
 *
 * The fridge life is already resolved: the pack's own `fridge_life_days`, or the
 * household's `raw_split_fridge_life_days` setting when the pack leaves it blank
 * (BulkIngredient::fridgeLifeDays()). Plain values, so the fridge-life maths is a
 * unit test rather than something found out at the fridge (AGENTS.md).
 */
final class BulkPack
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        /** Days the raw half keeps, counted from the shopping day. */
        public readonly int $fridgeLifeDays,
    ) {}

    /**
     * The pack as stored, with the Settings default already applied.
     *
     * Pass the default in when building many at once, so the setting is read once
     * rather than once per pack.
     */
    public static function fromModel(BulkIngredient $pack, ?int $defaultFridgeLifeDays = null): self
    {
        return new self(
            id: (int) $pack->getKey(),
            name: $pack->name,
            fridgeLifeDays: $pack->fridge_life_days ?? $defaultFridgeLifeDays ?? $pack->fridgeLifeDays(),
        );
    }

    /**
     * The last night the raw half is still good: the shopping day plus the fridge
     * life. The shopping day is day nought, so a two-day pack bought on Sunday
     * keeps for Monday's and Tuesday's dinners.
     *
     * Both are calendar dates (docs/decisions.md: a night is a date, not an
     * instant), so a 23-hour day at a clock change, or a shop late in the evening
     * when UTC is already tomorrow, cannot move it.
     */
    public function keepsRawUntil(DateTimeInterface $shoppingDate): CarbonImmutable
    {
        return CalendarDate::of($shoppingDate)->addDays($this->fridgeLifeDays);
    }

    /**
     * Is the raw half still good on this night?
     */
    public function keepsRawOn(DateTimeInterface $shoppingDate, DateTimeInterface $night): bool
    {
        return CalendarDate::daysBetween($shoppingDate, $night) <= $this->fridgeLifeDays;
    }
}
