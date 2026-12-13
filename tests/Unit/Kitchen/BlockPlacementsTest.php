<?php

use App\Enums\ProjectDueReason;
use App\Kitchen\BlockChanges;
use App\Kitchen\BlockPlacements;
use App\Kitchen\ProjectCadence;

/*
 * Placing kitchen projects on a plan's prep block (MM-12): the decisions
 * KitchenProjects::placeOn() writes down, as a plain rule over plain values.
 *
 * The block is Mon 12 Jan; "today" is Sat 10 Jan unless a test says otherwise.
 * Projects are keyed by name here; the database version keys them by id.
 *
 * Unit tests: no framework, no database (AGENTS.md).
 */

/**
 * @param  array<string, ProjectCadence>  $projects
 * @param  array<string, array{done: bool, prepDate: string}>  $ours
 * @param  array<int, string>  $waitingElsewhere
 * @param  array<int, string>  $othersOnTheBlock
 */
function placeOnTheBlock(
    array $projects,
    array $ours = [],
    array $waitingElsewhere = [],
    array $othersOnTheBlock = [],
    ?string $block = '2026-01-12',
    string $today = '2026-01-10',
    bool $planHasPassed = false,
): BlockChanges {
    return BlockPlacements::decide(
        block: $block === null ? null : aDate($block),
        today: aDate($today),
        planHasPassed: $planHasPassed,
        projects: $projects,
        ours: array_map(fn (array $row) => ['done' => $row['done'], 'prepDate' => aDate($row['prepDate'])], $ours),
        waitingElsewhere: $waitingElsewhere,
        othersOnTheBlock: $othersOnTheBlock,
    );
}

it('puts a project on the block it is due by, and says why', function () {
    $changes = placeOnTheBlock([
        'soup' => new ProjectCadence(aDate('2025-12-22'), 21),        // due Mon 12
        'hummus' => new ProjectCadence(null, 14),                     // never done
        'stock' => new ProjectCadence(aDate('2026-01-07'), 7),        // due Wed 14: not yet
        'sauce' => new ProjectCadence(aDate('2026-01-07'), 30, true), // low stash
    ]);

    expect($changes->add)->toBe([
        'soup' => ProjectDueReason::Due,
        'hummus' => ProjectDueReason::NeverDone,
        'sauce' => ProjectDueReason::StashLow,
    ])
        ->and($changes->refresh)->toBe([])
        ->and($changes->remove)->toBe([]);
});

it('keeps a project that is done on the block, whatever its cadence says now', function () {
    $changes = placeOnTheBlock(
        ['hummus' => new ProjectCadence(aDate('2026-01-12'), 7)],
        ours: ['hummus' => ['done' => true, 'prepDate' => '2026-01-12']],
    );

    expect($changes->isEmpty())->toBeTrue();
});

it('re-judges a project not done yet: kept and refreshed while due, taken off when not', function () {
    $changes = placeOnTheBlock(
        [
            'hummus' => new ProjectCadence(null, 7),
            'stock' => new ProjectCadence(aDate('2026-01-09'), 7), // typed in as made yesterday
        ],
        ours: [
            'hummus' => ['done' => false, 'prepDate' => '2026-01-12'],
            'stock' => ['done' => false, 'prepDate' => '2026-01-12'],
        ],
    );

    expect($changes->refresh)->toBe(['hummus' => ProjectDueReason::NeverDone])
        ->and($changes->remove)->toBe(['stock'])
        ->and($changes->add)->toBe([]);
});

it('puts a project on one upcoming block at a time', function () {
    $changes = placeOnTheBlock(['hummus' => new ProjectCadence(null, 7)], waitingElsewhere: ['hummus']);

    expect($changes->add)->toBe([]);
});

it('takes the block from another plan that still has it, and places those projects here', function () {
    // The shopping days moved, and an older plan still holds Monday's block.
    $changes = placeOnTheBlock(
        ['hummus' => new ProjectCadence(null, 7)],
        waitingElsewhere: ['hummus'],
        othersOnTheBlock: ['hummus'],
    );

    expect($changes->takeTheBlock)->toBeTrue()
        ->and($changes->add)->toBe(['hummus' => ProjectDueReason::NeverDone]);
});

it('leaves a block that has gone by as the record of what was on it', function () {
    $changes = placeOnTheBlock(
        ['hummus' => new ProjectCadence(aDate('2026-01-12'), 7), 'stock' => new ProjectCadence(null, 7)],
        ours: ['hummus' => ['done' => false, 'prepDate' => '2026-01-12']],
        today: '2026-01-13',
    );

    expect($changes->isEmpty())->toBeTrue();
});

it('leaves a plan that has gone by alone', function () {
    expect(placeOnTheBlock(['hummus' => new ProjectCadence(null, 7)], planHasPassed: true)->isEmpty())->toBeTrue();
});

it('takes the projects not done yet off a window that no longer has a block, and keeps the done ones', function () {
    $changes = placeOnTheBlock(
        ['hummus' => new ProjectCadence(null, 7), 'soup' => new ProjectCadence(null, 21), 'stock' => new ProjectCadence(null, 7)],
        ours: [
            'hummus' => ['done' => false, 'prepDate' => '2026-01-12'],
            'soup' => ['done' => true, 'prepDate' => '2026-01-12'],
            'stock' => ['done' => false, 'prepDate' => '2026-01-05'], // a block already gone by
        ],
        block: null,
    );

    expect($changes->remove)->toBe(['hummus'])
        ->and($changes->add)->toBe([]);
});

it('places on a block today, the day it happens', function () {
    expect(placeOnTheBlock(['hummus' => new ProjectCadence(null, 7)], today: '2026-01-12')->add)
        ->toBe(['hummus' => ProjectDueReason::NeverDone]);
});
