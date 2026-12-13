{{--
    One Material Design Icon (MM-34), from the self-hosted @mdi/font, so a view never
    hand-writes the font's classes.

        <x-icon name="cart" class="text-shop" />
        <x-icon name="lock" label="Locked" />

    `name` is the icon without its `mdi-` prefix; https://pictogrammers.com/library/mdi/
    lists them (the meaning -> icon table is in docs/design.md, "Icons"). An icon next
    to words is decoration and hidden from screen readers; give it a `label` when it
    stands alone and carries the meaning itself.
--}}
@props([
    'name',
    'label' => null,
])

<span
    {{ $attributes->class(['mdi', 'mdi-'.$name, 'inline-block leading-none']) }}
    @if ($label)
        role="img"
        aria-label="{{ $label }}"
    @else
        aria-hidden="true"
    @endif
></span>
