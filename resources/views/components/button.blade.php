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
--}}
@props([
    'tone' => 'secondary',
    'as' => 'button',
    'block' => true,
    'icon' => null,
])

@php
    $tones = [
        'primary' => 'border-transparent bg-primary font-bold text-white hover:bg-primary-deep active:bg-primary-deep',
        'secondary' => 'border-line bg-card font-semibold text-ink hover:bg-page active:bg-page '
            .'dark:border-night-line dark:bg-night-card dark:text-night-ink dark:hover:bg-night-page dark:active:bg-night-page',
        'plain' => 'border-transparent bg-transparent font-semibold text-ink-soft hover:bg-ink/5 active:bg-ink/10 '
            .'dark:text-night-soft dark:hover:bg-night-ink/10 dark:active:bg-night-ink/15',
        'danger' => 'border-warn/40 bg-card font-semibold text-warn-deep hover:bg-warn/10 active:bg-warn/15 dark:bg-night-card dark:text-night-warn',
    ];

    $classes = 'inline-flex min-h-11 items-center justify-center gap-1.5 rounded-full border px-5 text-sm transition '
        .'focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40 focus-visible:ring-offset-2 '
        .'focus-visible:ring-offset-page dark:focus-visible:ring-offset-night-page '
        .'disabled:cursor-not-allowed disabled:opacity-50 '
        .($block ? 'w-full sm:w-auto ' : '')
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
