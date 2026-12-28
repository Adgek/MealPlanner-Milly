{{--
    A card that folds (MM-41): an icon circle, a title with its count, and a chevron.
    Tap the top to open or close it. The browser's own <details>, so it needs no
    script and a keyboard and a screen reader know what it is.

        <x-fold title="To buy" :count="16" tone="shop" :peek="$names" open>…rows…</x-fold>
        <x-fold title="Check you have" :count="3" tone="plain" icon="eye-outline" quiet :peek="$names">…</x-fold>

    - `peek` is one line of what is inside, shown while it is folded.
    - `open` is how the page opens; the household folds it from there.
    - `quiet` is the grey version, on the page's own colour, for the card that is not
      the one to act on. Otherwise the border takes the tone's colour,
      and so does the top of an open shop card.
    - The top is at least 56 px tall.
--}}
@props([
    'title',
    'count' => null,
    'peek' => null,
    'tone' => 'plain',
    'icon' => null,
    'open' => false,
    'quiet' => false,
])

@php
    $meaning = \App\View\Meaning::of($tone);
    // Written out, because Tailwind only builds the classes it finds as text.
    $openTop = $meaning === \App\View\Meaning::Shop ? 'group-open:bg-shop/10' : 'group-open:bg-ink/5 dark:group-open:bg-night-ink/5';
@endphp

<details
    {{ $attributes->class([
        'group overflow-hidden rounded-tile border',
        $quiet
            ? 'border-line bg-page dark:border-night-line dark:bg-night-page'
            : $meaning->border().' bg-card dark:bg-night-card',
    ]) }}
    @if ($open) open @endif
>
    <summary @class([
        'flex min-h-14 cursor-pointer list-none items-center gap-3 px-3 py-2.5 [&::-webkit-details-marker]:hidden',
        'focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary/40',
        $openTop,
    ])>
        <x-icon-dot :tone="$meaning" :icon="$icon" size="40" />

        <span class="min-w-0 flex-1">
            <span class="text-lg font-bold leading-tight" data-fold-title>{{ $title }}</span>
            @if ($count !== null)
                <span class="ml-1 tabular-nums text-ink-soft dark:text-night-soft">{{ $count }}</span>
            @endif
            @if (filled($peek))
                <span class="block truncate text-sm text-ink-soft group-open:hidden dark:text-night-soft">{{ $peek }}</span>
            @endif
        </span>

        <x-icon name="chevron-down" class="text-2xl text-ink-soft transition group-open:rotate-180 dark:text-night-soft" />
    </summary>

    {{ $slot }}
</details>
