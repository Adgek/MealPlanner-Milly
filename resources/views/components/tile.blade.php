{{--
    A tile (MM-34): icon circle (or a photo), a title, its state underneath. One shape
    for a job, a fact, a setting and a night (docs/design.md, principle 3).

        <x-tile tone="prep" title="Soak the black beans" state="by 9:00 pm" />
        <x-tile tone="shop" icon="cart" title="Shop at 10:00 am" state="28 to buy" strong />
        <x-tile tone="thaw" title="Freezer stash" state="5 meals" href="{{ route('kitchen') }}" />

    - `strong` is the tinted, bordered version for "do this next" (the shop tile on the
      dashboard). Use it for one tile at a time.
    - `href` makes the whole tile the link, with a chevron, and at least 44px tall.
    - `scale` sizes the words for where the tile is read from: `sm` (the default, a
      phone), and for the kitchen dashboard (MM-36), read from across the room,
      `md` (18px title: tonight's facts, the week strip), `lg` (20px: tomorrow's jobs)
      and `xl` (24px title, 18px state: today's jobs). The icon circle is `size`.
    - `title` and `state` can be slots instead of strings, for words that need their own
      colour or clamp (an overdue step in the soft ink, "Done" in done's words).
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
    'scale' => 'sm',
])

@php
    $meaning = \App\View\Meaning::of($tone);
    $tag = $href ? 'a' : 'div';

    $scales = [
        'sm' => ['box' => 'gap-3 px-3 py-2.5', 'title' => 'font-semibold leading-snug', 'state' => 'text-sm'],
        'md' => ['box' => 'gap-2.5 px-2.5 py-2.5', 'title' => 'text-lg font-semibold leading-tight', 'state' => 'text-sm'],
        'lg' => ['box' => 'gap-3.5 px-4 py-2.5', 'title' => 'text-xl font-bold leading-tight', 'state' => 'text-base'],
        'xl' => ['box' => 'gap-4 px-4 py-2.5', 'title' => 'text-2xl font-bold leading-tight', 'state' => 'text-lg leading-snug'],
    ];
    $scaled = $scales[$scale] ?? $scales['sm'];
@endphp

<{{ $tag }}
    @if ($href) href="{{ $href }}" @endif
    {{ $attributes->class([
        'flex min-h-11 items-center rounded-tile border',
        $scaled['box'],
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
        <p class="{{ $scaled['title'] }} text-ink dark:text-night-ink">{{ $title }}</p>

        @if (filled($state))
            <p class="{{ $scaled['state'] }} text-ink-soft dark:text-night-soft">{{ $state }}</p>
        @endif
    </div>

    {{ $slot }}

    @if ($href)
        <x-icon name="chevron-right" class="text-2xl text-ink-soft dark:text-night-soft" />
    @endif
</{{ $tag }}>
