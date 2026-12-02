<?php

use App\Models\PlanNight;

/*
 * The rows MM-20's fix came too late for.
 *
 * Until MM-20 a night off copied the household's reason into `pick_note`, the
 * column that is the planner talking. Stopping the copy does nothing for the
 * nights already planned, which would go on printing "Out for dinner" twice on
 * the plan page until each was planned again — so a migration takes the copies
 * back out.
 */

function theMigrationClearingCopiedNotes(): object
{
    return require database_path('migrations/2026_12_02_000001_clear_override_notes_copied_into_pick_note.php');
}

it('takes the household’s reason back out of the planner’s note on a night off', function () {
    $nightOff = PlanNight::factory()->nightOff('Out for dinner')->create(['pick_note' => 'Out for dinner']);

    theMigrationClearingCopiedNotes()->up();

    expect($nightOff->refresh()->pick_note)->toBeNull()
        // The household's own words stay exactly where they were.
        ->and($nightOff->override_note)->toBe('Out for dinner');
});

it('leaves the planner’s own words on every other night alone', function () {
    $kept = PlanNight::factory()->withRecipe()->create(['pick_note' => 'Kept Chili: nothing else fits.']);
    $overridden = PlanNight::factory()->withRecipe()->create([
        'overrides_schedule' => true,
        'override_note' => 'Adrian at football',
        'pick_note' => 'Kept Quick pasta: nothing else fits.',
    ]);

    theMigrationClearingCopiedNotes()->up();

    expect($kept->refresh()->pick_note)->toBe('Kept Chili: nothing else fits.')
        ->and($overridden->refresh()->pick_note)->toBe('Kept Quick pasta: nothing else fits.')
        ->and($overridden->override_note)->toBe('Adrian at football');
});
