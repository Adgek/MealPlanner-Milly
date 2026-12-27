{{--
    "There is nothing here yet", with the one thing to do about it.

    Every list on the edit screens starts empty on a fresh database, so each one
    says what it is for rather than showing a blank card. One calm line, not a row
    of empty boxes (docs/design.md, principle 6). `icon` swaps the default.
--}}
@props(['icon' => 'tray'])

<div {{ $attributes->class([
    'flex items-start gap-3 rounded-tile border border-dashed border-line px-4 py-4 text-sm text-ink-soft',
    'dark:border-night-line dark:text-night-soft',
]) }}>
    <x-icon :name="$icon" class="text-xl" />
    <div class="min-w-0 flex-1">{{ $slot }}</div>
</div>
