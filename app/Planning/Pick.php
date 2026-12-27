<?php

namespace App\Planning;

use App\Enums\CookAssignment;
use App\Enums\EffortTier;
use App\Enums\NightSelection;
use App\Models\PlanNight;
use Closure;

/**
 * What the picker decided for one night.
 *
 * Carries the night it is for, so a list of these is a whole plan that can be
 * printed or posted without a database behind it — which is what the command
 * does for a dry run, and what the unit tests assert against.
 *
 * Two things on it are easy to confuse with their neighbours (MM-20):
 *
 *   - **the time is `$timeAvailable`, not `$night->timeBudget`.** The budget is
 *     what the week (or a one-off override) gave the night; the time available
 *     is what the picker allowed once the solo cap had narrowed it. A 60-minute
 *     Saturday my partner is on her own for is a 15-minute night, and printing
 *     the budget beside its freezer meal is a time nobody ever used.
 *     `timeLabel()` says both when they differ;
 *   - **`$note` is the planner talking; `$night->note` is the household.** The
 *     first is "Kept Chili: nothing else fits.", the second "Out for dinner".
 *     They are stored apart (`pick_note`, `override_note`) and shown apart, and
 *     neither is ever copied into the other.
 */
final class Pick
{
    private function __construct(
        public readonly NightBrief $night,
        public readonly ?NightSelection $selection,
        public readonly ?int $recipeId = null,
        public readonly ?int $freezerItemId = null,
        public readonly ?string $mealName = null,
        /**
         * The planner's own words about this night, when it has any: "Kept Chili:
         * nothing else fits." Free text, with no cook's name in it.
         */
        public readonly ?string $note = null,
        /**
         * Why nothing fitted, as facts. Rendered on the way out rather than
         * written down as a sentence, because the sentence names the cook and the
         * household can rename a cook at any time (MM-4).
         */
        public readonly ?NothingFitsReason $reason = null,
        /**
         * How much cooking the night could take on, as the picker read it: the
         * budget after the solo cap (PlanningRules::timeAvailableOn()). Null
         * when nobody is cooking, because a night off uses no time at all.
         */
        public readonly ?EffortTier $timeAvailable = null,
        /**
         * What the planner says about a bulk pack this dinner splits with another
         * night (MM-11): "Ground beef: use half, put the rest back raw for White
         * Boy Tacos on Tue 13 Jan." Worked out from the whole window when a saved
         * plan is read (MealPlanner::picksFor()), never stored, because it changes
         * whenever the other half's night does.
         */
        public readonly ?string $splitNote = null,
    ) {}

    /**
     * $timeAvailable is what the rules allowed. Left out, it is the night's own
     * budget — right for a night no rule narrowed, which is why only the two
     * places that know the rules pass it: NightPicker and fromPlanNight().
     */
    public static function recipe(NightBrief $night, RecipeOption $option, ?EffortTier $timeAvailable = null): self
    {
        return new self(
            night: $night,
            selection: NightSelection::Recipe,
            recipeId: $option->id,
            mealName: $option->name,
            timeAvailable: self::timeOn($night, $timeAvailable),
        );
    }

    public static function freezerMeal(NightBrief $night, FreezerOption $option, ?EffortTier $timeAvailable = null): self
    {
        return new self(
            night: $night,
            selection: NightSelection::FreezerItem,
            freezerItemId: $option->id,
            mealName: $option->name,
            timeAvailable: self::timeOn($night, $timeAvailable),
        );
    }

    /**
     * Nobody is cooking: leftovers, travel or eating out. Not a failure — it is
     * what the household asked for.
     *
     * No note: the planner has nothing to say about a night off. The
     * household's own reason is on the night (`$night->note`) and describe()
     * already reads it; copying it here as well is how "Out for dinner" came to
     * be printed twice (MM-20).
     */
    public static function nightOff(NightBrief $night): self
    {
        return new self(
            night: $night,
            selection: NightSelection::NightOff,
        );
    }

    /**
     * The rules ruled everything out. The reason travels with it, and the rest of
     * the plan still goes ahead.
     *
     * The time is the one the reason was judged against, so the night and its
     * own explanation cannot disagree.
     */
    public static function nothingFits(NightBrief $night, NothingFitsReason $reason): self
    {
        return new self(
            night: $night,
            selection: NightSelection::NothingFits,
            reason: $reason,
            timeAvailable: $night->cooks() ? $reason->timeAvailable : null,
        );
    }

    /**
     * The same pick with something the planner wants to say about it, keeping the
     * picker's reason underneath.
     */
    public function noted(string $note): self
    {
        return new self(
            night: $this->night,
            selection: $this->selection,
            recipeId: $this->recipeId,
            freezerItemId: $this->freezerItemId,
            mealName: $this->mealName,
            note: $note,
            reason: $this->reason,
            timeAvailable: $this->timeAvailable,
            splitNote: $this->splitNote,
        );
    }

    /**
     * The same pick with the planner's raw-split note for its night (MM-11), or
     * without one when null.
     */
    public function withSplitNote(?string $splitNote): self
    {
        if ($splitNote === $this->splitNote) {
            return $this;
        }

        return new self(
            night: $this->night,
            selection: $this->selection,
            recipeId: $this->recipeId,
            freezerItemId: $this->freezerItemId,
            mealName: $this->mealName,
            note: $this->note,
            reason: $this->reason,
            timeAvailable: $this->timeAvailable,
            splitNote: $splitNote,
        );
    }

