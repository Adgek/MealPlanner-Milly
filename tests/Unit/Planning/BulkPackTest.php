<?php

use App\Planning\BulkPack;
use Carbon\CarbonImmutable;

/*
 * The fridge-life maths for a raw split (MM-11): how long the raw second half of a
 * bulk pack keeps, counted from the shopping day.
 *
 * Plain values, no database (AGENTS.md). Sunday 11 January 2026 is the shop; its
 * window is Mon 12 to Wed 14.
 */

it('keeps the raw half through the shopping day plus its fridge life', function () {
    $beef = aPack(fridgeLifeDays: 2);
    $sunday = aDate('2026-01-11');

    expect($beef->keepsRawOn($sunday, aDate('2026-01-12')))->toBeTrue()
        ->and($beef->keepsRawOn($sunday, aDate('2026-01-13')))->toBeTrue()
        ->and($beef->keepsRawOn($sunday, aDate('2026-01-14')))->toBeFalse()
        ->and($beef->keepsRawUntil($sunday)->toDateString())->toBe('2026-01-13');
});

it('counts the shopping day as day nought', function () {
    // A one-day pack bought on Sunday is good for Monday's dinner and no later.
    $chicken = aPack(name: 'Chicken thighs', fridgeLifeDays: 1);
    $sunday = aDate('2026-01-11');

    expect($chicken->keepsRawOn($sunday, aDate('2026-01-11')))->toBeTrue()
        ->and($chicken->keepsRawOn($sunday, aDate('2026-01-12')))->toBeTrue()
        ->and($chicken->keepsRawOn($sunday, aDate('2026-01-13')))->toBeFalse();
});

it('uses each pack’s own fridge life', function () {
    $wednesday = aDate('2026-01-14');

    expect(aPack(fridgeLifeDays: 2)->keepsRawOn($wednesday, aDate('2026-01-17')))->toBeFalse()
        ->and(aPack(fridgeLifeDays: 3)->keepsRawOn($wednesday, aDate('2026-01-17')))->toBeTrue();
});

it('counts calendar dates, not instants, across a month end and a clock change', function () {
    // Toronto springs forward on Sunday 8 March 2026, so that day is 23 hours long.
    // A shop on Saturday the 7th with two days of fridge life still covers Monday.
    $beef = aPack(fridgeLifeDays: 2);
    $saturday = CarbonImmutable::parse('2026-03-07 23:30:00', 'America/Toronto');

    expect($beef->keepsRawOn($saturday, CarbonImmutable::parse('2026-03-09 00:10:00', 'America/Toronto')))->toBeTrue()
        ->and($beef->keepsRawOn($saturday, CarbonImmutable::parse('2026-03-10 18:00:00', 'America/Toronto')))->toBeFalse()
        ->and(aPack(fridgeLifeDays: 2)->keepsRawUntil(aDate('2026-01-30'))->toDateString())->toBe('2026-02-01');
});

it('reads a late-evening shop as the day it is in the kitchen, not in UTC', function () {
    // 9pm on Sunday in Toronto is already Monday in UTC. The day the household
    // shopped is Sunday, so Tuesday is the last night a two-day pack keeps.
    $beef = aPack(fridgeLifeDays: 2);
    $sundayEvening = CarbonImmutable::parse('2026-01-11 21:00:00', 'America/Toronto');

    expect($beef->keepsRawUntil($sundayEvening)->toDateString())->toBe('2026-01-13');
});

it('is a plain value with a name and a fridge life', function () {
    $pack = new BulkPack(id: 7, name: 'Ground beef', fridgeLifeDays: 2);

    expect($pack->id)->toBe(7)
        ->and($pack->name)->toBe('Ground beef')
        ->and($pack->fridgeLifeDays)->toBe(2);
});

it('holds the one range a raw split’s fridge life can be (MM-25)', function () {
    // A day at least, a fortnight at most: past that it is a freezer item. The
    // Settings page, the bulk-ingredient editor and the pairing all read these.
    expect(BulkPack::SHORTEST_FRIDGE_LIFE_DAYS)->toBe(1)
        ->and(BulkPack::LONGEST_FRIDGE_LIFE_DAYS)->toBe(14);
});

it('reads a stored fridge life outside that range as its nearest end', function (int $stored, int $read) {
    // Only SQL or an import can store one; the editors refuse it. The pairing
    // then works to the same range the pages enforce, rather than keeping beef
    // raw for a month or for no nights at all.
    expect(BulkPack::keepableDays($stored))->toBe($read);
})->with([
    'none' => [0, 1],
    'a day' => [1, 1],
    'two days' => [2, 2],
    'a fortnight' => [14, 14],
    'a month' => [30, 14],
]);
