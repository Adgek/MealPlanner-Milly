<?php

use App\Planning\RawSplit;
use App\Planning\RawSplitPairing;
use App\Planning\RecipeOption;
use App\Planning\SplitFit;

/*
 * The raw-split pairing rule (MM-11, AppPlan.md "Bulk Ingredient Synergy"), on plain
 * values with no database.
 *
 * Two dinners of one window that share a bulk pack split it: buy one big pack, use
 * half for the first, put the raw half back in the fridge for the second. The second
 * has to fall within the pack's fridge life, counted from the shopping day; when it
 * does not (a hand-pick, a locked night), the first meal says to freeze the second
 * half instead.
 *
 * Sunday 11 January 2026 is the shop. Its window is Mon 12, Tue 13 and Wed 14.
 */

function aBeefRecipe(int $id, string $name, int $fridgeLifeDays = 2): RecipeOption
{
    return aRecipe($id, name: $name, packs: [aPack(1, 'Ground beef', $fridgeLifeDays)]);
}

it('pairs two dinners that share a pack, inside the fridge life', function () {
    $splits = RawSplitPairing::pairs([
        onNight('2026-01-12', aBeefRecipe(1, 'Beef Bulgogi')),
        onNight('2026-01-13', aBeefRecipe(2, 'White Boy Tacos')),
    ], aDate('2026-01-11'));

    expect($splits)->toHaveCount(1)
        ->and($splits[0]->pack->name)->toBe('Ground beef')
        ->and($splits[0]->first->recipe->name)->toBe('Beef Bulgogi')
        ->and($splits[0]->second->recipe->name)->toBe('White Boy Tacos')
        ->and($splits[0]->keepsRaw)->toBeTrue();
});

it('tells the first meal to use half and put the rest back raw', function () {
    [$split] = RawSplitPairing::pairs([
        onNight('2026-01-12', aBeefRecipe(1, 'Beef Bulgogi')),
        onNight('2026-01-13', aBeefRecipe(2, 'White Boy Tacos')),
    ], aDate('2026-01-11'));

    expect($split->noteFor(aDate('2026-01-12')))
        ->toBe('Ground beef: use half, put the rest back raw for White Boy Tacos on Tue 13 Jan.')
        ->and($split->noteFor(aDate('2026-01-13')))
        ->toBe('Ground beef: the raw half put back from Beef Bulgogi on Mon 12 Jan.')
        ->and($split->noteFor(aDate('2026-01-14')))->toBeNull();
});

it('pairs past the fridge life too, and tells the first meal to freeze the second half', function () {
    // What a hand-pick or a locked night can leave behind: the pack is still one
    // pack on the list, so the plan has to say what to do with the other half.
    [$split] = RawSplitPairing::pairs([
        onNight('2026-01-12', aBeefRecipe(1, 'Beef Bulgogi')),
        onNight('2026-01-14', aBeefRecipe(2, 'Chili')),
    ], aDate('2026-01-11'));

    expect($split->keepsRaw)->toBeFalse()
        ->and($split->noteFor(aDate('2026-01-12')))
        ->toBe('Ground beef: use half, then freeze the second half for Chili on Wed 14 Jan. Raw, it only keeps until Tue 13 Jan.')
        ->and($split->noteFor(aDate('2026-01-14')))
        ->toBe('Ground beef: the half frozen from Beef Bulgogi on Mon 12 Jan. Thaw it the night before.');
});

it('reads each pack’s own fridge life', function () {
    [$split] = RawSplitPairing::pairs([
        onNight('2026-01-12', aBeefRecipe(1, 'Beef Bulgogi', fridgeLifeDays: 3)),
        onNight('2026-01-14', aBeefRecipe(2, 'Chili', fridgeLifeDays: 3)),
    ], aDate('2026-01-11'));

    expect($split->keepsRaw)->toBeTrue();
});

it('counts the fridge life from the shopping day, not from the first meal', function () {
    // Wednesday's shop covers Thu 15 to Sun 18. Fri and Sat are a day apart, but
    // Saturday is three days after the shop, and the pack keeps two.
    [$split] = RawSplitPairing::pairs([
        onNight('2026-01-16', aBeefRecipe(1, 'Beef Bulgogi')),
        onNight('2026-01-17', aBeefRecipe(2, 'White Boy Tacos')),
    ], aDate('2026-01-14'));

    expect($split->keepsRaw)->toBeFalse();
});

