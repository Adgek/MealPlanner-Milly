{{--
    The save button for a long form.

    Sticky above the phone's tab bar, so it is reachable with a thumb from anywhere
    in the form without scrolling to the end, and at the bottom of the window from
    `sm` up (x-action-bar, MM-34).
--}}
@props([
    'label' => 'Save',
    'note' => null,
    'target' => 'save',
])

<x-action-bar icon="content-save-outline" :message="$note">
    <button
        type="submit"
        class="inline-flex min-h-11 w-full items-center justify-center gap-1.5 rounded-full bg-primary px-6 text-base font-bold text-white transition hover:bg-primary-deep focus:outline-none focus-visible:ring-2 focus-visible:ring-white/60 dark:focus-visible:ring-night-page/60 disabled:opacity-60 sm:w-auto"
        wire:loading.attr="disabled"
        wire:target="{{ $target }}"
    >
        <span wire:loading.remove wire:target="{{ $target }}">{{ $label }}</span>
        <span wire:loading wire:target="{{ $target }}">Saving…</span>
    </button>
</x-action-bar>
