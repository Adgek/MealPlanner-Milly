{{--
    A dish's photo, or what stands in its place (MM-35).

        <x-recipe-photo :url="$recipe->photoUrl()" :alt="$recipe->name" />                a list's circle, 48 px
        <x-recipe-photo :url="$recipe->photoUrl()" :alt="$recipe->name" size="40" />      another circle size: 36 / 40 / 48 / 56
        <x-recipe-photo :url="$recipe->photoUrl('large')" :alt="$recipe->name" size="card" />   tonight's card

    A circle uses the small square file (`photoUrl()`), the card the large one
    (`photoUrl('large')`); `Recipe::photoUrl()` is null when there is no photo, or its
    files are missing. With no photo, the dish's place is the dinner meaning: an
    `x-icon-dot` with the fork and knife for a circle, and a tinted 4:3 card with the
    icon in the middle for the card (docs/design.md, "Photos").

    `initials` puts the dish's letters in that circle instead (MM-42), for a list where
    the same icon on every row would say nothing: the rows on /recipes. They come from
    App\Vault\RecipeGlance::initials(); "" keeps the fork and knife. Decoration, so the
    dish has to be named beside them.
--}}
@props([
    'url' => null,
    'alt' => '',
    'size' => 48,
    'initials' => '',
])

@php
    $card = $size === 'card';
    $circles = [36 => 'size-9', 40 => 'size-10', 48 => 'size-12', 56 => 'size-14'];
    $circle = $circles[(int) $size] ?? $circles[48];
    $missing = $alt !== '' ? $alt.': no photo yet' : 'No photo yet';
    $dinner = \App\View\Meaning::Dinner;
@endphp

@if ($url)
    <img
        src="{{ $url }}"
        alt="{{ $alt }}"
        {{ $attributes->class([
            'shrink-0 bg-ink/5 object-cover dark:bg-night-ink/10',
            $card ? 'aspect-[4/3] w-full rounded-tile' : $circle.' rounded-full',
        ]) }}
        @unless ($card) loading="lazy" @endunless
    >
@elseif ($card)
    <div
        role="img"
        aria-label="{{ $missing }}"
        {{ $attributes->class(['grid aspect-[4/3] w-full place-items-center rounded-tile', $dinner->tint(), $dinner->text()]) }}
        data-photo-placeholder
    >
        <x-icon :name="$dinner->icon()" class="text-6xl" />
    </div>
@elseif ($initials !== '')
    <span
        aria-hidden="true"
        data-photo-placeholder
        {{ $attributes->class(['grid shrink-0 place-items-center rounded-full font-extrabold tracking-tight', $circle, (int) $size === 56 ? 'text-xl' : 'text-base', $dinner->tint(), $dinner->onTint()]) }}
    >{{ $initials }}</span>
@else
    <x-icon-dot
        tone="dinner"
        :size="isset($circles[(int) $size]) ? (int) $size : 48"
        :label="$missing"
        :attributes="$attributes->merge(['data-photo-placeholder' => true])"
    />
@endif
