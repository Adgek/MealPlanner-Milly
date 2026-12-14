{{--
    The box everything sits in (MM-34): a card surface with a 1px line border and the
    tile radius. Borders, not shadows (docs/design.md, "Shape and spacing").

        <x-card>…</x-card>                         padded, a <div>
        <x-card as="article" :padded="false">…</x-card>

    `padded` gives the phone's 16px inside (24px from `sm`); turn it off for a card of
    rows that run to its edges.
--}}
@props([
    'as' => 'div',
    'padded' => true,
])

<{{ $as }} {{ $attributes->class([
    'rounded-tile border border-line bg-card dark:border-night-line dark:bg-night-card',
    'p-4 sm:p-6' => $padded,
]) }}>
    {{ $slot }}
</{{ $as }}>
