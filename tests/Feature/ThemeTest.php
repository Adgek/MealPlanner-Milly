<?php

use Illuminate\Support\Facades\Blade;

/*
 * The theme (MM-34): the tokens, the font and the icons, day and evening, and the
 * shared components every page is built from (docs/design.md).
 *
 * What can be checked without a browser is here. How it looks, by day and with
 * the device in dark mode, is in docs/demos/MM-34.md.
 */

it('asks nothing of the internet for a page: no font, icon or script from outside', function (string $path) {
    $html = $this->get($path)->assertOk()->getContent();

    preg_match_all('/<(?:link|script)\b[^>]*(?:href|src)="([^"]+)"/i', $html, $matches);

    expect($matches[1])->not->toBeEmpty();

    foreach ($matches[1] as $url) {
        expect($url)->toStartWith(rtrim(config('app.url'), '/').'/');
    }

    expect($html)->not->toContain('fonts.googleapis')->not->toContain('fonts.bunny')->not->toContain('cdn.jsdelivr');
})->with(['/plan', '/recipes', '/kitchen', '/kid-foods', '/settings', '/dashboard']);

it('bundles the font and the icons from npm rather than a CDN', function () {
    $css = file_get_contents(resource_path('css/app.css'));
    $vite = file_get_contents(base_path('vite.config.js'));

    expect($css)->toContain("@import '@fontsource-variable/figtree';")
        ->toContain("@import '@mdi/font/css/materialdesignicons.css';")
        ->toContain("--font-sans: 'Figtree Variable'")
        ->not->toContain('http')
        ->and($vite)->not->toContain('bunny');
});

it('carries every token from the design', function () {
    $css = file_get_contents(resource_path('css/app.css'));

    foreach ([
        'page', 'card', 'line', 'ink', 'ink-soft', 'primary', 'primary-deep',
        'dinner', 'shop', 'prep', 'thaw', 'kids', 'done', 'warn', 'me', 'partner', 'together',
        'night-page', 'night-card', 'night-line', 'night-ink', 'night-soft',
        // The word colours, which reach 4.5:1 where the meaning colours do not (MM-34 review).
        'warn-deep', 'done-deep', 'night-primary', 'night-warn', 'night-done',
    ] as $token) {
        expect($css)->toMatch('/--color-'.preg_quote($token, '/').': #[0-9a-f]{6};/');
    }

    expect($css)->toContain('--radius-tile: 0.875rem;');
});

it('follows the device’s dark mode on both layouts, with a matching browser bar', function (string $path, string $evening) {
    $html = $this->get($path)->assertOk()->getContent();

    preg_match('/<body class="([^"]+)"/', $html, $body);

    expect($body[1])->toContain('bg-page')->toContain('dark:bg-night-page')
        ->toContain('text-ink')->toContain('dark:text-night-ink')
        ->and($html)->toContain('name="theme-color" content="'.$evening.'" media="(prefers-color-scheme: dark)"');

    expect($html)->toContain('media="(prefers-color-scheme: light)"')
        // No toggle and no setting: the device's own switch decides (MM-30).
        ->not->toContain('class="dark"');
})->with([
    // The phone pages' bar matches the app bar (night-card); the board's, its page.
    ['/plan', '#1c2026'],
    ['/dashboard', '#111418'],
]);

it('no longer keeps the kitchen board dark all day', function () {
    // MM-14's board was dark whatever the time; it now follows the tablet (MM-34).
    expect($this->get('/dashboard')->getContent())->not->toContain('bg-stone-950');
});

it('draws an icon with the font’s classes, hidden from screen readers unless it is labelled', function () {
    expect(Blade::render('<x-icon name="cart" class="text-shop" />'))
        ->toContain('class="mdi mdi-cart inline-block leading-none text-shop"')
        ->toContain('aria-hidden="true"')
        ->and(Blade::render('<x-icon name="lock" label="Locked" />'))
        ->toContain('role="img"')->toContain('aria-label="Locked"');
});

it('colours a tile, a chip and a badge by what they mean', function () {
    expect(Blade::render('<x-tile tone="prep" title="Soak the black beans" state="by 9:00 pm" />'))
        ->toContain('bg-prep/15')->toContain('text-prep')->toContain('mdi-knife')
        ->toContain('Soak the black beans')->toContain('by 9:00 pm')
        ->and(Blade::render('<x-tile tone="shop" icon="cart" title="Shop" strong />'))
        ->toContain('border-shop/40')
        ->and(Blade::render('<x-chip tone="done" icon="lock">Locked</x-chip>'))
        ->toContain('bg-done/15')->toContain('mdi-lock')->toContain('Locked')
        ->and(Blade::render('<x-badge tone="thaw" icon="snowflake">Freezer 5</x-badge>'))
        ->toContain('mdi-snowflake')->toContain('text-thaw')->toContain('Freezer 5');
});

it('makes a linked tile one thumb-sized link with a chevron', function () {
    $html = Blade::render('<x-tile tone="thaw" title="Freezer stash" href="/kitchen" />');

    expect($html)->toContain('<a')->toContain('href="/kitchen"')->toContain('min-h-11')->toContain('mdi-chevron-right');
});

it('gives the buttons the design’s tones, every one a 44px target', function (string $tone, string $expected) {
    $html = Blade::render('<x-button tone="'.$tone.'" icon="plus">Add</x-button>');

    expect($html)->toContain('min-h-11')->toContain('rounded-full')->toContain($expected)->toContain('mdi-plus');
})->with([
    ['primary', 'bg-primary'],
    ['secondary', 'border-line'],
    ['plain', 'text-ink-soft'],
    ['danger', 'text-warn'],
]);

it('writes a field’s error and a remove in the readable red, by day and evening', function () {
    expect(Blade::render('<x-button tone="danger">Remove</x-button>'))
        ->toContain('text-warn-deep')->toContain('dark:text-night-warn')
        ->not->toMatch('/\btext-warn\b(?!-)/');
});

it('sizes a chip, and leaves a badge without an icon when asked', function () {
    expect(Blade::render('<x-chip tone="prep" size="sm">low</x-chip>'))->toContain('text-sm')->not->toContain('text-xs')
        ->and(Blade::render('<x-chip>30 min</x-chip>'))->toContain('text-xs')
        ->and(Blade::render('<x-badge tone="shop" :icon="false">28 to buy</x-badge>'))->not->toContain('mdi');
});

it('keeps the sticky bars under the app bar, where the tab bar paints', function () {
    // The tab bar is inside the sticky app bar (z-20), so a bar on z-20 later in the
    // page would cover it (MM-34 review).
    expect(Blade::render('<x-action-bar>Save</x-action-bar>'))->toContain('sticky bottom-tab-bar z-10');
});