it('pairs in night order, whatever order the nights come in', function () {
    [$split] = RawSplitPairing::pairs([
        onNight('2026-01-13', aBeefRecipe(2, 'White Boy Tacos')),
        onNight('2026-01-12', aBeefRecipe(1, 'Beef Bulgogi')),
    ], aDate('2026-01-11'));

    expect($split->first->recipe->name)->toBe('Beef Bulgogi')
        ->and($split->second->recipe->name)->toBe('White Boy Tacos');
});

it('splits a pack two ways only: a third dinner on the same pack is not paired', function () {
    $splits = RawSplitPairing::pairs([
        onNight('2026-01-12', aBeefRecipe(1, 'Beef Bulgogi')),
        onNight('2026-01-13', aBeefRecipe(2, 'White Boy Tacos')),
        onNight('2026-01-14', aBeefRecipe(3, 'Chili')),
    ], aDate('2026-01-11'));

    expect($splits)->toHaveCount(1)
        ->and($splits[0]->first->recipe->name)->toBe('Beef Bulgogi')
        ->and($splits[0]->second->recipe->name)->toBe('White Boy Tacos');
});

it('makes two pairs of four dinners on one pack', function () {
    $splits = RawSplitPairing::pairs([
        onNight('2026-01-15', aBeefRecipe(1, 'A')),
        onNight('2026-01-16', aBeefRecipe(2, 'B')),
        onNight('2026-01-17', aBeefRecipe(3, 'C')),
        onNight('2026-01-18', aBeefRecipe(4, 'D')),
    ], aDate('2026-01-14'));

    expect($splits)->toHaveCount(2)
        ->and([$splits[0]->first->recipe->name, $splits[0]->second->recipe->name])->toBe(['A', 'B'])
        ->and([$splits[1]->first->recipe->name, $splits[1]->second->recipe->name])->toBe(['C', 'D']);
});

it('does not pair dinners that share nothing', function () {
    $splits = RawSplitPairing::pairs([
        onNight('2026-01-12', aRecipe(1, name: 'Beef Bulgogi', packs: [aPack(1, 'Ground beef')])),
        onNight('2026-01-13', aRecipe(2, name: 'Fajitas', packs: [aPack(2, 'Chicken thighs')])),
        onNight('2026-01-14', aRecipe(3, name: 'Quick Pasta')),
    ], aDate('2026-01-11'));

    expect($splits)->toBe([]);
});

it('pairs each pack on its own when a dinner uses two', function () {
    $beef = aPack(1, 'Ground beef');
    $tortillas = aPack(2, 'Tortillas');

    $splits = RawSplitPairing::pairs([
        onNight('2026-01-12', aRecipe(1, name: 'Beef Bulgogi', packs: [$beef])),
        onNight('2026-01-13', aRecipe(2, name: 'White Boy Tacos', packs: [$beef, $tortillas])),
        onNight('2026-01-14', aRecipe(3, name: 'Quesadillas', packs: [$tortillas])),
    ], aDate('2026-01-11'));

    expect(array_map(fn (RawSplit $split) => $split->pack->name, $splits))->toBe(['Ground beef', 'Tortillas'])
        ->and($splits[0]->keepsRaw)->toBeTrue()
        // Tue to Wed, but Wednesday is three days after the shop.
        ->and($splits[1]->keepsRaw)->toBeFalse();
});

it('pairs a dinner the household put on two nights with itself', function () {
    // A hand-pick may repeat a meal (MM-19); two bulgogis are still one pack.
    $bulgogi = aBeefRecipe(1, 'Beef Bulgogi');

    [$split] = RawSplitPairing::pairs([
        onNight('2026-01-12', $bulgogi),
        onNight('2026-01-13', $bulgogi),
    ], aDate('2026-01-11'));

    expect($split->noteFor(aDate('2026-01-12')))
        ->toBe('Ground beef: use half, put the rest back raw for Beef Bulgogi on Tue 13 Jan.');
});

it('gathers every split note for a night, keyed by date', function () {
    $beef = aPack(1, 'Ground beef');
    $tortillas = aPack(2, 'Tortillas', fridgeLifeDays: 3);

    $notes = RawSplitPairing::notesByDate(RawSplitPairing::pairs([
        onNight('2026-01-12', aRecipe(1, name: 'Beef Bulgogi', packs: [$beef])),
        onNight('2026-01-13', aRecipe(2, name: 'White Boy Tacos', packs: [$beef, $tortillas])),
        onNight('2026-01-14', aRecipe(3, name: 'Quesadillas', packs: [$tortillas])),
    ], aDate('2026-01-11')));

    expect(array_keys($notes))->toBe(['2026-01-12', '2026-01-13', '2026-01-14'])
        ->and($notes['2026-01-13'])->toBe(
            'Ground beef: the raw half put back from Beef Bulgogi on Mon 12 Jan. '
            .'Tortillas: use half, put the rest back raw for Quesadillas on Wed 14 Jan.'
        );
});

