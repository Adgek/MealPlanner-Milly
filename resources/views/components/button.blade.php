{{--
    A button (MM-4, restyled for MM-34): round, at least 44px tall, and full width
    on a phone so every one can be hit with a thumb; `sm:w-auto` lets them sit in a
    row on a bigger screen (`:block="false"` keeps one its own width everywhere).

    Four tones (docs/design.md, "Components"):

      - primary   basil, white words. One per screen at most: "Add", "Save", "Go to
                  the list".
      - secondary a card-coloured pill with a line border, for the ordinary actions
                  in today's stacked button rows.
      - plain     words and an icon in the soft ink, no border: the quiet action in a
                  card's own button row (Lock · Change · Re-roll, MM-37).
      - danger    warn-red words. Only inside an editor, behind the confirm panel.

    `icon` puts a Material Design Icon before the words. Pass `as="a"` with an href
    for a link that should look the same.

    `shape="cell"` (MM-37) is one button of a card's own row (Lock · Change ·
    Re-roll): it fills its cell of the row's grid, 48px tall, with tile corners
    rather than a pill. `words` writes a plain button's words (and icon) in one of
    the three meanings that may be written in colour (docs/design.md, "Words in
    colour"): `primary` (Re-roll in basil), `done` (Unlock in done green) or `warn`.
    Any other value is ignored, and the words stay soft ink.
--}}
@props([
    'tone' => 'secondary',
    'as' => 'button',
    'block' => true,
    'icon' => null,
    'shape' => 'pill',
    'words' => null,
])

@php
    $tones = [
        'primary' => 'border-transparent bg-primary font-bold text-white hover:bg-primary-deep active:bg-primary-deep',
        'secondary' => 'border-line bg-card font-semibold text-ink hover:bg-page active:bg-page '
            .'dark:border-night-line dark:bg-night-card dark:text-night-ink dark:hover:bg-night-page dark:active:bg-night-page',
        'plain' => 'border-transparent bg-transparent font-semibold hover:bg-ink/5 active:bg-ink/10 '
            .'dark:hover:bg-night-ink/10 dark:active:bg-night-ink/15 '
            .(in_array($words, ['primary', 'done', 'warn'], true)
                ? \App\View\Meaning::of($words)->words()
                : 'text-ink-soft dark:text-night-soft'),
        'danger' => 'border-warn/40 bg-card font-semibold text-warn-deep hover:bg-warn/10 active:bg-warn/15 dark:bg-night-card dark:text-night-warn',
    ];

    $shapes = [
        'pill' => 'min-h-11 rounded-full px-5 '.($block ? 'w-full sm:w-auto ' : ''),
        'cell' => 'min-h-12 w-full rounded-tile px-2 ',
    ];

    $classes = 'inline-flex items-center justify-center gap-1.5 border text-sm transition '
        .($shapes[$shape] ?? $shapes['pill'])
        .'focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40 focus-visible:ring-offset-2 '
        .'focus-visible:ring-offset-page dark:focus-visible:ring-offset-night-page '
        .'disabled:cursor-not-allowed disabled:opacity-50 '
        .($tones[$tone] ?? $tones['secondary']);
@endphp

@if ($as === 'a')
    <a {{ $attributes->merge(['class' => $classes]) }}>
        @if ($icon)<x-icon :name="$icon" class="text-lg" />@endif
        {{ $slot }}
    </a>
@else
    <button {{ $attributes->merge(['type' => 'button', 'class' => $classes]) }}>
        @if ($icon)<x-icon :name="$icon" class="text-lg" />@endif
        {{ $slot }}
    </button>
@endif
