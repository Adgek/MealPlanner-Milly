<?php

use App\Review\NightCard;
use App\View\Meaning;

/*
 * What one night of the plan page offers, and what it says.
 *
 * The rules are here rather than in the view because the view cannot be asked a
 * question: a page that offered a re-roll on a night that has gone by would
 * render perfectly and then be refused by the planner (MM-6), and a retired
 * dinner shown as a normal one would be read as a normal one. No database and no
 * framework (AGENTS.md).
 */

function aCard(
    bool $hasPassed = false,
    bool $isLocked = false,
    bool $overridesSchedule = false,
    bool $nothingFits = false,
    ?string $retiredFrom = null,
    string $dinner = 'Chili',
): NightCard {
    return new NightCard(
        id: 7,
        date: 'Mon 12 Jan',
        cook: 'Milly',
        timeAvailable: '30-min workhorse',
        dinner: $dinner,
        hasPassed: $hasPassed,
        isLocked: $isLocked,
        overridesSchedule: $overridesSchedule,
        nothingFits: $nothingFits,
        retiredFrom: $retiredFrom,
    );
}

it('offers every change on a night that has not happened yet', function () {
    $card = aCard();

    expect($card->isReadOnly())->toBeFalse()
        ->and($card->canReroll())->toBeTrue()
        ->and($card->canChoose())->toBeTrue()
        ->and($card->canLock())->toBeTrue()
        ->and($card->canUnlock())->toBeFalse()
        ->and($card->canOverride())->toBeTrue()
        ->and($card->canChange())->toBeTrue();
});

it('offers nothing at all on a night that has gone by', function () {
    // The planner refuses a re-roll or a hand-pick on a past night, and this page
    // refuses the rest: the night is the record of what was cooked.
    $card = aCard(hasPassed: true);

    expect($card->isReadOnly())->toBeTrue()
        ->and($card->canReroll())->toBeFalse()
        ->and($card->canChoose())->toBeFalse()
        ->and($card->canLock())->toBeFalse()
        ->and($card->canUnlock())->toBeFalse()
        ->and($card->canOverride())->toBeFalse()
        ->and($card->canChange())->toBeFalse()
        ->and($card->canGoBackToTheWeek())->toBeFalse();
});

it('offers nothing on a past night even when it was locked and overridden', function () {
    $card = aCard(hasPassed: true, isLocked: true, overridesSchedule: true);

    expect($card->canUnlock())->toBeFalse()
        ->and($card->canGoBackToTheWeek())->toBeFalse()
        ->and($card->badges())->toContain('Cooked');
});

it('swaps the lock for an unlock, and keeps the hand-pick', function () {
    // A lock is the household's answer, so a re-roll is refused until it is
    // undone — but choosing a dinner by hand is them answering again.
    $card = aCard(isLocked: true);

    expect($card->canReroll())->toBeFalse()
        ->and($card->canLock())->toBeFalse()
        ->and($card->canUnlock())->toBeTrue()
        ->and($card->canChoose())->toBeTrue()
        ->and($card->canOverride())->toBeTrue();
});

it('only offers the normal week back to a night that left it', function () {
    expect(aCard()->canGoBackToTheWeek())->toBeFalse()
        ->and(aCard(overridesSchedule: true)->canGoBackToTheWeek())->toBeTrue();
});

it('says what makes a night unlike the others', function () {
    expect(aCard()->badges())->toBe([])
        ->and(aCard(isLocked: true, overridesSchedule: true)->badges())
        ->toBe(['Locked', 'Just this date']);
});

it('says a retired dinner is out of the vault, and what is keeping it there', function () {
    $card = aCard(isLocked: true, retiredFrom: NightCard::VAULT);

    expect($card->badges())->toContain('Out of the vault')
        ->and($card->retirementNote())
        ->toContain('Out of the vault')
        ->toContain('unlock it');
});

it('tells a retired dinner nothing is holding to re-roll the night', function () {
    expect(aCard(retiredFrom: NightCard::STASH)->retirementNote())
        ->toContain('Out of the stash')
        ->toContain('Re-roll the night');
});

it('reads a retired dinner on a past night as the record of having cooked it', function () {
    expect(aCard(hasPassed: true, retiredFrom: NightCard::VAULT)->retirementNote())
        ->toContain('record of having cooked it');
});

it('says nothing about retirement for a dinner still in the vault', function () {
    expect(aCard()->retirementNote())->toBeNull()
        ->and(aCard()->badges())->not->toContain('Out of the vault');
});

it('gives a night nothing fitted something to do about it', function () {
    expect(aCard(nothingFits: true)->deadEndAdvice())->toContain('put a dinner on by hand')
        ->and(aCard()->deadEndAdvice())->toBeNull();
});

