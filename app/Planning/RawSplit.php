<?php

namespace App\Planning;

use DateTimeInterface;

/**
 * Two dinners of one window splitting one bulk pack (MM-11, AppPlan.md "Bulk
 * Ingredient Synergy"): buy one big pack, use half for the first dinner, and put
 * the raw half back in the fridge for the second.
 *
 * `keepsRaw` is whether the second dinner falls within the pack's fridge life,
 * counted from the shopping day. The picker never plans one past it while another
 * recipe fits the night, but a hand-pick or a locked night outranks the picker
 * (MM-19), so a split past it is a real state. Then the first dinner says to
 * freeze the second half: a note, never a refusal.
 *
 * A hand-pick or a lock can also put the **first** dinner past it (MM-27). Then
 * neither half is good raw by its night, so the whole pack is frozen in two halves
 * on the shopping day, and both nights thaw theirs.
 *
 * And when the second half has to be frozen but its thaw would start at or before
 * the first dinner — the first on the raw pack's last good day, the second the very
 * next night — there is no time to freeze it after the first dinner: it would go in
 * and come out at the same moment (MM-27 review, B1). So that half is frozen on the
 * shopping day too, and thawed the evening before its night as ever
 * ($frozenAtTheShop).
 *
 * **What it says never depends on the day it is read** (MM-27 re-review, B2): it
 * names the shopping day, or the first dinner, as the day to freeze. What decides
 * the wording is when the split came about — the later of the two dinners being
 * put on their nights (`plan_nights.meal_chosen_on`). A split that came about after
 * the day its half had to be frozen ($tooLateToFreeze: a hand-pick or a lock after
 * the shop, or after the first dinner) gives no freeze instruction nobody could have
 * followed, and no thaw: it says plainly that the raw half will not have kept.
 *
 * Everything a person reads about a split is worded here, so `/plan`, the kitchen
 * dashboard, the Slack post and `milly:plan` all say the same sentence.
 */
final class RawSplit
{
    /**
     * How long ahead of dinner a frozen half comes out of the freezer: the note's
     * "Thaw it the night before", as a lead time AheadOfDinner can place (MM-27).
     * Twenty-four hours before dinner is dinner time the evening before, which is
     * what the note has always promised; it is the sentence's number, not a dial.
     */
    public const FROZEN_HALF_THAW_HOURS = 24;

    /** Is the first dinner within the fridge life? Only a hand-pick or a lock puts it past. */
    public readonly bool $firstKeepsRaw;

    /**
     * Is a half frozen at the shop rather than after the first dinner? Both are,
     * when the first dinner is past the fridge life; the second alone is, when its
     * thaw would start at or before the first dinner (MM-27 review, B1).
     */
    public readonly bool $frozenAtTheShop;

    /**
     * Did the split come about after the day its half had to go into the freezer —
     * the shopping day when $frozenAtTheShop, the first dinner's day otherwise? Then
     * it was never frozen, and nothing is to be thawed (MM-27 re-review, B2).
     */
    public readonly bool $tooLateToFreeze;

    public function __construct(
        public readonly BulkPack $pack,
        public readonly PlannedMeal $first,
        public readonly PlannedMeal $second,
        public readonly bool $keepsRaw,
        /** The last night the raw half is good, for the sentence that says so. */
        private readonly ?DateTimeInterface $keepsUntil = null,
        /** The window's shopping day, the day a pack that keeps for neither night is frozen. */
        private readonly ?DateTimeInterface $shoppingDate = null,
    ) {
        $this->firstKeepsRaw = $keepsRaw
            || $keepsUntil === null
            || $this->first->date->lessThanOrEqualTo(CalendarDate::of($keepsUntil));

        // The thaw starts FROZEN_HALF_THAW_HOURS before the second dinner. Dinner is at
        // one time every night, so it starts at or before the first dinner exactly when
        // the nights are no more than that many hours' worth of days apart.
        $this->frozenAtTheShop = ! $keepsRaw && (
            ! $this->firstKeepsRaw
            || CalendarDate::daysBetween($this->first->date, $this->second->date) * 24 <= self::FROZEN_HALF_THAW_HOURS
        );

        $chosen = array_filter([$this->first->chosenOn, $this->second->chosenOn]);
        $formedOn = $chosen === [] ? null : max($chosen);
        $freezeBy = $this->frozenAtTheShop ? CalendarDate::of($this->shopDay()) : $this->first->date;

        $this->tooLateToFreeze = ! $keepsRaw && $formedOn !== null && $formedOn->greaterThan($freezeBy);
    }

