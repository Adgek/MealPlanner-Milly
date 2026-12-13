{{--
    The sticky action bar (MM-34): the one thing a long page always keeps a thumb
    away. A dark ink bar (a light one in the evening, so it still stands out) that
    sits just above the phone's tab bar and stays there however far the page is
    scrolled; from `sm` up it sticks to the bottom of the window. The only shadow in
    the design is this one (docs/design.md, "Shape and spacing").

        <x-action-bar icon="format-list-checks">
            <x-slot:message><span class="font-bold">0 of 28</span> crossed off</x-slot:message>
            <x-button tone="primary" as="a" href="#grocery-list" :block="false">Go to the list</x-button>
        </x-action-bar>

    Used by x-save-bar (every long form) and the plan page's list bar.

    `z-10`, under the app bar's `z-20`: the tab bar lives inside the app bar, so the
    app bar's layer is the one the tab bar paints in, and this bar must stay below it.
--}}
@props([
    'icon' => null,
    'message' => null,
])

@php
    $hasMessage = $message instanceof \Illuminate\View\ComponentSlot ? $message->hasActualContent() : filled($message);
@endphp

<div {{ $attributes->class(['sticky bottom-tab-bar z-10 pb-2 pt-2 sm:bottom-0 sm:pb-4']) }}>
    <div class="flex flex-wrap items-center justify-end gap-3 rounded-tile bg-ink px-4 py-2.5 text-white shadow-lg dark:bg-night-ink dark:text-night-page">
        @if ($hasMessage)
            @if ($icon)
                <x-icon :name="$icon" class="text-2xl" />
            @endif

            <p class="min-w-0 flex-1 text-sm">{{ $message }}</p>
        @endif

        {{ $slot }}
    </div>
</div>
