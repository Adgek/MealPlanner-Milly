{{--
    One group of settings, as a card. On a phone the cards are the page's
    structure: each one is a single scrollable block with its own explanation of
    what the values underneath actually do.

    `icon` and `tone` put a tinted icon circle beside the title, as Home Assistant's
    grouped settings do (docs/design.md, "Settings row"); without them the title
    stands alone.
--}}
@props([
    'title',
    'description' => null,
    'icon' => null,
    'tone' => 'plain',
])

<x-card as="section" {{ $attributes->class(['scroll-mt-20']) }}>
    <div class="flex items-start gap-3">
        @if ($icon)
            <x-icon-dot :tone="$tone" :icon="$icon" size="36" />
        @endif

        <div class="min-w-0 flex-1">
            <h2 class="text-lg font-bold text-ink dark:text-night-ink">{{ $title }}</h2>

            @if ($description)
                <p class="mt-1 text-sm text-ink-soft dark:text-night-soft">{{ $description }}</p>
            @endif
        </div>
    </div>

    <div class="mt-4 space-y-4">
        {{ $slot }}
    </div>
</x-card>
