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
    /**
     * The range a raw split's fridge life can be, in days (MM-25: one place).
     *
     * At least a day, or there is no second dinner to split with; at most a
     * fortnight, because past that it is not a raw split, it is a freezer item.
     * The Settings default and a bulk ingredient's own value are the same
     * quantity, so the Settings page and the bulk-ingredient editor validate
     * against these, and fromModel() reads a stored value through them.
     */
    public const SHORTEST_FRIDGE_LIFE_DAYS = 1;

    public const LONGEST_FRIDGE_LIFE_DAYS = 14;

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
            fridgeLifeDays: self::keepableDays($pack->fridge_life_days ?? $defaultFridgeLifeDays ?? $pack->fridgeLifeDays()),
        );
    }

    /**
     * A stored fridge life, read inside the range the pages enforce.
     *
     * The editors refuse anything outside it, so only SQL or an import can store
     * one. Rather than pair beef kept raw for a month, or for no nights at all,
     * the pairing reads it as the nearest end of the range — the same numbers the
     * household sees refused on the page, where the stored value still shows and
     * has to be fixed before that row saves again.
     */
    public static function keepableDays(int $days): int
    {
        return max(self::SHORTEST_FRIDGE_LIFE_DAYS, min(self::LONGEST_FRIDGE_LIFE_DAYS, $days));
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
