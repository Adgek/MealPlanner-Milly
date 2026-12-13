{{--
    A dish's photo, or the placeholder in its place (MM-35).

    `size="circle"` is the round thumbnail every list uses (the small square file);
    `size="card"` is the big picture for tonight's card (the large file). With no
    photo, a tinted circle with a fork and knife stands in, in the dinner colour
    (docs/design.md, "Photos").

    A plain placeholder in today's styling: MM-34's theme replaces the icon with
    its `x-icon-dot` (`silverware-fork-knife`, dinner) and the colours with its
    tokens. The props stay the same, so the pages that use it need not change.
--}}
@props([
    'url' => null,
    'alt' => '',
    'size' => 'circle',
])

@php
    $box = $size === 'card'
        ? 'aspect-[4/3] w-full rounded-lg'
        : 'size-12 shrink-0 rounded-full';
@endphp

@if ($url)
    <img
        src="{{ $url }}"
        alt="{{ $alt }}"
        {{ $attributes->merge(['class' => $box.' bg-stone-100 object-cover']) }}
        @if ($size !== 'card') loading="lazy" @endif
    >
@else
    <div
        role="img"
        aria-label="{{ $alt !== '' ? $alt.': no photo yet' : 'No photo yet' }}"
        {{ $attributes->merge(['class' => $box.' flex items-center justify-center bg-orange-100 text-orange-600']) }}
        data-photo-placeholder
    >
        <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" class="{{ $size === 'card' ? 'size-16' : 'size-6' }}">
            {{-- Material Design Icons, silverware-fork-knife (Apache 2.0). --}}
            <path d="M11,9H9V2H7V9H5V2H3V9C3,11.12 4.66,12.84 6.75,12.97V22H9.25V12.97C11.34,12.84 13,11.12 13,9V2H11V9M16,6V14H18.5V22H21V2C18.24,2 16,4.24 16,6Z" />
        </svg>
    </div>
@endif
