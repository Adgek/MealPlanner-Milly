{{--
    A chip (MM-34): a small tinted pill for a fact about a night or a recipe: the
    cook, the time, "Locked", "Low".

        <x-chip :tone="\App\View\Meaning::forCook($night->cook)">Together</x-chip>
        <x-chip icon="timer-outline">30 min</x-chip>
        <x-chip tone="done" icon="lock">Locked</x-chip>
        <x-chip tone="partner" dot>Partner can cook</x-chip>

    No icon at all with `:icon="false"`; `dot` swaps the icon for the colour's dot.
    `size` is xs (the phone's 12px, the default), sm (14px) or lg (16px, for the
    dashboard, read from further away).

    The words are always ink: no meaning colour reads at 4.5:1 on its own tint, so the
    icon or dot carries the colour (App\View\Meaning::onTint()).
--}}
@props([
    'tone' => 'plain',
    'icon' => null,
    'dot' => false,
    'size' => 'xs',
])

@php
    $meaning = \App\View\Meaning::of($tone);
    $icon = $icon === false ? null : ($icon ?? ($meaning === \App\View\Meaning::Plain ? null : $meaning->icon()));

    $sizes = [
        'xs' => 'gap-1 px-2 py-0.5 text-xs',
        'sm' => 'gap-1 px-2.5 py-0.5 text-sm',
        'lg' => 'gap-1.5 px-3 py-1 text-base',
    ];
@endphp

<span {{ $attributes->class([
    'inline-flex items-center rounded-full font-semibold',
    $sizes[$size] ?? $sizes['xs'],
    $meaning->tint(),
    $meaning->onTint(),
]) }}>
    @if ($dot)
        <span class="size-2 shrink-0 rounded-full {{ $meaning->solid() }}" aria-hidden="true"></span>
    @elseif ($icon)
        <x-icon :name="$icon" class="{{ $meaning->text() }}" />
    @endif
    {{ $slot }}
</span>
