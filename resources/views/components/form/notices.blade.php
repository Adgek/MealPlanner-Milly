{{--
    What the last save did, at the top of a form.

    Two banners, because they answer two different questions: "did that work?"
    and "why did nothing happen?". The error one is deliberately blunt — a save
    that fails validation writes nothing at all (MM-4), and the household has to
    know that rather than assume half of it went in.

    `saved` is the component's own flag, or a session flash on a page that was
    redirected to after saving somewhere else.
--}}
@props([
    'saved' => false,
    'message' => null,
    'heading' => 'Saved.',
])

@if ($saved)
    <x-notice tone="done" role="status">
        @if ($heading)
            <span class="font-semibold">{{ $heading }}</span>
        @endif
        {{ $message }}
    </x-notice>
@endif

@if ($errors->any())
    <x-notice tone="warn" role="alert">
        <span class="font-semibold">Nothing was saved.</span>
        Check the fields marked below, then save again.
    </x-notice>
@endif