    /**
     * The halves that come out of the freezer, in night order: none when the raw
     * half keeps, the second when it does not, and both when the pack was frozen on
     * the shopping day. PrepReminders turns each into a thaw the evening before.
     *
     * @return array<int, PlannedMeal>
     */
    public function halvesToThaw(): array
    {
        return match (true) {
            $this->keepsRaw, $this->tooLateToFreeze => [],
            $this->firstKeepsRaw => [$this->second],
            default => [$this->first, $this->second],
        };
    }

    /**
     * Is this night one of the two halves?
     */
    public function involves(DateTimeInterface $night): bool
    {
        $date = CalendarDate::of($night);

        return $date->equalTo($this->first->date) || $date->equalTo($this->second->date);
    }

    /**
     * What the planner says about the split on one night, or null when the night is
     * neither half.
     *
     *   first, keeps:   "Ground beef: use half, put the rest back raw for White Boy
     *                    Tacos on Tue 13 Jan."
     *   first, past:    "Ground beef: use half, then freeze the second half for
     *                    Chili on Wed 14 Jan. Raw, it only keeps until Tue 13 Jan."
     *   second, keeps:  "Ground beef: the raw half put back from Beef Bulgogi on
     *                    Mon 12 Jan."
     *   second, past:   "Ground beef: the half frozen from Beef Bulgogi on Mon 12
     *                    Jan. Thaw it the night before."
     *
     * and when the first dinner is past it too (MM-27), freezing on the shopping day:
     *
     *   first:   "Ground beef: raw, it only keeps until Thu 15 Jan, so freeze it in
     *             two halves on the shopping day, Wed 14 Jan, one for this dinner and
     *             one for White Boy Tacos on Sat 17 Jan. Thaw this half the night
     *             before."
     *   second:  "Ground beef: half of the pack frozen on the shopping day, Wed 14 Jan
     *             (the other half is for Beef Bulgogi on Fri 16 Jan). Thaw it the
     *             night before."
     */
    public function noteFor(DateTimeInterface $night): ?string
    {
        $date = CalendarDate::of($night);

        if ($this->tooLateToFreeze) {
            return $this->notKeptNoteFor($date);
        }

        if (! $this->firstKeepsRaw) {
            return $this->frozenOnTheShoppingDayNoteFor($date);
        }

        if ($this->frozenAtTheShop) {
            return $this->secondFrozenAtTheShopNoteFor($date);
        }

        if ($date->equalTo($this->first->date)) {
            return $this->keepsRaw
                ? sprintf('%s: use half, put the rest back raw for %s on %s.', $this->pack->name, $this->second->recipe->name, $this->second->label())
                : sprintf(
                    '%s: use half, then freeze the second half for %s on %s. Raw, it only keeps until %s.',
                    $this->pack->name,
                    $this->second->recipe->name,
                    $this->second->label(),
                    CalendarDate::of($this->keepsUntil ?? $this->first->date)->format('D j M'),
                );
        }

        if ($date->equalTo($this->second->date)) {
            return $this->keepsRaw
                ? sprintf('%s: the raw half put back from %s on %s.', $this->pack->name, $this->first->recipe->name, $this->first->label())
                : sprintf('%s: the half frozen from %s on %s. Thaw it the night before.', $this->pack->name, $this->first->recipe->name, $this->first->label());
        }

        return null;
    }

    /**
     * The split came about too late to freeze anything in time: say plainly that the
     * raw half will not have kept, and give no instruction (MM-27 re-review, B2).
     */
    private function notKeptNoteFor(DateTimeInterface $date): ?string
    {
        if (! $this->involves($date)) {
            return null;
        }

        if (! $this->firstKeepsRaw) {
            return sprintf(
                '%s: raw, it only keeps until %s, and these dinners were planned after the shopping day, %s, when it had to be frozen. Neither half will have kept: check it, or buy fresh.',
                $this->pack->name, $this->keepsUntilLabel(), $this->shopLabel(),
            );
        }

        if ($date->equalTo($this->first->date)) {
            return sprintf(
                '%s: use half. The other half will not have kept for %s on %s: raw, it only keeps until %s, and the pair was planned after %s, when it had to be frozen.',
                $this->pack->name, $this->second->recipe->name, $this->second->label(), $this->keepsUntilLabel(),
                $this->frozenAtTheShop ? 'the shopping day, '.$this->shopLabel() : $this->first->recipe->name.' on '.$this->first->label(),
            );
        }

        return sprintf(
            '%s: the half left from %s on %s will not have kept raw (only until %s), and it was not frozen. Check it, or buy fresh.',
            $this->pack->name, $this->first->recipe->name, $this->first->label(), $this->keepsUntilLabel(),
        );
    }

