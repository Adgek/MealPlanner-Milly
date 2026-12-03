<?php

use App\Planning\HandPick;

/*
 * What a hand-pick may not do, and how each refusal reads (MM-19).
 *
 * Plain values only: the planner reads the rows, this class decides and words the
 * answer, so every sentence is pinned here without a database (AGENTS.md).
 */

it('lets a recipe go on any night, whatever it is, when it is in the vault', function () {
    // A hand-pick outranks the picking rules, so no portion count and no cook or
    // time is asked for: a recipe with no freezer box behind it is only refused
    // when the household has taken it out.
    expect(HandPick::refusal(
        meal: 'Chili',
        isFreezer: false,
        night: 'Mon 12 Jan',
        isRetired: false,
        portionsLeft: null,
    ))->toBeNull();
});

it('lets a freezer meal go on a night when a portion is in the box', function () {
    expect(HandPick::refusal(
        meal: 'Frozen minestrone',
        isFreezer: true,
        night: 'Mon 12 Jan',
        isRetired: false,
        portionsLeft: 1,
    ))->toBeNull();
});

it('refuses a freezer meal with no portion left, naming the meal, the night and why', function () {
    $refusal = HandPick::refusal(
        meal: 'Frozen minestrone',
        isFreezer: true,
        night: 'Tue 13 Jan',
        isRetired: false,
        portionsLeft: 0,
    );

    expect($refusal)
        ->toBe("There are no portions of Frozen minestrone left in the freezer, so it can't go on Tue 13 Jan.");
});

it('refuses a meal the household has taken out of the vault, and says which list it came off', function (bool $isFreezer, string $list) {
    $refusal = HandPick::refusal(
        meal: 'Quick Pasta',
        isFreezer: $isFreezer,
        night: 'Wed 14 Jan',
        isRetired: true,
        portionsLeft: $isFreezer ? 2 : null,
    );

    expect($refusal)
        ->toBe("Quick Pasta is out of {$list}, so it can't go on Wed 14 Jan. Bring it back to choose it.");
})->with([
    'a recipe' => [false, 'the vault'],
    'a freezer meal' => [true, 'the stash'],
]);

it('says the retirement before the portions, because a retired meal is not a question of the box', function () {
    // A retired freezer meal with nothing left has one reason the household can
    // act on, and it is the retirement.
    expect(HandPick::refusal(
        meal: 'Frozen minestrone',
        isFreezer: true,
        night: 'Mon 12 Jan',
        isRetired: true,
        portionsLeft: 0,
    ))->toContain('out of the stash');
});

it('reads the nights a meal already sits on in plain words, for the choice list', function () {
    expect(HandPick::alreadyOn([]))->toBeNull()
        ->and(HandPick::alreadyOn(['Tue 13 Jan']))->toBe('already on Tue 13 Jan')
        ->and(HandPick::alreadyOn(['Mon 12 Jan', 'Tue 13 Jan']))->toBe('already on Mon 12 Jan and Tue 13 Jan')
        ->and(HandPick::alreadyOn(['Mon 12 Jan', 'Tue 13 Jan', 'Thu 15 Jan']))
        ->toBe('already on Mon 12 Jan, Tue 13 Jan and Thu 15 Jan');
});

it('counts the portion a night already holds as its own, so its own last portion is not refused', function () {
    // The night is holding the box's last portion. Choosing the same meal again
    // gives that portion back first, so it is available to this night.
    expect(HandPick::refusal(
        meal: 'Frozen minestrone',
        isFreezer: true,
        night: 'Mon 12 Jan',
        isRetired: false,
        portionsLeft: 0,
        heldByThisNight: true,
    ))->toBeNull();
});

it('still refuses an empty box for a night that holds nothing from it', function () {
    expect(HandPick::refusal(
        meal: 'Frozen minestrone',
        isFreezer: true,
        night: 'Mon 12 Jan',
        isRetired: false,
        portionsLeft: 0,
        heldByThisNight: false,
    ))->toBe("There are no portions of Frozen minestrone left in the freezer, so it can't go on Mon 12 Jan.");
});

it('reads the portions a night can use, with the one it holds counted in', function () {
    expect(HandPick::portionsAvailable(portionsLeft: 0, heldByThisNight: true))->toBe(1)
        ->and(HandPick::portionsAvailable(portionsLeft: 2, heldByThisNight: true))->toBe(3)
        ->and(HandPick::portionsAvailable(portionsLeft: 0, heldByThisNight: false))->toBe(0);
});
