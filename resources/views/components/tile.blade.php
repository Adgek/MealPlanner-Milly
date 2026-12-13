{{--
    A tile (MM-34): icon circle (or a photo), a title, its state underneath. One shape
    for a job, a fact, a setting and a night (docs/design.md, principle 3).

        <x-tile tone="prep" title="Soak the black beans" state="by 9:00 pm" />
        <x-tile tone="shop" icon="cart" title="Shop at 10:00 am" state="28 to buy" strong />
        <x-tile tone="thaw" title="Freezer stash" state="5 meals" href="{{ route('kitchen') }}" />

    - `strong` is the tinted, bordered version for "do this next" (the shop tile on the
      dashboard). Use it for one tile at a time.
    - `href` makes the whole tile the link, with a chevron, and at least 44px tall.
    - A `media` slot replaces the icon circle (a recipe photo, MM-35); the default slot
      goes at the end of the row: a count or a short value. Put a control (a button,
      a toggle) there only on a tile with no `href`: a link cannot hold another control.
--}}
@props([
    'title',
    'tone' => 'plain',
    'icon' => null,
    'state' => null,
    'strong' => false,
    'href' => null,
    'size' => 40,
])

@php
    $meaning = \App\View\Meaning::of($tone);
    $tag = $href ? 'a' : 'div';
@endphp

<{{ $tag }}
    @if ($href) href="{{ $href }}" @endif
    {{ $attributes->class([
        'flex min-h-11 items-center gap-3 rounded-tile border px-3 py-2.5',
        $strong ? $meaning->tint().' '.$meaning->border() : 'border-line bg-card dark:border-night-line dark:bg-night-card',
        'transition hover:border-primary/40 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40' => $href,
    ]) }}
>
    @isset($media)
        {{ $media }}
    @else
        <x-icon-dot :tone="$meaning" :icon="$icon" :size="$size" />
    @endisset

    <div class="min-w-0 flex-1">
        <p class="font-semibold leading-snug text-ink dark:text-night-ink">{{ $title }}</p>

        @if (filled($state))
            <p class="text-sm text-ink-soft dark:text-night-soft">{{ $state }}</p>
        @endif
    </div>

    {{ $slot }}

    @if ($href)
        <x-icon name="chevron-right" class="text-2xl text-ink-soft dark:text-night-soft" />
    @endif
</{{ $tag }}>
