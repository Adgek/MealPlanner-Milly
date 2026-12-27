<?php

use App\Enums\CookableBy;
use App\Enums\CookAssignment;
use App\Enums\EffortTier;
use App\Planning\MealPool;
use App\Planning\NightPicker;
use App\Planning\NothingFitsReason;
use App\Planning\Pick;
use App\Planning\SeededRandom;

/*
 * What a pick says about its night (MM-20).
 *
 * A pick is what every page, post and command renders, so it has to carry the
 * truth about the night it was made for: the time the picker actually allowed,
 * not the time the week scheduled, and the planner's own words kept apart from
 * the household's. Each of those was wrong in a way that read perfectly well —
 * "60-min+ project" over a freezer meal on her solo night, a "Kept Chili" note
 * hidden behind "At her parents'", and "Out for dinner" printed twice.
 *
 * Unit tests: no framework, no database (AGENTS.md).
 */

function pickedOn(
    CookAssignment $cook,
    EffortTier $timeBudget,
    array $recipes,
    array $freezerMeals = [],
    ?string $note = null,
    bool $overridesSchedule = false,
): Pick {
    return (new NightPicker(theRules()))->pick(
        aNight('2026-01-17', $cook, $timeBudget, $overridesSchedule, $note),
        new MealPool($recipes, $freezerMeals),
        new SeededRandom(1),
    );
}

it('carries the time the picker allowed on a solo night, not the hour the week gave it', function () {
    // My partner on her own on a 60-minute Saturday: the solo cap made it a
    // 15-minute night, which is the only reason a freezer meal could land on it.
    $pick = pickedOn(
        CookAssignment::Partner,
        EffortTier::Project60,
        [],
        [aFreezerMeal(1, 3, name: 'Frozen minestrone')],
    );

    expect($pick->describe())->toBe('Frozen minestrone (from the freezer)')
        ->and($pick->timeAvailable)->toBe(EffortTier::Chaos15)
        ->and($pick->night->timeBudget)->toBe(EffortTier::Project60)
        ->and($pick->isTimeCapped())->toBeTrue();
});

it('says the capped time first, and the scheduled time it was capped from', function () {
    $pick = pickedOn(
        CookAssignment::Partner,
        EffortTier::Project60,
        [aRecipe(1, CookableBy::Partner, EffortTier::Chaos15, name: 'Quick pasta')],
    );

    expect($pick->mealName)->toBe('Quick pasta')
        ->and($pick->timeLabel())->toBe('15-min chaos (capped from 60-min+ project)');
});

it('says only the time when nothing narrowed it', function () {
    $pick = pickedOn(CookAssignment::Together, EffortTier::Workhorse30, [aRecipe(1, name: 'Chili')]);

    expect($pick->timeAvailable)->toBe(EffortTier::Workhorse30)
        ->and($pick->isTimeCapped())->toBeFalse()
        ->and($pick->timeLabel())->toBe('30-min workhorse');
});

it('does not call a solo night that was already short a capped one', function () {
    // The cap narrows a night and never widens it, so a 15-minute night stays
    // exactly what the week said.
    $pick = pickedOn(
        CookAssignment::Partner,
        EffortTier::Chaos15,
        [aRecipe(1, CookableBy::Partner, EffortTier::Chaos15)],
    );

    expect($pick->timeLabel())->toBe('15-min chaos');
});

it('gives a night nobody cooks no time at all', function () {
    // The picker used no time on a night off. Printing the week's "30-min
    // workhorse" beside "Nobody cooking" would be a number nobody used.
    $pick = pickedOn(CookAssignment::Nobody, EffortTier::Workhorse30, [aRecipe(1)], note: 'Out for dinner');

    expect($pick->timeAvailable)->toBeNull()
        ->and($pick->timeLabel())->toBeNull();
});

it('carries the time a dead end was judged against', function () {
    // The reason already says "a solo night is capped at 15-min chaos"; the time
    // on the night has to agree with its own explanation.
    $pick = pickedOn(
        CookAssignment::Partner,
        EffortTier::Project60,
        [aRecipe(1, CookableBy::Me, EffortTier::Chaos15)],
    );

    expect($pick->reason)->toBeInstanceOf(NothingFitsReason::class)
        ->and($pick->timeAvailable)->toBe(EffortTier::Chaos15)
        ->and($pick->timeLabel())->toBe('15-min chaos (capped from 60-min+ project)');
});

