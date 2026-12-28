{{--
    The shared shell every page renders into.

    Livewire full-page components use this layout by default (see
    config/livewire.php, 'component_layout' => 'layouts::app'), so a new page only
    needs a route and a component — not its own <html> boilerplate.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full">
<head>
    <meta charset="utf-8">
    {{-- viewport-fit=cover, so the tab bar can keep clear of a phone's home indicator. --}}
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    {{-- The browser's own bar matches the app bar, by day and by evening (MM-34). --}}
    <meta name="theme-color" content="#ffffff" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#1c2026" media="(prefers-color-scheme: dark)">

    {{-- Livewire components set this with the #[Title] attribute. --}}
    <title>{{ isset($title) ? $title.' · '.config('app.name') : config('app.name') }}</title>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-full bg-page font-sans text-ink antialiased dark:bg-night-page dark:text-night-ink">
    <div class="flex min-h-dvh flex-col pb-tab-bar sm:pb-0">
        {{--
            The app bar (MM-34): the logo, the page's title, and room for one primary
            action. Slim on a phone, where the pages are in the tab bar at the bottom;
            from `sm` up the navigation sits here instead of the title.

            The title is the page heading's own (x-page-heading hands it over in the
            `app-bar-title` section), falling back to the #[Title]. A page that wants
            its one primary action up here (MM-38's "Add" on /recipes) fills the
            `app-bar-action` section.

            Both are rendered once, with the page, and sit outside the Livewire
            component: a `wire:click` up here reaches nothing, and they do not change
            when the component re-renders. So the action is a link
            (`<x-button as="a" href="…" wire:navigate>`), never a Livewire action, and
            the title is the one the page opened with.
        --}}
        <header class="sticky top-0 z-20 border-b border-line bg-card dark:border-night-line dark:bg-night-card">
            <div class="mx-auto flex min-h-14 w-full max-w-5xl items-center gap-3 px-4 py-2 sm:px-6">
                <a
                    href="{{ route('plan') }}"
                    wire:navigate
                    class="flex min-h-11 shrink-0 items-center gap-2.5 rounded-xl focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
                >
                    <span class="grid size-9 place-items-center rounded-xl bg-primary text-2xl text-white">
                        <x-icon name="pot-steam" />
                    </span>
                    <span class="sr-only text-lg font-bold tracking-tight lg:not-sr-only">{{ config('app.name') }}</span>
                </a>

                <p class="min-w-0 flex-1 truncate text-2xl font-bold tracking-tight sm:hidden" aria-hidden="true">
                    @yield('app-bar-title', $title ?? config('app.name'))
                </p>

                <x-navigation />

                @hasSection('app-bar-action')
                    <div class="shrink-0">@yield('app-bar-action')</div>
                @endif
            </div>
        </header>

        <main class="mx-auto w-full max-w-5xl flex-1 px-4 pt-4 pb-6 sm:px-6 sm:py-8">
            {{ $slot }}
        </main>

        <footer class="border-t border-line dark:border-night-line">
            <div class="mx-auto w-full max-w-5xl px-4 py-4 text-sm text-ink-soft sm:px-6 dark:text-night-soft">
                Runs at home on the private network. No sign-in by design.
            </div>
        </footer>
    </div>
</body>
</html>
