<?php

use App\Dashboard\NightLook;
use App\Enums\CookAssignment;
use App\Enums\EffortTier;
use App\Enums\NightSelection;
use App\View\Meaning;

/*
 * How a night looks on the kitchen dashboard (MM-36): the photo or the icon in the
 * dish's place, the cook's colour and the time's icon. Unit tests, no framework.
 */

it('shows a recipe\'s photo, and the dinner icon when it has none', function () {
    $photo = NightLook::of(NightSelection::Recipe, CookAssignment::Me, EffortTier::Workhorse30, '/photos/a-large.jpg', '/photos/a-small.jpg');
    $none = NightLook::of(NightSelection::Recipe, CookAssignment::Me, EffortTier::Workhorse30);

    expect([$photo->isRecipe, $photo->photo, $photo->thumbnail])->toBe([true, '/photos/a-large.jpg', '/photos/a-small.jpg'])
        ->and([$none->isRecipe, $none->photo, $none->tone, $none->icon])->toBe([true, null, Meaning::Dinner, 'silverware-fork-knife']);
});

it('gives every other kind of night its own icon in the dish\'s place, never a photo', function (NightSelection $selection, Meaning $tone, string $icon) {
    $look = NightLook::of($selection, CookAssignment::Together, EffortTier::Workhorse30, '/photos/stray.jpg', '/photos/stray.jpg');

    expect([$look->isRecipe, $look->photo, $look->thumbnail, $look->tone, $look->icon])->toBe([false, null, null, $tone, $icon]);
})->with([
    'a freezer meal' => [NightSelection::FreezerItem, Meaning::Thaw, 'snowflake'],
    'a night off' => [NightSelection::NightOff, Meaning::Plain, 'silverware-clean'],
    'nothing fits' => [NightSelection::NothingFits, Meaning::Warn, 'alert-circle-outline'],
]);

it('marks a night with no row as not planned yet', function () {
    $look = NightLook::notPlanned();

    expect([$look->isRecipe, $look->tone, $look->icon])->toBe([false, Meaning::Plain, 'calendar-blank-outline']);
});

it('colours the cook by their role, whatever Settings calls them', function (CookAssignment $cook, Meaning $tone) {
    expect(NightLook::of(NightSelection::Recipe, $cook, EffortTier::Workhorse30)->cook)->toBe($tone);
})->with([
    [CookAssignment::Me, Meaning::Me],
    [CookAssignment::Partner, Meaning::Partner],
    [CookAssignment::Together, Meaning::Together],
    [CookAssignment::Nobody, Meaning::Plain],
]);

it('gives the time its icon: the bolt for 15-min chaos, the timer in dinner for a project', function (?EffortTier $time, ?string $icon, Meaning $tone) {
    $look = NightLook::of(NightSelection::Recipe, CookAssignment::Me, $time);

    expect([$look->timeIcon, $look->timeTone])->toBe([$icon, $tone]);
})->with([
    [EffortTier::Chaos15, 'lightning-bolt', Meaning::Plain],
    [EffortTier::Workhorse30, 'timer-outline', Meaning::Plain],
    [EffortTier::Project60, 'timer-outline', Meaning::Dinner],
    'nobody cooking' => [null, null, Meaning::Plain],
]);
