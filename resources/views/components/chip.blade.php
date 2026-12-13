{{--
    A chip (MM-34): a small tinted pill for a fact about a night or a recipe: the
    cook, the time, "Locked", "Low".

        <x-chip :tone="\App\View\Meaning::forCook($night->cook)">Together</x-chip>
        <x-chip icon="timer-outline">30 min</x-chip>
        <x-chip tone="done" icon="lock">Locked</x-chip>
        <x-chip tone="partner" dot>Partner can cook</x-chip>

    No icon at all with `:icon="false"`; `dot` swaps the icon for the colour's dot.
--}}
@props([
    'tone' => 'plain',
    'icon' => null,
    'dot' => false,
])

@php
    $meaning = \App\View\Meaning::of($tone);
    $icon = $icon === false ? null : ($icon ?? ($meaning === \App\View\Meaning::Plain ? null : $meaning->icon()));
@endphp

<span {{ $attributes->class([
    'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-semibold',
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