it('keeps the time when the planner adds a note to a pick', function () {
    $pick = pickedOn(
        CookAssignment::Partner,
        EffortTier::Project60,
        [aRecipe(1, CookableBy::Partner, EffortTier::Chaos15, name: 'Quick pasta')],
    )->noted('Kept Quick pasta: nothing else fits.');

    expect($pick->timeAvailable)->toBe(EffortTier::Chaos15)
        ->and($pick->note)->toBe('Kept Quick pasta: nothing else fits.');
});

it('does not put the household’s reason for a night off in the planner’s mouth', function () {
    // `override_note` is the household's own reason ("Out for dinner"); the
    // pick's note is the planner talking. Copying one into the other printed the
    // reason twice on the plan page, and would have done in MM-9's post.
    $pick = pickedOn(
        CookAssignment::Nobody,
        EffortTier::Workhorse30,
        [aRecipe(1)],
        note: 'Out for dinner',
        overridesSchedule: true,
    );

    expect($pick->note)->toBeNull()
        ->and(theReasonFor($pick))->toBeNull()
        // The household's reason is still there, on the night it belongs to.
        ->and($pick->night->note)->toBe('Out for dinner')
        ->and($pick->describe())->toBe('Nobody cooking — Out for dinner');
});

it('keeps the planner’s note when the night also has the household’s reason', function () {
    // A night the household changed and the planner then had something to say
    // about: both are true, and neither replaces the other.
    $pick = Pick::recipe(
        aNight('2026-01-16', CookAssignment::Partner, EffortTier::Chaos15, overridesSchedule: true, note: 'Adrian at football'),
        aRecipe(1, CookableBy::Partner, EffortTier::Chaos15, name: 'Quick pasta'),
        EffortTier::Chaos15,
    )->noted('Kept Quick pasta: nothing else fits.');

    expect(theReasonFor($pick))->toBe('Kept Quick pasta: nothing else fits.')
        ->and($pick->night->note)->toBe('Adrian at football');
});

it('says the planner’s raw-split note with its other words, and keeps it when a note is added', function () {
    // MM-11: the split note is the planner talking, so it is part of explain(),
    // which is what /plan, the dashboard, the Slack post and milly:plan print.
    $pick = Pick::recipe(aNight('2026-01-12'), aRecipe(1, name: 'Beef Bulgogi'))
        ->withSplitNote('Ground beef: use half, put the rest back raw for White Boy Tacos on Tue 13 Jan.');

    expect(theReasonFor($pick))->toBe('Ground beef: use half, put the rest back raw for White Boy Tacos on Tue 13 Jan.')
        ->and(theReasonFor($pick->noted('Kept Beef Bulgogi: nothing else fits.')))
        ->toBe('Kept Beef Bulgogi: nothing else fits. Ground beef: use half, put the rest back raw for White Boy Tacos on Tue 13 Jan.')
        ->and($pick->night->note)->toBeNull()
        ->and(theReasonFor($pick->withSplitNote(null)))->toBeNull();
});

it('leaves the raw-split note out when a page shows it on its own line (MM-37)', function () {
    $pick = Pick::recipe(aNight('2026-01-12'), aRecipe(1, name: 'Beef Bulgogi'))
        ->withSplitNote('Ground beef: use half, put the rest back raw for White Boy Tacos on Tue 13 Jan.')
        ->noted('Kept Beef Bulgogi: nothing else fits.');
    $label = fn (CookAssignment $cook) => $cook->label();

    expect($pick->explain($label, withSplit: false))->toBe('Kept Beef Bulgogi: nothing else fits.')
        ->and($pick->withSplitNote('Ground beef: the raw half.')->explain($label, withSplit: false))
        ->toBe('Kept Beef Bulgogi: nothing else fits.')
        ->and(Pick::recipe(aNight('2026-01-12'), aRecipe(1))->withSplitNote('A split.')->explain($label, withSplit: false))
        ->toBeNull();
});
