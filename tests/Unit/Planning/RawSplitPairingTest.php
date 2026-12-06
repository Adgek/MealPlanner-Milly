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

/*
 * MM-27, from the MM-11 review: when the first dinner of a pair is itself past the
 * fridge life (only a hand-pick or a lock can do that), neither half keeps raw until
 * its night, so the whole pack is frozen in halves on the shopping day.
 *
 * Wednesday's shop covers Thu 15 to Sun 18, and this pack keeps one day: Thursday is
 * the last night its raw beef is good.
 */

/**
 * @return RawSplit Beef Bulgogi on Friday and White Boy Tacos on Saturday, a
 *                  one-day pack bought on Wednesday
 */
function aPairPastTheFridgeLifeFromTheStart(): RawSplit
{
    [$split] = RawSplitPairing::pairs([
        onNight('2026-01-16', aBeefRecipe(1, 'Beef Bulgogi', fridgeLifeDays: 1)),
        onNight('2026-01-17', aBeefRecipe(2, 'White Boy Tacos', fridgeLifeDays: 1)),
    ], aDate('2026-01-14'));

    return $split;
}

it('says to freeze the pack on the shopping day when even the first dinner is past the fridge life', function () {
    $split = aPairPastTheFridgeLifeFromTheStart();

    expect($split->keepsRaw)->toBeFalse()
        ->and($split->firstKeepsRaw)->toBeFalse()
        ->and($split->noteFor(aDate('2026-01-16')))->toBe(
            'Ground beef: raw, it only keeps until Thu 15 Jan, so freeze it in two halves on the shopping day, '
            .'Wed 14 Jan, one for this dinner and one for White Boy Tacos on Sat 17 Jan. Thaw this half the night before.'
        )
        ->and($split->noteFor(aDate('2026-01-17')))->toBe(
            'Ground beef: half of the pack frozen on the shopping day, Wed 14 Jan (the other half is for Beef Bulgogi on Fri 16 Jan). '
            .'Thaw it the night before.'
        );
});

it('marks both halves as from frozen on the list when the first dinner is past the fridge life too', function () {
    $split = aPairPastTheFridgeLifeFromTheStart();

    expect($split->listLabelFor(aDate('2026-01-16')))->toBe('Beef Bulgogi Fri from frozen')
        ->and($split->listLabelFor(aDate('2026-01-17')))->toBe('White Boy Tacos Sat from frozen');
});

it('says which halves have to come out of the freezer: none, the second, or both', function () {
    [$keeps] = RawSplitPairing::pairs([
        onNight('2026-01-12', aBeefRecipe(1, 'Beef Bulgogi')),
        onNight('2026-01-13', aBeefRecipe(2, 'White Boy Tacos')),
    ], aDate('2026-01-11'));
    [$second] = RawSplitPairing::pairs([
        onNight('2026-01-12', aBeefRecipe(1, 'Beef Bulgogi')),
        onNight('2026-01-14', aBeefRecipe(2, 'Chili')),
    ], aDate('2026-01-11'));

    $names = fn (RawSplit $split) => array_map(fn ($half) => $half->recipe->name, $split->halvesToThaw());

    expect($names($keeps))->toBe([])
        ->and($names($second))->toBe(['Chili'])
        ->and($names(aPairPastTheFridgeLifeFromTheStart()))->toBe(['Beef Bulgogi', 'White Boy Tacos']);
});

it('leaves the first night on the fridge-life day keeping raw', function () {
    // Thursday is day one of a one-day pack: still good.
    [$split] = RawSplitPairing::pairs([
        onNight('2026-01-15', aBeefRecipe(1, 'Beef Bulgogi', fridgeLifeDays: 1)),
        onNight('2026-01-17', aBeefRecipe(2, 'White Boy Tacos', fridgeLifeDays: 1)),
    ], aDate('2026-01-14'));

    expect($split->firstKeepsRaw)->toBeTrue()
        ->and($split->noteFor(aDate('2026-01-15')))
        ->toBe('Ground beef: use half, then freeze the second half for White Boy Tacos on Sat 17 Jan. Raw, it only keeps until Thu 15 Jan.');
});

