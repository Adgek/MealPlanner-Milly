{{--
    The tinted circle with an icon in it (MM-34): the shape every tile, row and
    setting starts with. The meaning colour at 15% behind the icon at full strength,
    by day and by evening alike.

        <x-icon-dot tone="prep" />                 the meaning's own icon (App\View\Meaning)
        <x-icon-dot tone="thaw" icon="snowflake" size="48" />

    Sizes are 36, 40 (the default), 48 and 56 px.
--}}
@props([
    'tone' => 'plain',
    'icon' => null,
    'size' => 40,
    'label' => null,
])

@php
    $meaning = \App\View\Meaning::of($tone);

    $sizes = [
        36 => 'size-9 text-xl',
        40 => 'size-10 text-2xl',
        48 => 'size-12 text-[1.75rem]',
        56 => 'size-14 text-3xl',
    ];
@endphp

<span {{ $attributes->class([
    'grid shrink-0 place-items-center rounded-full',
    $sizes[(int) $size] ?? $sizes[40],
    $meaning->tint(),
    $meaning->text(),
]) }}>
    <x-icon :name="$icon ?? $meaning->icon()" :label="$label" />
</span>
