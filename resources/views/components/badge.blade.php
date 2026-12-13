{{--
    A badge (MM-34): a card-coloured pill with a coloured icon and a short fact.
    The dashboard's top row and the phone's scrolling row ("Shop in 19 min",
    "Freezer 5 · 1 low").

        <x-badge tone="shop" icon="cart">Shop Sun 10:00 am</x-badge>

    A row of them: `<div class="-mx-4 flex gap-2 overflow-x-auto px-4">` on a phone,
    so it scrolls sideways rather than wrapping.
--}}
@props([
    'tone' => 'plain',
    'icon' => null,
])

@php
    $meaning = \App\View\Meaning::of($tone);
    // `:icon="false"` for none, as on x-chip.
    $icon = $icon === false ? null : ($icon ?? $meaning->icon());
@endphp

<span {{ $attributes->class([
    'inline-flex shrink-0 items-center gap-1.5 rounded-full border border-line bg-card px-3 py-1.5 text-sm font-semibold text-ink',
    'dark:border-night-line dark:bg-night-card dark:text-night-ink',
]) }}>
    @if ($icon)
        <x-icon :name="$icon" class="text-base {{ $meaning->text() }}" />
    @endif
    <span>{{ $slot }}</span>
</span>