    /**
     * A night nobody has picked for yet.
     */
    public static function unplanned(NightBrief $night, ?EffortTier $timeAvailable = null): self
    {
        return new self(
            night: $night,
            selection: null,
            timeAvailable: self::timeOn($night, $timeAvailable),
        );
    }

    /**
     * A night as it stands in the database, so a saved plan prints exactly like a
     * freshly rolled one.
     *
     * The rules are an argument because the time available is not stored: it is
     * the night's cook and budget with the household's rules applied, worked out
     * on the way out like the cook's name is (MM-20). Storing it would mean
     * keeping a third column in step with every path that changes the cook or
     * the budget — an override, the week changing, a night moving between plans
     * — and one of them forgetting is this bug again. A night nothing fitted
     * keeps the time its reason was judged against.
     *
     * MealPlanner::pickFor() and picksFor() pass the household's rules; use them.
     */
    public static function fromPlanNight(PlanNight $night, PlanningRules $rules): self
    {
        $brief = new NightBrief(
            date: $night->date,
            cook: $night->cook,
            timeBudget: $night->time_budget,
            overridesSchedule: $night->overrides_schedule,
            note: $night->override_note,
        );

        $reason = NothingFitsReason::fromArray($night->pick_reason);

        return new self(
            night: $brief,
            selection: $night->selection,
            recipeId: $night->recipe_id,
            freezerItemId: $night->freezer_item_id,
            mealName: $night->recipe?->name ?? $night->freezerItem?->name,
            note: $night->pick_note,
            reason: $reason,
            timeAvailable: self::timeOn(
                $brief,
                $night->selection === NightSelection::NothingFits && $reason !== null
                    ? $reason->timeAvailable
                    : $rules->timeAvailableOn($brief),
            ),
        );
    }

    /**
     * The time the night has, in the household's words: "15-min chaos", or
     * "15-min chaos (capped from 60-min+ project)" when the solo cap narrowed
     * the night — the time the picker used first, and the one the week gave it
     * after, because "an hour, capped to 15" is the sentence that explains a
     * freezer meal on a Saturday.
     *
     * Null when nobody is cooking: a night off has no time to speak of.
     */
    public function timeLabel(): ?string
    {
        if ($this->timeAvailable === null) {
            return null;
        }

        return $this->isTimeCapped()
            ? sprintf('%s (capped from %s)', $this->timeAvailable->label(), $this->night->timeBudget->label())
            : $this->timeAvailable->label();
    }

    /**
     * Did a rule leave the night less time than its budget?
     */
    public function isTimeCapped(): bool
    {
        return $this->timeAvailable !== null && $this->timeAvailable !== $this->night->timeBudget;
    }

    /**
     * Everything the planner and the picker have to say about this night, in the
     * household's words.
     *
     * The one thing a page, a Slack post or the command should print for the
     * planner: its note, its raw-split note (MM-11) and the picker's reason,
     * with the cook called whatever the household calls them. **Not** the household's own reason for a one-off
     * change, which is `$night->note` and is shown beside this, never instead of
     * it and never inside it (MM-20). The labeller is an argument rather than a default
     * because getting it wrong is invisible — the enum's own label happens to read
     * fine ("Partner") right up until somebody types their name in Settings.
     *
     * `$withSplit: false` leaves the raw-split note out, for a page that shows it
     * on a line of its own (`/plan` since MM-37); everything else is the same.
     *
     * @param  Closure(CookAssignment): string  $cookLabel  pass HouseholdSettings::cookLabel(...)
     */
    public function explain(Closure $cookLabel, bool $withSplit = true): ?string
    {
        $parts = array_filter([$this->note, $withSplit ? $this->splitNote : null, $this->reason?->render($cookLabel)]);

        return $parts === [] ? null : implode(' ', $parts);
    }

    /**
     * The time on a night: the rules' answer when there is one, nothing when
     * nobody is cooking.
     */
    private static function timeOn(NightBrief $night, ?EffortTier $timeAvailable): ?EffortTier
    {
        return $night->cooks() ? ($timeAvailable ?? $night->timeBudget) : null;
    }

    public function hasMeal(): bool
    {
        return $this->selection?->hasMeal() ?? false;
    }

    /**
     * The pool's identity for the meal chosen, or null when no meal was.
     */
    public function mealKey(): ?string
    {
        return match (true) {
            $this->recipeId !== null => 'recipe:'.$this->recipeId,
            $this->freezerItemId !== null => 'freezer:'.$this->freezerItemId,
            default => null,
        };
    }

    /**
     * One line for a plan, a Slack post or a console table.
     */
    public function describe(): string
    {
        return match ($this->selection) {
            NightSelection::Recipe => (string) $this->mealName,
            NightSelection::FreezerItem => $this->mealName.' (from the freezer)',
            NightSelection::NightOff => 'Nobody cooking'.($this->night->note ? ' — '.$this->night->note : ''),
            NightSelection::NothingFits => 'Nothing fits',
            null => 'Not planned yet',
        };
    }
}
