{{--
    A section heading (MM-34): an icon and a soft heading above a group of tiles
    ("The nights", "Today", "In the vault").

        <x-section-title icon="calendar-week">The nights</x-section-title>
        <x-section-title icon="cart" as="h3" id="the-list">Grocery list</x-section-title>
--}}
@props([
    'icon' => null,
    'as' => 'h2',
])

<{{ $as }} {{ $attributes->class(['mb-2 flex items-center gap-2 text-base font-semibold text-ink-soft dark:text-night-soft']) }}>
    @if ($icon)
        <x-icon :name="$icon" class="text-xl" />
    @endif
    <span>{{ $slot }}</span>
</{{ $as }}>
