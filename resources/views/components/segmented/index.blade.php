{{--
    A segmented control (MM-37): two or three round options in a card-coloured pill,
    the current one filled in basil. For switching what a page shows, not for a
    form's value ("Cooking now" / "Next shop" on /plan; MM-38 may reuse it).

        <x-segmented label="Shopping window" as="nav">
            <x-segmented.option :current="$open" wire:click="show('…')">
                Cooking now
                <x-slot:detail>Thu 8 Jan to Sun 11 Jan</x-slot:detail>
            </x-segmented.option>
            …
        </x-segmented>

    `as="nav"` when the options move between views of the page (aria-current marks
    the one shown); the default is a labelled group. `columns` is how many options
    sit side by side (2 or 3). Each option is at least 44px tall.
--}}
@props([
    'label',
    'as' => 'div',
    'columns' => 2,
])

@php
    $grid = [
        2 => 'grid-cols-2',
        3 => 'grid-cols-3',
    ];
@endphp

<{{ $as }}
    aria-label="{{ $label }}"
    @if ($as !== 'nav') role="group" @endif
    {{ $attributes->class([
        'grid gap-1 rounded-full border border-line bg-card p-1 dark:border-night-line dark:bg-night-card',
        $grid[(int) $columns] ?? $grid[2],
    ]) }}
>
    {{ $slot }}
</{{ $as }}>
