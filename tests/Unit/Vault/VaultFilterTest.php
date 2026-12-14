<?php

use App\Enums\CookableBy;
use App\Enums\EffortTier;
use App\Vault\VaultFilter;

/*
 * The search and the filter chips on /recipes (MM-38). Only what the page shows,
 * but "who can cook it" has a rule in it (both means either of us) that is easy to
 * get backwards, so each chip is pinned on its own.
 */

it('shows everything when nothing is typed or chosen', function () {
    $filter = new VaultFilter;

    expect($filter->isActive())->toBeFalse()
        ->and($filter->matches('Chili', CookableBy::Me, EffortTier::Project60))->toBeTrue()
        ->and($filter->matches('Pupusas', CookableBy::Partner, EffortTier::Chaos15))->toBeTrue();
});

it('finds a recipe by any part of its name, in any case and without the accents', function () {
    expect((new VaultFilter('BULG'))->matches('Beef Bulgogi', CookableBy::Both, EffortTier::Workhorse30))->toBeTrue()
        ->and((new VaultFilter('jalapeno'))->matches('Jalapeño poppers', CookableBy::Both, EffortTier::Chaos15))->toBeTrue()
        ->and((new VaultFilter('taco'))->matches('Beef Bulgogi', CookableBy::Both, EffortTier::Workhorse30))->toBeFalse();
});

it('needs every word typed, in any order', function () {
    $filter = new VaultFilter('  tacos   white ');

    expect($filter->words())->toBe(['tacos', 'white'])
        ->and($filter->matches('White Boy Tacos', CookableBy::Both, EffortTier::Workhorse30))->toBeTrue()
        ->and($filter->matches('Fish tacos', CookableBy::Both, EffortTier::Workhorse30))->toBeFalse();
});

it('finds a recipe by the bulk pack it splits', function () {
    expect((new VaultFilter('ground beef'))->matches('Bulgogi', CookableBy::Both, EffortTier::Workhorse30, ['Ground beef']))->toBeTrue()
        ->and((new VaultFilter('ground beef'))->matches('Bulgogi', CookableBy::Both, EffortTier::Workhorse30))->toBeFalse();
});

it('reads a blank search as no search', function () {
    expect((new VaultFilter("   \t "))->isActive())->toBeFalse()
        ->and((new VaultFilter('   '))->matches('Chili', CookableBy::Me, EffortTier::Project60))->toBeTrue();
});

it('keeps what a cook can make: their own recipes and the ones either of us can', function () {
    $partner = new VaultFilter(cook: CookableBy::Partner);

    expect($partner->matches('Pupusas', CookableBy::Partner, EffortTier::Chaos15))->toBeTrue()
        ->and($partner->matches('Tacos', CookableBy::Both, EffortTier::Workhorse30))->toBeTrue()
        ->and($partner->matches('Chili', CookableBy::Me, EffortTier::Project60))->toBeFalse();

    $me = new VaultFilter(cook: CookableBy::Me);

    expect($me->matches('Chili', CookableBy::Me, EffortTier::Project60))->toBeTrue()
        ->and($me->matches('Tacos', CookableBy::Both, EffortTier::Workhorse30))->toBeTrue()
        ->and($me->matches('Pupusas', CookableBy::Partner, EffortTier::Chaos15))->toBeFalse();
});

it('keeps only the 15-minute recipes on the 15 min chip', function () {
    $quick = new VaultFilter(quick: true);

    expect($quick->matches('Quick Pasta', CookableBy::Both, EffortTier::Chaos15))->toBeTrue()
        ->and($quick->matches('Tacos', CookableBy::Both, EffortTier::Workhorse30))->toBeFalse()
        ->and($quick->matches('Chili', CookableBy::Me, EffortTier::Project60))->toBeFalse();
});

it('keeps only a recipe that splits a bulk pack on that chip', function () {
    $splits = new VaultFilter(splits: true);

    expect($splits->matches('Bulgogi', CookableBy::Both, EffortTier::Workhorse30, ['Ground beef']))->toBeTrue()
        ->and($splits->matches('Chili', CookableBy::Me, EffortTier::Project60, []))->toBeFalse();
});

it('narrows by every chip at once', function () {
    // What she can make on a chaos night.
    $filter = new VaultFilter(cook: CookableBy::Partner, quick: true);

    expect($filter->isActive())->toBeTrue()
        ->and($filter->matches('Pupusas', CookableBy::Partner, EffortTier::Chaos15))->toBeTrue()
        ->and($filter->matches('Quick Pasta', CookableBy::Both, EffortTier::Chaos15))->toBeTrue()
        ->and($filter->matches('Tacos', CookableBy::Both, EffortTier::Workhorse30))->toBeFalse()
        ->and($filter->matches('Egg fried rice', CookableBy::Me, EffortTier::Chaos15))->toBeFalse();
});

it('reads what the address says, and ignores a cook it does not know', function () {
    expect(VaultFilter::from('chili', 'partner', true, false))
        ->search->toBe('chili')
        ->cook->toBe(CookableBy::Partner)
        ->quick->toBeTrue()
        ->splits->toBeFalse();

    // "Both" is not a chip, and a typed-in cook is nobody.
    expect(VaultFilter::from(null, 'both', false, false)->cook)->toBeNull()
        ->and(VaultFilter::from('', 'grandma', false, false)->cook)->toBeNull()
        ->and(VaultFilter::from('', 'grandma', false, false)->isActive())->toBeFalse();
});
