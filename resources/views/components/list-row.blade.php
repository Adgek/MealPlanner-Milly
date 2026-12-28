{{--
    A list row (MM-38): a photo or an icon circle, a title, one meta line, and a
    chevron. The whole row is the one control: a link to the thing's editor, or (on
    the pages that edit a short list in place) the button that opens its editor
    under the row. Rows sit in an x-row-group, a card divided by lines.

        <x-list-row :href="route('recipes.edit', $recipe)" wire:navigate :title="$recipe->name">
            <x-slot:media><x-recipe-photo :url="$recipe->photoUrl()" :alt="$recipe->name" size="56" /></x-slot:media>
            <x-slot:meta><span>30 min</span></x-slot:meta>
        </x-list-row>

        <x-list-row tone="kids" icon="human-child" title="Bread" :expanded="$open" wire:click="toggleRow(3)">
            <x-slot:meta>2 loaf</x-slot:meta>
            …the row's fields and its Remove, shown while it is open…
        </x-list-row>

    - `href` makes it a link (chevron right). Without one, a row with a click
      (`wire:click`) is a button; pass `expanded` (true / false) and it says so
      (aria-expanded, aria-controls on its editor) and points its chevron down or up.
      A row with neither (a new row, always open) is a plain heading, no chevron.
    - `media` replaces the icon circle; `meta` is the soft line under the title, its
      items laid out in a row that wraps; `trailing` sits beside the row, outside the
      link, for a control of its own ("Bring back"): a link cannot hold another
      control. With `trailing-below` it goes under the row on a phone, lined up with the
      title, for a row that has no width to give up (MM-42).
    - `aside` is a short column of its own between the words and the chevron, in the same
      place on every row (MM-42: the time over the cook on /recipes). `dense` takes 8 px
      off the row's height.
    - The default slot is the row's editor, under it. It is rendered, hidden, while
      the row is closed, so a Livewire field keeps its place in the form.
    - `wire:key` and `id` go on the row; every other attribute goes on the link or
      button. At least 44 px tall (min-h-11, the rule every control keeps), and 72 with its 48 px circle.
--}}
@props([
    'title',
    'href' => null,
    'tone' => 'plain',
    'icon' => null,
    'expanded' => null,
    'dense' => false,
    'trailingBelow' => false,
])

@php
    $meaning = \App\View\Meaning::of($tone);
    $rowAttributes = $attributes->only(['wire:key', 'id']);
    // A null action (`:wire:click="null"`, a row nobody has saved yet) is no action.
    $controlAttributes = $attributes->except(['wire:key', 'id'])->filter(fn ($value) => $value !== null && $value !== false);
    $clickable = $controlAttributes->whereStartsWith(['wire:click', 'x-on:click', '@click'])->isNotEmpty();
    $tag = $href ? 'a' : ($clickable ? 'button' : 'div');
    $hasEditor = $slot->hasActualContent();
    $chevron = $href ? 'chevron-right' : ($clickable ? ($expanded ? 'chevron-up' : 'chevron-down') : null);
    // The editor's id, for the button's aria-controls: from the row's wire:key, which is
    // unique on the page.
    $panelId = 'row-'.\Illuminate\Support\Str::slug((string) ($attributes->get('wire:key') ?? $attributes->get('id') ?? $title)).'-editor';
@endphp

<div {{ $rowAttributes->merge(['data-list-row' => true]) }}>
    <div class="{{ $trailingBelow ? 'sm:flex sm:items-center' : 'flex items-center' }}">
        <{{ $tag }}
            @if ($href) href="{{ $href }}" @elseif ($clickable) type="button" @endif
            @if ($clickable && ! $href && $expanded !== null) aria-expanded="{{ $expanded ? 'true' : 'false' }}" @endif
            @if ($clickable && ! $href && $hasEditor) aria-controls="{{ $panelId }}" @endif
            {{ $controlAttributes->class([
                'flex min-h-11 min-w-0 flex-1 items-center gap-3 px-3 '.($dense ? 'py-2' : 'py-3').' text-left transition',
                'hover:bg-ink/[0.03] active:bg-ink/5 dark:hover:bg-night-ink/5 dark:active:bg-night-ink/10' => $tag !== 'div',
                'focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary/40' => $tag !== 'div',
            ]) }}
        >
            @isset($media)
                {{ $media }}
            @else
                <x-icon-dot :tone="$meaning" :icon="$icon" size="48" />
            @endisset

            <span class="block min-w-0 flex-1">
                <span class="block text-lg font-bold leading-tight text-ink dark:text-night-ink">{{ $title }}</span>

                @isset($meta)
                    <span class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-0.5 text-sm text-ink-soft dark:text-night-soft">{{ $meta }}</span>
                @endisset
            </span>

            @isset($aside)
                {{ $aside }}
            @endisset

            @if ($chevron)
                <x-icon :name="$chevron" class="text-2xl text-ink-soft dark:text-night-soft" />
            @endif
        </{{ $tag }}>

        @isset($trailing)
            <div class="{{ $trailingBelow ? 'pb-3 pl-20 sm:shrink-0 sm:pr-3 sm:pb-0 sm:pl-0' : 'shrink-0 pr-3' }}">{{ $trailing }}</div>
        @endisset
    </div>

    @if ($hasEditor)
        <div id="{{ $panelId }}" @class(['space-y-4 border-t border-line px-3 pt-4 pb-4 dark:border-night-line', 'hidden' => ! $expanded]) data-row-editor>
            {{ $slot }}
        </div>
    @endif
</div>
