{{--
    A group of rows (MM-38): a section title with its icon, an optional line on what
    the group is for, and one card with the rows inside it, divided by lines. The
    shape of Home Assistant's grouped settings, and of every list on the phone
    (docs/design.md, "List row" and "Settings row").

        <x-row-group title="In the vault" icon="book-open-variant" :description="$vaultDescription">
            @foreach ($vault as $recipe) <x-list-row … /> @endforeach
        </x-row-group>

        <x-row-group title="Times" icon="clock-outline">
            <x-settings-row field="dinnerTime" label="Dinner" icon="silverware-fork-knife" tone="dinner">…</x-settings-row>
        </x-row-group>

    - `footer` goes under the card: the group's "Add" button, a note.
    - `empty` (a slot) is shown in place of the card when there are no rows.
    - `id` goes on the section, so a link can point at it.
--}}
@props([
    'title',
    'icon' => null,
    'description' => null,
])

@php
    $hasRows = $slot->hasActualContent();
@endphp

<section {{ $attributes->class(['scroll-mt-20']) }}>
    <x-section-title :icon="$icon">{{ $title }}</x-section-title>

    @if (filled($description))
        <p class="-mt-1 mb-3 text-sm text-ink-soft dark:text-night-soft">{{ $description }}</p>
    @endif

    @isset($before)
        <div class="mb-3 space-y-3">{{ $before }}</div>
    @endisset

    @if ($hasRows)
        <x-card :padded="false" class="divide-y divide-line overflow-hidden dark:divide-night-line">
            {{ $slot }}
        </x-card>
    @elseif (isset($empty))
        {{ $empty }}
    @endif

    @isset($footer)
        <div class="mt-3 space-y-3">{{ $footer }}</div>
    @endisset
</section>
