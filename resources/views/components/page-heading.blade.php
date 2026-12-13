{{--
    The top of a page: its title and what it is for.

    On a phone the app bar already says the title (MM-34), so the heading here is
    kept for screen readers and shown again from `sm` up, where the app bar gives
    the space to the navigation instead. The title is handed to the app bar through
    the `app-bar-title` section, so an editor's "Edit Chili" is what the bar says,
    not the page's generic name.

    The bar's copy is rendered once, with the page: it sits outside the Livewire
    component, so it keeps the title the page opened with. The editors go back to
    their list when a save works, so a renamed recipe is never left under its old
    name; while the name is being typed, or after a save that failed, the heading
    below shows the new one and the bar the old.
--}}
@props(['title', 'description' => null])

@section('app-bar-title', $title)

<div {{ $attributes->class(['mb-6 sm:mb-8']) }}>
    <h1 class="sr-only text-2xl font-bold tracking-tight text-ink sm:not-sr-only sm:block dark:text-night-ink">{{ $title }}</h1>

    @if ($description)
        <p class="max-w-2xl text-ink-soft sm:mt-1 dark:text-night-soft">{{ $description }}</p>
    @endif
</div>
