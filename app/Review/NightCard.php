<?php

namespace App\Review;

use App\Enums\CookAssignment;
use App\Enums\EffortTier;
use App\View\Meaning;

/**
 * One night as the plan page shows it: the date, who cooks, how long they have,
 * what is for dinner, and which of the five changes that night is still open to.
 *
 * A plain value over plain strings, like the picker's own rules (AGENTS.md): the
 * wording of a night and the question "may the household still change this one"
 * are unit-tested with no plan row behind them. The page builds one of these per
 * night from the PlanNight and the Pick that MealPlanner hands it, and the view
 * asks this class what to offer rather than deciding for itself — the whole
 * point being that a past night must not be offered a re-roll it would be
 * refused for (docs/decisions.md, MM-6).
 */
final class NightCard
{
    /**
     * What a retired dinner was taken out of, in the household's words
     * (MM-15 retires rather than deletes, so a locked night can still hold one).
     */
    public const VAULT = 'the vault';

    public const STASH = 'the stash';

    public function __construct(
        /** The plan_nights row, which is what every control on the card acts on. */
        public readonly int $id,
        /** "Mon 12 Jan". */
        public readonly string $date,
        /** The household's own name for the cook (HouseholdSettings::cookLabel()). */
        public readonly string $cook,
        /**
         * The time the picker allows on the night (Pick::timeLabel()): "15-min
         * chaos (capped from 60-min+ project)" on her solo Saturday, not the
         * week's hour (MM-20). Null when nobody is cooking.
         */
        public readonly ?string $timeAvailable,
        /** What is for dinner, in one line (Pick::describe()). */
        public readonly string $dinner,
        /**
         * What the planner and the picker have to say (Pick::explain()). Never
         * the household's own reason, which is $overrideNote (MM-20).
         */
        public readonly ?string $explanation = null,
        /** How to feed the kids from this dinner (AppPlan.md, section 1). */
        public readonly ?string $kidOffRamp = null,
        /** The household's reason for a one-off change to this date. */
        public readonly ?string $overrideNote = null,
        public readonly bool $hasPassed = false,
        public readonly bool $isLocked = false,
        public readonly bool $overridesSchedule = false,
        public readonly bool $isNightOff = false,
        public readonly bool $nothingFits = false,
        /** self::VAULT or self::STASH when the dinner has been retired; null otherwise. */
        public readonly ?string $retiredFrom = null,
        /** The CookAssignment the override form opens on. */
        public readonly ?string $cookChoice = null,
        /** The EffortTier the override form opens on. */
        public readonly ?string $timeChoice = null,
        /**
         * The planner's raw-split note on its own (MM-11): "Ground beef: use half,
         * put the rest back raw for White Boy Tacos on Tue 13 Jan." It is also
         * inside $explanation, which the Slack post and the reminders print whole;
         * `/plan` shows it as a line of its own (MM-37) beside $plannerNote.
         */
        public readonly ?string $splitNote = null,
        /**
         * $explanation without the raw-split note: the planner's own note and the
         * picker's reason. What `/plan` prints under a split line (MM-37).
         */
        public readonly ?string $plannerNote = null,
        /**
         * The EffortTier the picker allowed ($timeAvailable's tier), for the time
         * chip's colour and icon. Null when nobody is cooking.
         */
        public readonly ?string $timeTier = null,
        /** A portion out of the freezer stash rather than a recipe. */
        public readonly bool $isFreezerMeal = false,
    ) {}

    /**
     * What stands in the dish's photo circle while it has no photo, as a meaning:
     * a dish is the dinner colour, a freezer meal the freezer's, "Nothing fits"
     * is wrong (red), and a night off is quiet (docs/design.md, "Photos").
     */
    public function dishTone(): Meaning
    {
        return match (true) {
            $this->nothingFits => Meaning::Warn,
            $this->isNightOff => Meaning::Plain,
            $this->isFreezerMeal => Meaning::Thaw,
            default => Meaning::Dinner,
        };
    }

    public function dishIcon(): string
    {
        return match (true) {
            $this->nothingFits => 'alert-circle-outline',
            $this->isNightOff => 'food-off-outline',
            $this->isFreezerMeal => 'snowflake',
            default => 'silverware-fork-knife',
        };
    }

    /**
     * The cook's colour (docs/design.md: the cooks' colours follow the role, not
     * the name). A night off has no cook, so no colour.
     */
    public function cookTone(): Meaning
    {
        return Meaning::forCook(CookAssignment::tryFrom((string) $this->cookChoice) ?? CookAssignment::Nobody);
    }

    /**
     * One person, two together, or nobody at all.
     */
    public function cookIcon(): string
    {
        return match (CookAssignment::tryFrom((string) $this->cookChoice)) {
            CookAssignment::Together => 'account-multiple',
            CookAssignment::Me, CookAssignment::Partner => 'account',
            default => 'account-off-outline',
        };
    }

    /**
     * The time is quiet grey, except a project, which is the dinner colour
     * (docs/design.md, "Icons").
     */
    public function timeTone(): Meaning
    {
        return EffortTier::tryFrom((string) $this->timeTier) === EffortTier::Project60
            ? Meaning::Dinner
            : Meaning::Plain;
    }

    /**
     * A lightning bolt for the 15-minute chaos, a timer for the rest.
     */
    public function timeIcon(): string
    {
        return EffortTier::tryFrom((string) $this->timeTier) === EffortTier::Chaos15
            ? 'lightning-bolt'
            : 'timer-outline';
    }

