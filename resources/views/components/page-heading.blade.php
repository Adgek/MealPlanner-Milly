{{--
    The top of a page: its title and what it is for.

    On a phone the app bar already says the title (MM-34), so the heading here is
    kept for screen readers and shown again from `sm` up, where the app bar gives
    the space to the navigation instead. The title is handed to the app bar through
    the `app-bar-title` section, so an editor's "Edit Chili" is what the bar says,
    not the page's generic name.
--}}
@props(['title', 'description' => null])

@section('app-bar-title', $title)

<div {{ $attributes->class(['mb-6 sm:mb-8']) }}>
    <h1 class="sr-only text-2xl font-bold tracking-tight text-ink sm:not-sr-only sm:block dark:text-night-ink">{{ $title }}</h1>

    @if ($description)
        <p class="max-w-2xl text-ink-soft sm:mt-1 dark:text-night-soft">{{ $description }}</p>
    @endif
</div>
