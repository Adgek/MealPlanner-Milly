<?php

use App\Vault\BulkMarks;

/*
 * The bulk mark on an ingredient row (MM-28): "this row is a bulk pack named
 * like the row". The recipe's packs are what is stored; a row's mark is read
 * from them, so the rule that connects the two is the whole feature, and each
 * part of it is pinned here with plain values (AGENTS.md).
 *
 * Two names are one pack exactly when the bulk_ingredients column would call
 * them one: case, accents and the spaces at the ends do not count, a space in
 * the middle does (ListedOnce, MM-25).
 */

it('calls a row and a pack the same when the column would', function () {
    expect(BulkMarks::namedLike('ground beef', 'Ground beef'))->toBeTrue()
        ->and(BulkMarks::namedLike(' GROUND BEEF ', 'Ground beef'))->toBeTrue()
        ->and(BulkMarks::namedLike('Creme fraiche', 'Crème fraîche'))->toBeTrue()
        ->and(BulkMarks::namedLike('Groundbeef', 'Ground beef'))->toBeFalse()
        ->and(BulkMarks::namedLike('Lean ground beef', 'Ground beef'))->toBeFalse()
        ->and(BulkMarks::namedLike('', ''))->toBeFalse();
});

it('marks the rows a recipe\'s packs are named like when it is opened, and keeps the rest apart', function () {
    [$marks, $others] = BulkMarks::open(
        ['Ground beef', 'Corn tortillas', 'Onion'],
        [7 => 'ground beef', 9 => 'Tortillas'],
    );

    expect($marks)->toBe([0 => true, 1 => false, 2 => false])
        // Tortillas is split by this recipe, but no row is called that: the
        // pack stays on the recipe, in the other packs.
        ->and($others)->toBe([9]);
});

it('marks every row of one name, since they are one pack', function () {
    // Garlic in cloves and in a jar is one name, so one pack.
    [$marks] = BulkMarks::open(['Garlic', 'Garlic', 'Onion'], [3 => 'Garlic']);

    expect($marks)->toBe([0 => true, 1 => true, 2 => false]);
});

it('turns a mark on or off on every row of the same name together', function () {
    $names = ['Garlic', 'Onion', 'garlic'];

    expect(BulkMarks::set($names, [false, false, false], 0, true))->toBe([true, false, true])
        ->and(BulkMarks::set($names, [true, false, true], 2, false))->toBe([false, false, false])
        ->and(BulkMarks::set($names, [false, true, false], 1, false))->toBe([false, false, false]);
});

it('moves a ticked pack onto a row once a row is named like it, so the two controls never disagree', function () {
    $packs = [4 => 'Tortillas', 5 => 'Ground beef', 6 => 'Rice'];

    [$marks, $ticked] = BulkMarks::reconcile(
        ['Ground beef', 'Tortillas'],
        [true, false],
        [4, 6],
        $packs,
    );

    expect($marks)->toBe([true, true])
        ->and($ticked)->toBe([6]);
});

it('marks a row named like a marked row, and keeps a tick for a pack the page does not know', function () {
    [$marks, $ticked] = BulkMarks::reconcile(
        ['Ground beef', 'Onion', 'ground beef'],
        [true, false, false],
        [99],
        [5 => 'Ground beef'],
    );

    expect($marks)->toBe([true, false, true])
        // 99 is not a pack the page knows. The save refuses it, so it is kept
        // for the "no longer exists" message rather than dropped in silence.
        ->and($ticked)->toBe([99]);
});

it('never marks a row with no name', function () {
    [$marks] = BulkMarks::reconcile(['', 'Onion'], [true, false], [], []);

    expect($marks)->toBe([true, false]);

    // ...but the mark is left as typed, so the save can say "name it".
    [$opened] = BulkMarks::open(['', 'Onion'], [1 => 'Onion']);
    expect($opened)->toBe([false, true]);
});

it('gives each pack one lead row, the first marked row of its name, which carries its fridge life', function () {
    expect(BulkMarks::leads(
        ['Garlic', 'Ground beef', 'garlic', 'Onion', 'Ground beef'],
        [true, false, true, true, false],
    ))->toBe([0 => 0, 2 => 0, 3 => 3]);
});

it('puts the packs of a recipe together from several lists, each name once, the first spelling kept', function () {
    expect(BulkMarks::union(
        ['bulk_packs[0]' => 'Chicken thighs', 'bulk_packs[1]' => 'Tortillas'],
        ['ingredients[0]' => 'chicken thighs', 'ingredients[3]' => 'Rice'],
    ))->toBe([
        'bulk_packs[0]' => 'Chicken thighs',
        'bulk_packs[1]' => 'Tortillas',
        'ingredients[3]' => 'Rice',
    ])
        ->and(BulkMarks::union([], []))->toBe([])
        ->and(BulkMarks::union([0 => 'Crème fraîche', 1 => 'creme fraiche']))->toBe([0 => 'Crème fraîche']);
});

it('writes a pack\'s fridge life only when the household typed one', function () {
    // A new pack is written as typed: blank is "the Settings default".
    expect(BulkMarks::writesFridgeLife('', null, packExists: false))->toBeTrue()
        ->and(BulkMarks::writesFridgeLife('3', null, packExists: false))->toBeTrue()
        // A pack the box was filled from: only a change is written, so a page
        // left open does not undo the bulk ingredients page.
        ->and(BulkMarks::writesFridgeLife('2', '2', packExists: true))->toBeFalse()
        ->and(BulkMarks::writesFridgeLife('3', '2', packExists: true))->toBeTrue()
        ->and(BulkMarks::writesFridgeLife('', '2', packExists: true))->toBeTrue()
        ->and(BulkMarks::writesFridgeLife('', '', packExists: true))->toBeFalse()
        // Made by another save since the box was filled: a blank box says
        // nothing, so the other save's fridge life stands.
        ->and(BulkMarks::writesFridgeLife('', null, packExists: true))->toBeFalse()
        ->and(BulkMarks::writesFridgeLife('4', null, packExists: true))->toBeTrue();
});