    private function frozenOnTheShoppingDayNoteFor(DateTimeInterface $date): ?string
    {
        if ($date->equalTo($this->first->date)) {
            return sprintf(
                '%s: raw, it only keeps until %s, so freeze it in two halves %s, one for this dinner and one for %s on %s. Thaw this half the night before.',
                $this->pack->name, $this->keepsUntilLabel(), $this->whenToFreeze(), $this->second->recipe->name, $this->second->label(),
            );
        }

        if ($date->equalTo($this->second->date)) {
            return $this->frozenAtTheShopSecondNote();
        }

        return null;
    }

    /**
     * The first dinner keeps raw, but the second half has to be frozen before the first
     * dinner would free it (MM-27 review, B1).
     */
    private function secondFrozenAtTheShopNoteFor(DateTimeInterface $date): ?string
    {
        if ($date->equalTo($this->first->date)) {
            return sprintf(
                '%s: freeze half %s, for %s on %s, and use the rest. Raw, it only keeps until %s.',
                $this->pack->name, $this->whenToFreeze(), $this->second->recipe->name, $this->second->label(), $this->keepsUntilLabel(),
            );
        }

        if ($date->equalTo($this->second->date)) {
            return $this->frozenAtTheShopSecondNote();
        }

        return null;
    }

    private function frozenAtTheShopSecondNote(): string
    {
        return sprintf(
            '%s: half of the pack%s (the other half is for %s on %s). Thaw it the night before.',
            $this->pack->name,
            ' frozen on the shopping day, '.$this->shopLabel(),
            $this->first->recipe->name,
            $this->first->label(),
        );
    }

    /** "on the shopping day, Sun 11 Jan": always the day itself, never "today" (MM-27 re-review, B2). */
    private function whenToFreeze(): string
    {
        return 'on the shopping day, '.$this->shopLabel();
    }

    private function shopDay(): DateTimeInterface
    {
        return $this->shoppingDate
            ?? CalendarDate::of($this->keepsUntil ?? $this->first->date)->subDays($this->pack->fridgeLifeDays);
    }

    private function shopLabel(): string
    {
        return CalendarDate::of($this->shopDay())->format('D j M');
    }

    private function keepsUntilLabel(): string
    {
        return CalendarDate::of($this->keepsUntil ?? $this->first->date)->format('D j M');
    }

    /**
     * The other half of the split from this night, or null when the night is
     * neither half.
     */
    public function partnerOf(DateTimeInterface $night): ?PlannedMeal
    {
        $date = CalendarDate::of($night);

        return match (true) {
            $date->equalTo($this->first->date) => $this->second,
            $date->equalTo($this->second->date) => $this->first,
            default => null,
        };
    }

    /**
     * How the pack's line on the grocery list names this night's dinner: "Beef
     * Bulgogi Mon", "White Boy Tacos Tue", or "Chili Wed from frozen" for a half
     * that has to be frozen (both, when the pack is frozen on the shopping day).
     * Null when the night is neither half.
     *
     * The weekday alone is enough: a window is at most a week, so no two of its
     * nights share one.
     */
    public function listLabelFor(DateTimeInterface $night): ?string
    {
        $date = CalendarDate::of($night);

        if ($date->equalTo($this->first->date)) {
            return $this->first->recipe->name.' '.$date->format('D').($this->firstKeepsRaw || $this->tooLateToFreeze ? '' : ' from frozen');
        }

        if ($date->equalTo($this->second->date)) {
            return $this->second->recipe->name.' '.$date->format('D').($this->keepsRaw || $this->tooLateToFreeze ? '' : ' from frozen');
        }

        return null;
    }
}