it('puts the time the picker allowed beside the cook', function () {
    // MM-20: the card used to show the week's time — "Milly · 60-min+ project"
    // over a freezer meal on her solo night, a time the picker never allowed.
    $card = new NightCard(
        id: 7,
        date: 'Sat 17 Jan',
        cook: 'Milly',
        timeAvailable: '15-min chaos (capped from 60-min+ project)',
        dinner: 'Frozen minestrone (from the freezer)',
    );

    expect($card->cookAndTime())->toBe('Milly · 15-min chaos (capped from 60-min+ project)');
});

it('gives a night nobody cooks no time', function () {
    $card = new NightCard(
        id: 7,
        date: 'Sun 18 Jan',
        cook: 'Nobody',
        timeAvailable: null,
        dinner: 'Nobody cooking — Out for dinner',
        overrideNote: 'Out for dinner',
        overridesSchedule: true,
        isNightOff: true,
    );

    expect($card->cookAndTime())->toBe('Nobody');
});

it('shows the planner’s note and the household’s reason as two things', function () {
    // MM-20: the command let an override note hide "Kept Quick pasta: nothing
    // else fits." The card keeps them apart, and labels whose words are whose.
    $card = new NightCard(
        id: 7,
        date: 'Fri 16 Jan',
        cook: 'Milly',
        timeAvailable: '15-min chaos',
        dinner: 'Quick pasta',
        explanation: 'Kept Quick pasta: nothing else fits.',
        overrideNote: 'Adrian at football',
        overridesSchedule: true,
    );

    expect($card->explanation)->toBe('Kept Quick pasta: nothing else fits.')
        ->and($card->householdNote())->toBe('Just this date: Adrian at football');
});

it('does not repeat the reason for a night off, which the dinner line already says', function () {
    $card = new NightCard(
        id: 7,
        date: 'Sun 18 Jan',
        cook: 'Nobody',
        timeAvailable: null,
        dinner: 'Nobody cooking — Out for dinner',
        overrideNote: 'Out for dinner',
        overridesSchedule: true,
        isNightOff: true,
    );

    expect($card->householdNote())->toBeNull();
});

/*
 * The look of a night on /plan (MM-37): the colours and icons come from the card,
 * so the page cannot drift from docs/design.md's table.
 */

it('colours the cook by role and the time by how much cooking it is', function () {
    $card = fn (string $cook, ?string $tier) => new NightCard(
        id: 1, date: 'Mon 12 Jan', cook: 'Milly', timeAvailable: $tier === null ? null : 'x', dinner: 'Chili',
        cookChoice: $cook, timeTier: $tier,
    );

    expect($card('me', '30_min_workhorse')->cookTone())->toBe(Meaning::Me)
        ->and($card('partner', '30_min_workhorse')->cookTone())->toBe(Meaning::Partner)
        ->and($card('together', '30_min_workhorse')->cookIcon())->toBe('account-multiple')
        ->and($card('me', '30_min_workhorse')->cookIcon())->toBe('account')
        ->and($card('nobody', null)->cookTone())->toBe(Meaning::Plain)
        ->and($card('nobody', null)->cookIcon())->toBe('account-off-outline')
        ->and($card('me', '60_min_project')->timeTone())->toBe(Meaning::Dinner)
        ->and($card('me', '30_min_workhorse')->timeTone())->toBe(Meaning::Plain)
        ->and($card('me', '15_min_chaos')->timeIcon())->toBe('lightning-bolt')
        ->and($card('me', '60_min_project')->timeIcon())->toBe('timer-outline');
});

it('puts a tinted icon in the photo’s place that says what kind of night it is', function () {
    $card = fn (array $flags) => new NightCard(...['id' => 1, 'date' => 'Mon 12 Jan', 'cook' => 'Milly', 'timeAvailable' => null, 'dinner' => 'x', ...$flags]);

    expect($card([])->dishTone())->toBe(Meaning::Dinner)
        ->and($card(['isFreezerMeal' => true])->dishTone())->toBe(Meaning::Thaw)
        ->and($card(['isFreezerMeal' => true])->dishIcon())->toBe('snowflake')
        ->and($card(['isNightOff' => true])->dishTone())->toBe(Meaning::Plain)
        ->and($card(['nothingFits' => true])->dishTone())->toBe(Meaning::Warn);
});

it('gives each of the short words its meaning, in the same order as the badges', function () {
    $card = aCard(isLocked: true, overridesSchedule: true, retiredFrom: NightCard::VAULT);

    expect(array_column($card->chips(), 'label'))->toBe($card->badges())
        ->toBe(['Locked', 'Just this date', 'Out of the vault'])
        ->and(array_column($card->chips(), 'tone'))->toBe([Meaning::Done, Meaning::Plain, Meaning::Prep])
        ->and(array_column(aCard(hasPassed: true)->chips(), 'icon'))->toBe(['check']);
});