it('labels a split line on the grocery list with the dinner and its day', function () {
    $splits = RawSplitPairing::pairs([
        onNight('2026-01-12', aBeefRecipe(1, 'Beef Bulgogi')),
        onNight('2026-01-13', aBeefRecipe(2, 'White Boy Tacos')),
    ], aDate('2026-01-11'));

    expect(RawSplitPairing::listLabel($splits, 'Ground beef', aDate('2026-01-12')))->toBe('Beef Bulgogi Mon')
        ->and(RawSplitPairing::listLabel($splits, '  ground BEEF ', aDate('2026-01-13')))->toBe('White Boy Tacos Tue')
        // Another ingredient of the same dinner is not the pack.
        ->and(RawSplitPairing::listLabel($splits, 'Soy sauce', aDate('2026-01-12')))->toBeNull()
        ->and(RawSplitPairing::listLabel($splits, 'Ground beef', aDate('2026-01-14')))->toBeNull();
});

it('marks the frozen half on the grocery list', function () {
    $splits = RawSplitPairing::pairs([
        onNight('2026-01-12', aBeefRecipe(1, 'Beef Bulgogi')),
        onNight('2026-01-14', aBeefRecipe(2, 'Chili')),
    ], aDate('2026-01-11'));

    expect(RawSplitPairing::listLabel($splits, 'Ground beef', aDate('2026-01-12')))->toBe('Beef Bulgogi Mon')
        ->and(RawSplitPairing::listLabel($splits, 'Ground beef', aDate('2026-01-14')))->toBe('Chili Wed from frozen');
});

it('says whether a candidate would split a pack inside the fridge life, past it, or not at all', function () {
    $planned = [onNight('2026-01-12', aBeefRecipe(1, 'Beef Bulgogi'))];
    $sunday = aDate('2026-01-11');

    expect(RawSplitPairing::fitOf($planned, onNight('2026-01-13', aBeefRecipe(2, 'Tacos')), $sunday))->toBe(SplitFit::KeepsRaw)
        ->and(RawSplitPairing::fitOf($planned, onNight('2026-01-14', aBeefRecipe(2, 'Tacos')), $sunday))->toBe(SplitFit::PastFridgeLife)
        ->and(RawSplitPairing::fitOf($planned, onNight('2026-01-13', aRecipe(3, name: 'Pasta')), $sunday))->toBe(SplitFit::Unpaired);
});

it('counts a candidate before a planned dinner as the first half', function () {
    // A re-roll of Monday, with Tuesday already holding the tacos.
    $planned = [onNight('2026-01-13', aBeefRecipe(2, 'White Boy Tacos'))];

    expect(RawSplitPairing::fitOf($planned, onNight('2026-01-12', aBeefRecipe(1, 'Beef Bulgogi')), aDate('2026-01-11')))
        ->toBe(SplitFit::KeepsRaw);
});

it('does not count a candidate that would be a third dinner on a pack already split', function () {
    $planned = [
        onNight('2026-01-12', aBeefRecipe(1, 'Beef Bulgogi')),
        onNight('2026-01-13', aBeefRecipe(2, 'White Boy Tacos')),
    ];

    expect(RawSplitPairing::fitOf($planned, onNight('2026-01-14', aBeefRecipe(3, 'Chili')), aDate('2026-01-11')))
        ->toBe(SplitFit::Unpaired);
});

it('counts a candidate past the fridge life on one pack as past it, whatever the other pack says', function () {
    $beef = aPack(1, 'Ground beef', fridgeLifeDays: 3);
    $tortillas = aPack(2, 'Tortillas', fridgeLifeDays: 2);
    $planned = [onNight('2026-01-12', aRecipe(1, name: 'Burritos', packs: [$beef, $tortillas]))];

    expect(RawSplitPairing::fitOf(
        $planned,
        onNight('2026-01-14', aRecipe(2, name: 'Tacos', packs: [$beef, $tortillas])),
        aDate('2026-01-11'),
    ))->toBe(SplitFit::PastFridgeLife);
});