/*
 * MM-27 review, B1: when the first dinner is on the raw pack's last good day and the
 * second is the very next night, the frozen half would have to go into the freezer
 * after the first dinner and come out again at the same moment. So it is frozen on
 * the shopping day instead, and thawed the evening before its night, as ever.
 *
 * Sunday's shop, a two-day pack: Tuesday is its last good day.
 */

/**
 * @return RawSplit Beef Bulgogi on Tuesday, White Boy Tacos on Wednesday
 */
function aPairOnTheLastRawDayAndTheNextNight(?string $today = null): RawSplit
{
    [$split] = RawSplitPairing::pairs([
        onNight('2026-01-13', aBeefRecipe(1, 'Beef Bulgogi')),
        onNight('2026-01-14', aBeefRecipe(2, 'White Boy Tacos')),
    ], aDate('2026-01-11'), $today === null ? null : aDate($today));

    return $split;
}

it('freezes the half on the shopping day when the second dinner is the night after the last raw day', function () {
    $split = aPairOnTheLastRawDayAndTheNextNight();

    expect($split->keepsRaw)->toBeFalse()
        ->and($split->firstKeepsRaw)->toBeTrue()
        ->and($split->frozenAtTheShop)->toBeTrue()
        ->and($split->noteFor(aDate('2026-01-13')))->toBe(
            'Ground beef: freeze half on the shopping day, Sun 11 Jan, for White Boy Tacos on Wed 14 Jan, and use the rest. Raw, it only keeps until Tue 13 Jan.'
        )
        ->and($split->noteFor(aDate('2026-01-14')))->toBe(
            'Ground beef: half of the pack frozen on the shopping day, Sun 11 Jan (the other half is for Beef Bulgogi on Tue 13 Jan). Thaw it the night before.'
        )
        ->and($split->listLabelFor(aDate('2026-01-13')))->toBe('Beef Bulgogi Tue')
        ->and($split->listLabelFor(aDate('2026-01-14')))->toBe('White Boy Tacos Wed from frozen')
        ->and(array_map(fn ($half) => $half->recipe->name, $split->halvesToThaw()))->toBe(['White Boy Tacos']);
});

it('still freezes after the first dinner when there is a night between the two', function () {
    [$split] = RawSplitPairing::pairs([
        onNight('2026-01-12', aBeefRecipe(1, 'Beef Bulgogi')),
        onNight('2026-01-14', aBeefRecipe(2, 'Chili')),
    ], aDate('2026-01-11'));

    expect($split->frozenAtTheShop)->toBeFalse()
        ->and($split->noteFor(aDate('2026-01-12')))->toStartWith('Ground beef: use half, then freeze the second half');
});

it('says "today" rather than a shopping day already gone by', function () {
    // A hand-pick or a lock made on Monday, after Sunday's shop: Sunday cannot be the
    // day to freeze it any more.
    $split = aPairOnTheLastRawDayAndTheNextNight(today: '2026-01-12');

    expect($split->noteFor(aDate('2026-01-13')))->toBe(
        'Ground beef: freeze half today, for White Boy Tacos on Wed 14 Jan, and use the rest. Raw, it only keeps until Tue 13 Jan.'
    )
        ->and($split->noteFor(aDate('2026-01-14')))->toBe(
            'Ground beef: half of the pack, frozen straight away (the other half is for Beef Bulgogi on Tue 13 Jan). Thaw it the night before.'
        )
        // On the shopping day itself, the shopping day is still the day.
        ->and(aPairOnTheLastRawDayAndTheNextNight(today: '2026-01-11')->noteFor(aDate('2026-01-13')))
        ->toContain('on the shopping day, Sun 11 Jan');

    [$both] = RawSplitPairing::pairs([
        onNight('2026-01-16', aBeefRecipe(1, 'Beef Bulgogi', fridgeLifeDays: 1)),
        onNight('2026-01-17', aBeefRecipe(2, 'White Boy Tacos', fridgeLifeDays: 1)),
    ], aDate('2026-01-14'), aDate('2026-01-15'));

    expect($both->noteFor(aDate('2026-01-16')))->toBe(
        'Ground beef: raw, it only keeps until Thu 15 Jan, so freeze it in two halves today, '
        .'one for this dinner and one for White Boy Tacos on Sat 17 Jan. Thaw this half the night before.'
    );
});
