<?php

use App\Grocery\StoreWalk;

/*
 * The household's walk round the store, as typed on the Settings page (MM-22).
 *
 * Section names are free text, so the form has to settle three things before
 * the walk is stored: what a typed name is, that a blank row is nothing, and
 * that one aisle cannot be walked twice. "Produce" and "produce " are one aisle
 * to the grocery list (MM-7), so they are one aisle here too — otherwise the
 * page would accept a walk the list quietly reads differently.
 *
 * Unit tests: no framework, no database (AGENTS.md).
 */

it('tidies each name the way the list reads it', function () {
    expect(StoreWalk::tidy(['  Produce ', "Dry\t goods", 'Meat']))
        ->toBe(['Produce', 'Dry goods', 'Meat']);
});

it('drops a blank row rather than storing an aisle called nothing', function () {
    expect(StoreWalk::tidy(['Produce', '', '   ', 'Meat', null]))
        ->toBe(['Produce', 'Meat']);
});

it('keeps the household’s own capitalisation', function () {
    expect(StoreWalk::tidy(['produce', 'DELI']))->toBe(['produce', 'DELI']);
});

it('finds an aisle written down twice, however it was capitalised', function () {
    expect(StoreWalk::repeats(['Produce', 'Meat', 'produce', 'Dairy', 'MEAT']))
        ->toBe([2 => 'produce', 4 => 'MEAT']);
});

it('finds no repeats in a walk where every aisle is different', function () {
    expect(StoreWalk::repeats(['Produce', 'Meat', 'Dairy']))->toBe([])
        ->and(StoreWalk::repeats([]))->toBe([]);
});

it('only flags the later copy, so the first stays where the household put it', function () {
    expect(StoreWalk::repeats(['Bakery', 'Bakery', 'Bakery']))
        ->toBe([1 => 'Bakery', 2 => 'Bakery']);
});

it('knows whether an aisle is already on the walk', function () {
    expect(StoreWalk::contains(['Produce', 'Meat'], ' produce'))->toBeTrue()
        ->and(StoreWalk::contains(['Produce', 'Meat'], 'Dairy'))->toBeFalse()
        ->and(StoreWalk::contains([], 'Dairy'))->toBeFalse();
});

it('keeps the form’s rows a plain list of strings, whatever was posted', function () {
    // A hand-built request can post a row that is a list, or the walk as a keyed
    // object. Blade would fail on either before validation ran (MM-22 review).
    expect(StoreWalk::rows(['first' => 'Produce', 'then' => ['x'], 'last' => 'Dairy']))
        ->toBe(['Produce', '', 'Dairy'])
        ->and(StoreWalk::rows(['Produce', null, 12, (object) ['a' => 1]]))
        ->toBe(['Produce', '', '12', ''])
        ->and(StoreWalk::rows('Produce'))->toBe([])
        ->and(StoreWalk::rows(null))->toBe([]);
});

it('leaves a row being typed exactly as it is', function () {
    // Unlike tidy(): rows do not close up or trim under a thumb mid-edit.
    expect(StoreWalk::rows(['Produce', '', ' Meat ']))->toBe(['Produce', '', ' Meat ']);
});

it('knows the one name the list keeps a fixed place for (MM-27)', function () {
    // "Check you have" is not an aisle: it is the pantry basics, always last
    // (MM-7). "Other" is the home of lines with no section, and the walk does
    // move it (GrocerySectionOrderTest), so it is an aisle like any other.
    expect(StoreWalk::hasAFixedPlace('Check you have'))->toBeTrue()
        ->and(StoreWalk::hasAFixedPlace('  check YOU have '))->toBeTrue()
        ->and(StoreWalk::hasAFixedPlace('Other'))->toBeFalse()
        ->and(StoreWalk::hasAFixedPlace('Produce'))->toBeFalse();
});
