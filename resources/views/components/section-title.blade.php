{{--
    A section heading (MM-34): an icon and a soft heading above a group of tiles
    ("The nights", "Today", "In the vault").

        <x-section-title icon="calendar-week">The nights</x-section-title>
        <x-section-title icon="cart" as="h3" id="the-list">Grocery list</x-section-title>

    `tone` colours the icon by its meaning (the words stay soft); `size` is base (16px,
    the default) or lg (20px, the kitchen dashboard's headings, MM-36):

        <x-section-title icon="silverware-fork-knife" tone="dinner" size="lg">Tonight</x-section-title>
--}}
@props([
    'icon' => null,
    'as' => 'h2',
    'tone' => null,
    'size' => 'base',
])

@php
    $large = $size === 'lg';
@endphp

<{{ $as }} {{ $attributes->class(['mb-2 flex items-center gap-2 font-semibold text-ink-soft dark:text-night-soft', $large ? 'text-xl' : 'text-base']) }}>
    @if ($icon)
        <x-icon :name="$icon" @class([$large ? 'text-2xl' : 'text-xl', \App\View\Meaning::of($tone)->text() => $tone !== null]) />
    @endif
    <span>{{ $slot }}</span>
</{{ $as }}>
