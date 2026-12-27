{{--
    A badge (MM-34): a card-coloured pill with a coloured icon and a short fact.
    The dashboard's top row and the phone's scrolling row ("Shop in 19 min",
    "Freezer 5 · 1 low").

        <x-badge tone="shop" icon="cart">Shop Sun 10:00 am</x-badge>

    `size` is sm (14px, the default: the phone's row) or lg (18px: the dashboard's top
    bar, read from across the kitchen, MM-36). `shrink` lets a badge give up width and
    end its words with "…" when its row runs out of room, rather than overflow it.

    A row of them: `<div class="-mx-4 flex gap-2 overflow-x-auto px-4">` on a phone,
    so it scrolls sideways rather than wrapping.
--}}
@props([
    'tone' => 'plain',
    'icon' => null,
    'size' => 'sm',
    'shrink' => false,
])

@php
    $meaning = \App\View\Meaning::of($tone);
    // `:icon="false"` for none, as on x-chip.
    $icon = $icon === false ? null : ($icon ?? $meaning->icon());

    $sizes = [
        'sm' => ['pill' => 'gap-1.5 px-3 py-1.5 text-sm', 'icon' => 'text-base'],
        'lg' => ['pill' => 'gap-2 px-4 py-1.5 text-lg', 'icon' => 'text-xl'],
    ];
    $sized = $sizes[$size] ?? $sizes['sm'];
@endphp

<span {{ $attributes->class([
    'inline-flex items-center rounded-full border border-line bg-card font-semibold text-ink',
    $sized['pill'],
    $shrink ? 'min-w-0' : 'shrink-0',
    'dark:border-night-line dark:bg-night-card dark:text-night-ink',
]) }}>
    @if ($icon)
        <x-icon :name="$icon" class="shrink-0 {{ $sized['icon'] }} {{ $meaning->text() }}" />
    @endif
    <span @class(['truncate' => $shrink])>{{ $slot }}</span>
</span>
