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
            $this->keepsRaw => [],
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

        if (! $this->firstKeepsRaw) {
            return $this->frozenOnTheShoppingDayNoteFor($date);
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

    private function frozenOnTheShoppingDayNoteFor(DateTimeInterface $date): ?string
    {
        $until = CalendarDate::of($this->keepsUntil ?? $this->first->date)->format('D j M');
        $shop = CalendarDate::of($this->shoppingDate ?? CalendarDate::of($this->keepsUntil ?? $this->first->date)
            ->subDays($this->pack->fridgeLifeDays))->format('D j M');

        if ($date->equalTo($this->first->date)) {
            return sprintf(
                '%s: raw, it only keeps until %s, so freeze it in two halves on the shopping day, %s, one for this dinner and one for %s on %s. Thaw this half the night before.',
                $this->pack->name, $until, $shop, $this->second->recipe->name, $this->second->label(),
            );
        }

        if ($date->equalTo($this->second->date)) {
            return sprintf(
                '%s: half of the pack frozen on the shopping day, %s (the other half is for %s on %s). Thaw it the night before.',
                $this->pack->name, $shop, $this->first->recipe->name, $this->first->label(),
            );
        }

        return null;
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
            return $this->first->recipe->name.' '.$date->format('D').($this->firstKeepsRaw ? '' : ' from frozen');
        }

        if ($date->equalTo($this->second->date)) {
            return $this->second->recipe->name.' '.$date->format('D').($this->keepsRaw ? '' : ' from frozen');
        }

        return null;
    }
}
