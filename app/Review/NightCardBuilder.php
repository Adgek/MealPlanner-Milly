<?php

namespace App\Review;

use App\Enums\NightSelection;
use App\Models\PlanNight;
use App\Planning\Pick;
use App\Settings\HouseholdSettings;

/**
 * Builds the NightCard for one saved night, from the row and what the picker says.
 *
 * Moved here from the plan page (MM-9) so the Slack post and `/plan` read a night
 * the same way: the same cook name, the same time, the same kid off-ramp, the same
 * "retired" note. The page then only adds what is about its own controls.
 *
 * The page's controls are not decided here. A card says what the night is; the
 * page asks NightCard which controls to offer.
 */
final class NightCardBuilder
{
    public static function for(PlanNight $night, Pick $pick): NightCard
    {
        return new NightCard(
            id: (int) $night->getKey(),
            date: $night->date->format('D j M'),
            // The household's own name for the cook, so renaming one in Settings
            // renames them here (MM-4).
            cook: HouseholdSettings::cookLabel($night->cook),
            // The time the picker allows, not the week's alone: a solo night
            // reads "15-min chaos (capped from 60-min+ project)" (MM-20).
            timeAvailable: $pick->timeLabel(),
            dinner: $pick->describe(),
            explanation: $pick->explain(HouseholdSettings::cookLabel(...)),
            kidOffRamp: $night->kidOffRamp(),
            overrideNote: $night->override_note,
            hasPassed: $night->hasPassed(),
            isLocked: $night->is_locked,
            overridesSchedule: $night->overrides_schedule,
            isNightOff: $night->selection === NightSelection::NightOff,
            nothingFits: $night->nothingFits(),
            retiredFrom: self::retiredFrom($night),
            cookChoice: $night->cook->value,
            timeChoice: $night->time_budget->value,
            splitNote: $pick->splitNote,
            plannerNote: $pick->explain(HouseholdSettings::cookLabel(...), withSplit: false),
            timeTier: $pick->timeAvailable?->value,
            isFreezerMeal: $night->selection === NightSelection::FreezerItem,
        );
    }

    /**
     * Has the household taken this dinner out of circulation?
     *
     * Retiring keeps the row and every night that points at it (MM-15), so a
     * locked night can still be holding one on purpose. The page says so rather
     * than showing it as a normal dinner.
     */
    private static function retiredFrom(PlanNight $night): ?string
    {
        return match (true) {
            $night->selection === NightSelection::Recipe
                && $night->recipe?->isRetired() === true => NightCard::VAULT,
            $night->selection === NightSelection::FreezerItem
                && $night->freezerItem?->isRetired() === true => NightCard::STASH,
            default => null,
        };
    }
}
