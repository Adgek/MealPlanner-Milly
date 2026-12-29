{{--
    x-settings-section that opens and closes from its top (MM-50), for a long form: the
    recipe editor. The browser's own <details>, like x-fold.

        <x-folding-section title="Upstream prep" icon="water" tone="prep"
            :peek="$this->prepPeek()" :errors-in="['prepSteps', 'prepSteps.*']">…</x-folding-section>

    - `open` is how the page opens. From then on it is the household's: a Livewire
      update leaves it as they put it (`wire:ignore.self`).
    - `peek` is one line of what is inside, shown while it is shut. Closing it asks the
      server again, so the line is about what was just typed.
    - `errors-in` lists its fields. A refused save opens the card with the problem in it,
      and so does the browser's own check of a number box, which otherwise blocks the
      save without a word because it can't show a box nobody can see.

    A component of its own rather than a switch on x-settings-section, which is the root
    of a nested Livewire component (recipe-upload): an "if" around a root puts Livewire's
    marker in front of it, and the page above then fails to update.
--}}
@props([
    'title',
    'description' => null,
    'icon' => null,
    'tone' => 'plain',
    'open' => false,
    'peek' => null,
    'errorsIn' => [],
])

<x-card
    as="details"
    :padded="false"
    :open="$open"
    wire:ignore.self
    x-data
    x-on:toggle="if (! $el.open) $wire.$refresh()"
    x-on:invalid.capture="$el.open = true"
    {{ $attributes->class(['group scroll-mt-20']) }}
>
    <summary class="flex min-h-14 cursor-pointer list-none items-center gap-3 rounded-tile p-4 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary/40 sm:px-6 [&::-webkit-details-marker]:hidden">
        @if ($icon)
            <x-icon-dot :tone="$tone" :icon="$icon" size="36" />
        @endif

        <span class="min-w-0 flex-1">
            <h2 class="text-lg font-bold leading-tight text-ink dark:text-night-ink" data-fold-title>{{ $title }}</h2>
            @if (filled($peek))
                <span class="block truncate text-sm text-ink-soft group-open:hidden dark:text-night-soft">{{ $peek }}</span>
            @endif
        </span>

        <x-icon name="chevron-down" class="text-2xl text-ink-soft transition group-open:rotate-180 dark:text-night-soft" />
    </summary>

    @if ($errorsIn !== [] && $errors->hasAny($errorsIn))
        {{-- A new key each time, so the same problem opens the card again after it was shut. --}}
        <span hidden wire:key="opens-{{ Str::random(8) }}" x-init="$el.closest('details').open = true"></span>
    @endif

    <div class="space-y-4 px-4 pb-4 sm:px-6 sm:pb-6">
        @if ($description)
            <p class="text-sm text-ink-soft dark:text-night-soft">{{ $description }}</p>
        @endif

        {{ $slot }}
    </div>
</x-card>
