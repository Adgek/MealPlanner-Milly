<?php

namespace App\Planning;

use App\Enums\EffortTier;
use App\Settings\HouseholdSettings;

/**
 * The household's answers to the questions the picker has to ask.
 *
 * Every one of these is a Settings value with a starting default, not a constant
 * (AGENTS.md): how strict my partner's solo nights are, how long a meal counts as
 * recently cooked, whether the freezer stash is reserved for solo and chaos nights,
 * how strongly a dinner that splits a bulk pack is preferred, and how many unhealthy
 * dinners in a row are fine.
 * The picker takes them as plain values so the rules can be tested at any
 * setting, including ones the household hasn't chosen.
 */
final class PlanningRules
{
    /** The starting raw-split preference, and the Settings page's range for it (MM-27). */
    public const STARTING_RAW_SPLIT_PREFERENCE = 10;

    public const LEAST_RAW_SPLIT_PREFERENCE = 1;

    public const MOST_RAW_SPLIT_PREFERENCE = 50;

    /** How many unhealthy dinners in a row to start with, and the Settings page's range for it (MM-48). */
    public const STARTING_UNHEALTHY_DINNERS_IN_A_ROW = 1;

    public const LEAST_UNHEALTHY_DINNERS_IN_A_ROW = 0;

    public const MOST_UNHEALTHY_DINNERS_IN_A_ROW = 7;

    public function __construct(
        /**
         * The most effort a recipe may demand when my partner cooks alone.
         */
        public readonly EffortTier $partnerSoloEffortCap,
        /**
         * How many days back a meal counts as recently cooked.
         */
        public readonly int $varietyLookbackDays,
        /**
         * Spend a freezer portion only on my partner's solo nights and on 15-minute
         * chaos nights (AppPlan.md: the stash is "for my partner's solo nights or
         * chaos nights").
         */
        public readonly bool $freezerMealsOnSoloOrChaosNightsOnly,
        /**
         * How many times its tickets a dinner gets when it would split a bulk pack
         * with one already on the window, inside the pack's fridge life (MM-11;
         * MM-11's constant, a setting since MM-27). 1 is no preference. It never
         * lets a second half past the fridge life in: that is the fridge life's.
         */
        public readonly int $rawSplitPreference = self::STARTING_RAW_SPLIT_PREFERENCE,
        /**
         * How many unhealthy dinners in a row are fine before the picker looks for
         * something else (MM-48). 0 turns the rule off. UnhealthyNights does the
         * counting.
         */
        public readonly int $unhealthyDinnersInARow = self::STARTING_UNHEALTHY_DINNERS_IN_A_ROW,
    ) {}

    /**
     * The rules as the household has them in Settings, read in one query.
     */
    public static function fromSettings(): self
    {
        // One read for them all, not one each: a hand-pick list is read on every poll
        // while a night is open (MM-27).
        return HouseholdSettings::readingOnce(fn () => new self(
            partnerSoloEffortCap: HouseholdSettings::partnerSoloEffortCap(),
            varietyLookbackDays: HouseholdSettings::varietyLookbackDays(),
            freezerMealsOnSoloOrChaosNightsOnly: HouseholdSettings::freezerMealsOnSoloOrChaosNightsOnly(),
            rawSplitPreference: HouseholdSettings::rawSplitPreference(),
            unhealthyDinnersInARow: HouseholdSettings::unhealthyDinnersInARow(),
        ));
    }

    /**
     * How much cooking a night can actually take on.
     *
     * The weekly schedule says how much time there is; a solo night for my
     * partner narrows it, never widens it, so a 60-minute Saturday she is on her
     * own for is still a 15-minute night.
     */
    public function timeAvailableOn(NightBrief $night): EffortTier
    {
        if (! $night->isPartnerSolo()) {
            return $night->timeBudget;
        }

        return $night->timeBudget->minutes() <= $this->partnerSoloEffortCap->minutes()
            ? $night->timeBudget
            : $this->partnerSoloEffortCap;
    }

    /**
     * May a freezer portion be spent on this night?
     *
     * With the rule on, yes on my partner's solo nights and on any night with 15
     * minutes in it. The gate does not read the solo cap: the cap decides how much
     * time she has on her own, not whether it is her night, so raising it cannot
     * shut the stash (MM-18). On a solo night the time available is never more
     * than the cap, so "solo" is the whole of the solo case.
     */
    public function allowsFreezerMealOn(NightBrief $night): bool
    {
        if (! $this->freezerMealsOnSoloOrChaosNightsOnly) {
            return true;
        }

        if ($night->isPartnerSolo()) {
            return true;
        }

        return $this->timeAvailableOn($night)->minutes() <= EffortTier::Chaos15->minutes();
    }
}