    /**
     * Who cooks and how long they have, in one line: "Milly · 15-min chaos
     * (capped from 60-min+ project)", or just "Nobody" on a night off, which has
     * no time to speak of.
     */
    public function cookAndTime(): string
    {
        return $this->timeAvailable === null
            ? $this->cook
            : $this->cook.' · '.$this->timeAvailable;
    }

    /**
     * The household's own reason for a one-off change, labelled as theirs.
     *
     * Shown beside the planner's explanation, never instead of it: they are two
     * people talking (MM-20). Not on a night off, whose dinner line already
     * reads "Nobody cooking — Out for dinner".
     */
    public function householdNote(): ?string
    {
        if ($this->overrideNote === null || trim($this->overrideNote) === '' || $this->isNightOff) {
            return null;
        }

        return 'Just this date: '.$this->overrideNote;
    }

    /**
     * Is this night history?
     *
     * Then the page shows it and offers nothing. Every change is refused on a
     * night that has gone by — the planner refuses a re-roll, a hand-pick and
     * anything that would hand back a freezer portion that was eaten
     * (docs/decisions.md, MM-6), and this page refuses the rest, because the
     * night is the record of what the household actually cooked.
     */
    public function isReadOnly(): bool
    {
        return $this->hasPassed;
    }

    /**
     * A locked night is the household's own answer, so the planner refuses to
     * re-roll it: unlock it first (PlanningException::lockedNight).
     */
    public function canReroll(): bool
    {
        return ! $this->hasPassed && ! $this->isLocked;
    }

    /**
     * Choosing by hand outranks the picking rules — "until you shop, you can
     * re-roll, lock or swap any night" — including on a locked night, where the
     * household is replacing one settled answer with another.
     */
    public function canChoose(): bool
    {
        return ! $this->hasPassed;
    }

    public function canLock(): bool
    {
        return ! $this->hasPassed && ! $this->isLocked;
    }

    public function canUnlock(): bool
    {
        return ! $this->hasPassed && $this->isLocked;
    }

    /**
     * Who cooks, how long they have, a night off, or back to the normal week.
     */
    public function canOverride(): bool
    {
        return ! $this->hasPassed;
    }

    public function canGoBackToTheWeek(): bool
    {
        return ! $this->hasPassed && $this->overridesSchedule;
    }

    /**
     * Is there anything to change here at all?
     */
    public function canChange(): bool
    {
        return ! $this->hasPassed;
    }

    /**
     * The short words beside the date: what makes this night unlike the others.
     *
     * @return array<int, string>
     */
    public function badges(): array
    {
        return array_map(fn (array $chip) => $chip['label'], $this->chips());
    }

    /**
     * The same words as badges(), each with its meaning and icon, for the chips on
     * `/plan` (MM-37): "Cooked" and "Locked" are done green, "Just this date" is
     * quiet, a retired dinner is a prep-orange caution.
     *
     * @return array<int, array{label: string, tone: Meaning, icon: string}>
     */
    public function chips(): array
    {
        return array_values(array_filter([
            $this->hasPassed ? ['label' => 'Cooked', 'tone' => Meaning::Done, 'icon' => 'check'] : null,
            $this->isLocked ? ['label' => 'Locked', 'tone' => Meaning::Done, 'icon' => 'lock'] : null,
            $this->overridesSchedule ? ['label' => 'Just this date', 'tone' => Meaning::Plain, 'icon' => 'calendar-edit'] : null,
            $this->retiredFrom === null ? null : ['label' => (string) $this->retiredLabel(), 'tone' => Meaning::Prep, 'icon' => 'archive-outline'],
        ]));
    }

    /**
     * "Out of the vault" or "Out of the stash" for a retired dinner a night still
     * holds, null otherwise: the plan page's badge, and the kitchen board's label
     * (MM-27), which has no controls to explain.
     */
    public function retiredLabel(): ?string
    {
        return $this->retiredFrom === null ? null : 'Out of '.$this->retiredFrom;
    }

    /**
     * Why a dinner the household removed is still on the plan.
     *
     * Retiring a recipe or a freezer meal keeps every night that points at it
     * true (MM-15), and a locked night keeps the meal on purpose — "we are making
     * it one last time on Friday". So the page says so in words rather than
     * showing it as a normal dinner, and says which control changes it.
     */
    public function retirementNote(): ?string
    {
        if ($this->retiredFrom === null) {
            return null;
        }

        if ($this->hasPassed) {
            return sprintf(
                'Out of %s now — this night is the record of having cooked it.',
                $this->retiredFrom,
            );
        }

        if ($this->isLocked) {
            return sprintf(
                'Out of %s. The lock is what keeps it on this night: unlock it and the picker chooses again.',
                $this->retiredFrom,
            );
        }

        return sprintf(
            'Out of %s, so the picker will not choose it again. Re-roll the night to replace it.',
            $this->retiredFrom,
        );
    }

    /**
     * What the household can do about a night the rules ruled everything out on.
     *
     * "Nothing fits" is a stored decision rather than a failure (MM-6), and the
     * reason it carries is advice; this is the part of the advice that is about
     * this page.
     */
    public function deadEndAdvice(): ?string
    {
        return $this->nothingFits
            ? 'Add something that fits, or put a dinner on by hand.'
            : null;
    }
}
