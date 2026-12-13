<?php

use App\Support\ListedOnce;

/*
 * One name, one row, on the three short-list editors (MM-15, MM-25): the bulk
 * ingredients, the freezer stash and the kid backup foods.
 *
 * Each of those tables has a unique index on `name`, and a form can add several
 * rows before any of them is saved, so `Rule::unique` (which asks the database)
 * cannot see two new rows that collide with each other. This rule can. It has to
 * call two names the same exactly when the column will: the tables are
 * `utf8mb4_unicode_ci`, so case, accents and trailing spaces do not count there.
 *
 * Unit tests: no framework, no database (AGENTS.md).
 */

it('marks both rows of a name typed twice, so each says why', function () {
    expect(ListedOnce::repeated(['Bread', 'Yogurt tubes', 'Bread']))
        ->toBe([0, 2]);
});

it('finds nothing when every name is different', function () {
    expect(ListedOnce::repeated(['Bread', 'Yogurt tubes', 'Crackers']))->toBe([])
        ->and(ListedOnce::repeated([]))->toBe([]);
});

it('ignores case and the spaces around a name', function () {
    expect(ListedOnce::repeated(['Ground beef', ' ground BEEF  ']))->toBe([0, 1]);
});

it('ignores accents, as the column does', function () {
    // "Crème fraîche" and "Creme fraiche" are one row to utf8mb4_unicode_ci, so the
    // second would pass the form and then break the save on the unique index.
    expect(ListedOnce::repeated(['Crème fraîche', 'Creme fraiche']))->toBe([0, 1])
        ->and(ListedOnce::repeated(['Café au lait', 'CAFE AU LAIT']))->toBe([0, 1]);
});

it('keeps names that differ by a space in the middle apart, as the column does', function () {
    expect(ListedOnce::repeated(['Ground beef', 'Groundbeef']))->toBe([]);
});

it('never counts a blank row as a name', function () {
    // An empty row is the "required" rule's business, not a duplicate.
    expect(ListedOnce::repeated(['', '  ', null, 'Bread']))->toBe([]);
});

it('keeps the form’s own row numbers', function () {
    expect(ListedOnce::repeated([3 => 'Bread', 7 => 'Crackers', 9 => 'bread']))->toBe([3, 9]);
});

it('answers for one row', function () {
    $names = ['Bread', 'Crackers', 'bread'];

    expect(ListedOnce::isRepeated($names, 0))->toBeTrue()
        ->and(ListedOnce::isRepeated($names, 1))->toBeFalse()
        ->and(ListedOnce::isRepeated($names, 2))->toBeTrue()
        ->and(ListedOnce::isRepeated($names, 5))->toBeFalse();
});

it('reads a list posted as a name as no name, and a number as its digits', function () {
    // A hand-built request is answered by the other rules, never crashed on here.
    expect(ListedOnce::repeated([['Bread'], 'Bread', 12, '12']))->toBe([2, 3]);
});
