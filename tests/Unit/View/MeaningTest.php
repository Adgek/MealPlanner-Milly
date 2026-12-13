<?php

use App\Enums\CookAssignment;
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

it('uses the theme’s own colour names, never a palette colour', function (Meaning $meaning) {
    foreach ([$meaning->text(), $meaning->tint(), $meaning->solid(), $meaning->border(), $meaning->onTint()] as $classes) {
        expect($classes)->not->toMatch('/\b(stone|red|amber|emerald|green|blue|orange|cyan|yellow|indigo|pink|teal|gray|slate)-\d/');
    }
})->with(Meaning::cases());

it('tints at 15% with the icon at full strength', function () {
    expect(Meaning::Prep->tint())->toBe('bg-prep/15')
        ->and(Meaning::Prep->text())->toBe('text-prep')
        ->and(Meaning::Shop->tint())->toBe('bg-shop/15')
        ->and(Meaning::Shop->text())->toBe('text-shop');
});

it('keeps words on the light tints in ink, so they can be read', function () {
    // Orange, cyan and yellow words on their own tint are too faint to read.
    expect(Meaning::Prep->onTint())->toBe('text-ink dark:text-night-ink')
        ->and(Meaning::Thaw->onTint())->toBe('text-ink dark:text-night-ink')
        ->and(Meaning::Kids->onTint())->toBe('text-ink dark:text-night-ink')
        ->and(Meaning::Me->onTint())->toBe('text-me');
});

it('colours a cook by the role, and a night off by nothing', function () {
    expect(Meaning::forCook(CookAssignment::Me))->toBe(Meaning::Me)
        ->and(Meaning::forCook(CookAssignment::Partner))->toBe(Meaning::Partner)
        ->and(Meaning::forCook(CookAssignment::Together))->toBe(Meaning::Together)
        ->and(Meaning::forCook(CookAssignment::Nobody))->toBe(Meaning::Plain);
});

it('reads a component’s tone, and shows a typo as plain grey rather than failing', function () {
    expect(Meaning::of('thaw'))->toBe(Meaning::Thaw)
        ->and(Meaning::of(Meaning::Warn))->toBe(Meaning::Warn)
        ->and(Meaning::of('basil'))->toBe(Meaning::Plain)
        ->and(Meaning::of(null))->toBe(Meaning::Plain);
});
