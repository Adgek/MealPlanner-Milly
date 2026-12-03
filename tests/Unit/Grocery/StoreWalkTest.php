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
