<?php

use App\Enums\CookableBy;
use App\Enums\CookAssignment;
use App\Enums\Healthiness;
use App\View\Meaning;

/*
 * What each colour means, and its icon (docs/design.md, MM-34). The redesign rests
 * on one colour per kind of thing, everywhere, so the table is pinned here: a
 * meaning that quietly changed colour would make the dashboard and the phone
 * disagree about what blue means.
 */

it('gives each kind of thing the icon from the design', function () {
    expect(Meaning::Dinner->icon())->toBe('silverware-fork-knife')
        ->and(Meaning::Shop->icon())->toBe('cart')
        ->and(Meaning::Prep->icon())->toBe('knife')
        ->and(Meaning::Thaw->icon())->toBe('snowflake-melt')
        ->and(Meaning::Kids->icon())->toBe('human-child')
        ->and(Meaning::Done->icon())->toBe('check')
        ->and(Meaning::Me->icon())->toBe('account')
        ->and(Meaning::Partner->icon())->toBe('account')
        ->and(Meaning::Together->icon())->toBe('account-multiple');
});

it('gives each health rating its own icon, not rated included', function () {
    expect(Meaning::healthIcon(Healthiness::Healthy))->toBe('leaf')
        ->and(Meaning::healthIcon(Healthiness::Medium))->toBe('scale-balance')
        ->and(Meaning::healthIcon(Healthiness::Unhealthy))->toBe('hamburger')
        ->and(Meaning::healthIcon(null))->toBe('help-circle-outline');
});

it('uses the theme’s own colour names, never a palette colour', function (Meaning $meaning) {
    foreach ([$meaning->text(), $meaning->tint(), $meaning->solid(), $meaning->border(), $meaning->onTint(), $meaning->words()] as $classes) {
        expect($classes)->not->toMatch('/\b(stone|red|amber|emerald|green|blue|orange|cyan|yellow|indigo|pink|teal|gray|slate)-\d/');
    }
})->with(Meaning::cases());

it('tints at 15% with the icon at full strength', function () {
    expect(Meaning::Prep->tint())->toBe('bg-prep/15')
        ->and(Meaning::Prep->text())->toBe('text-prep')
        ->and(Meaning::Shop->tint())->toBe('bg-shop/15')
        ->and(Meaning::Shop->text())->toBe('text-shop');
});

it('writes in ink on every tint, so the words can be read', function (Meaning $meaning) {
    // No meaning colour reaches 4.5:1 as text on its own 15% tint (MM-34 review).
    expect($meaning->onTint())->toBe('text-ink dark:text-night-ink');
})->with(Meaning::cases());

it('writes only links, errors and "done" in colour, through the word tokens', function () {
    // The meaning colours themselves fall under 4.5:1 as words on white.
    expect(Meaning::Primary->words())->toBe('text-primary-deep dark:text-night-primary')
        ->and(Meaning::Warn->words())->toBe('text-warn-deep dark:text-night-warn')
        ->and(Meaning::Done->words())->toBe('text-done-deep dark:text-night-done');

    foreach ([Meaning::Dinner, Meaning::Shop, Meaning::Prep, Meaning::Thaw, Meaning::Kids, Meaning::Me, Meaning::Partner, Meaning::Together] as $meaning) {
        expect($meaning->words())->toBe('text-ink dark:text-night-ink');
    }
});

it('colours a cook by the role, and a night off by nothing', function () {
    expect(Meaning::forCook(CookAssignment::Me))->toBe(Meaning::Me)
        ->and(Meaning::forCook(CookAssignment::Partner))->toBe(Meaning::Partner)
        ->and(Meaning::forCook(CookAssignment::Together))->toBe(Meaning::Together)
        ->and(Meaning::forCook(CookAssignment::Nobody))->toBe(Meaning::Plain);
});

it('colours who can cook a recipe like the night’s cook, and both as together', function () {
    expect(Meaning::forCookableBy(CookableBy::Me))->toBe(Meaning::Me)
        ->and(Meaning::forCookableBy(CookableBy::Partner))->toBe(Meaning::Partner)
        ->and(Meaning::forCookableBy(CookableBy::Both))->toBe(Meaning::Together);
});

it('reads a component’s tone, and shows a typo as plain grey rather than failing', function () {
    expect(Meaning::of('thaw'))->toBe(Meaning::Thaw)
        ->and(Meaning::of(Meaning::Warn))->toBe(Meaning::Warn)
        ->and(Meaning::of('basil'))->toBe(Meaning::Plain)
        ->and(Meaning::of(null))->toBe(Meaning::Plain);
});
