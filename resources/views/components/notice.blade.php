{{--
    A line the page says to the household (MM-34): "Saved.", "Nothing was saved.",
    "Nothing fits this night", "The plan changed after the shop". The meaning's tint
    with its icon, and the words in ink so they read on any of the colours.

        <x-notice tone="done" role="status">Saved.</x-notice>
        <x-notice tone="warn" role="alert">Nothing was saved. …</x-notice>
        <x-notice tone="prep">To check: who can cook it.</x-notice>

    Red (`warn`) is for something actually wrong; a caution or "check this" is prep
    orange (docs/design.md, "Theme tokens"). `compact` is the one-line version that
    sits under a field.
--}}
@props([
    'tone' => 'plain',
    'icon' => null,
    'compact' => false,
])

@php
    $meaning = \App\View\Meaning::of($tone);

    $icons = [
        'done' => 'check-circle-outline',
        'warn' => 'alert-circle-outline',
        'prep' => 'alert-outline',
        'plain' => 'information-outline',
    ];
@endphp

<div {{ $attributes->class([
    'flex items-start text-sm text-ink dark:text-night-ink',
    $compact ? 'gap-2 rounded-lg px-2 py-1 font-medium' : 'gap-3 rounded-tile border px-4 py-3',
    $meaning->tint(),
    $compact ? '' : $meaning->border(),
]) }}>
    <x-icon
        :name="$icon ?? ($icons[$meaning->value] ?? $meaning->icon())"
        class="{{ $compact ? 'mt-0.5 text-base' : 'text-xl' }} {{ $meaning->text() }}"
    />
    <div class="min-w-0 flex-1">{{ $slot }}</div>
</div>
