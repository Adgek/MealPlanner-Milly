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
 * Everything a person reads about a split is worded here, so `/plan`, the kitchen
 * dashboard, the Slack post and `milly:plan` all say the same sentence.
 */
final class RawSplit
{
    public function __construct(
        public readonly BulkPack $pack,
        public readonly PlannedMeal $first,
        public readonly PlannedMeal $second,
        public readonly bool $keepsRaw,
        /** The last night the raw half is good, for the sentence that says so. */
        private readonly ?DateTimeInterface $keepsUntil = null,
    ) {}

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
     */
    public function noteFor(DateTimeInterface $night): ?string
    {
        $date = CalendarDate::of($night);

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
     * How the pack's line on the grocery list names this night's dinner: "Beef
     * Bulgogi Mon", "White Boy Tacos Tue", or "Chili Wed from frozen" for a second
     * half that has to be frozen. Null when the night is neither half.
     *
     * The weekday alone is enough: a window is at most a week, so no two of its
     * nights share one.
     */
    public function listLabelFor(DateTimeInterface $night): ?string
    {
        $date = CalendarDate::of($night);

        if ($date->equalTo($this->first->date)) {
            return $this->first->recipe->name.' '.$date->format('D');
        }

        if ($date->equalTo($this->second->date)) {
            return $this->second->recipe->name.' '.$date->format('D').($this->keepsRaw ? '' : ' from frozen');
        }

        return null;
    }
}
