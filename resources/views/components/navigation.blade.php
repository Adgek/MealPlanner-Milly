{{--
    The app's navigation. Add a link here when a ticket adds a page.
    `wire:navigate` swaps pages without a full reload, which keeps the kitchen
    tablet (MM-14) responsive.

    One link per thing the household looks after, which is also how AppPlan.md
    divides what the system tracks: the recipe vault, the kitchen projects and
    the freezer stash, and the kid off-ramp inventory. The editors underneath
    (a single recipe, a single project, the bulk ingredients) are reached from
    their list page instead. `match` is the route pattern that keeps the parent
    tab marked while you are in one of them.

    One <nav>, two shapes (MM-34):

      - on a phone it is the bottom tab bar: five tabs, each an icon over its name,
        the current one in a basil pill. Fixed to the bottom of the screen, so it
        never wraps onto two lines the way the old row of links did. The page leaves
        room for it (`pb-tab-bar` in the layout) and sticky bars sit on top of it
        (`bottom-tab-bar`, x-action-bar);
      - from `sm` up it is a row of links in the app bar, with the Dashboard at the
        end. The Dashboard is not a phone tab: it is the kitchen tablet's page.

    It is not inside anything with a transform or a backdrop filter, which would
    make `fixed` stick to that box instead of the screen. It is inside the sticky app
    bar, though, so it paints in the app bar's layer (`z-20` in the layout), not its
    own: its `z-30` only orders it within the bar. Anything sticky at the bottom of a
    page stays under `z-20` (x-action-bar is `z-10`), or it covers the tab bar.

    It pads itself clear of a notch on a phone on its side: being fixed, it does not
    get the body's safe-area padding.

    The kitchen dashboard (MM-14) is a full page load, not `wire:navigate`: it has
    its own chrome-less layout for the tablet, and the self-recovering poll that
    goes with it must not ride along when you navigate back to a phone page.
--}}
@php
    $links = [
        ['route' => 'plan', 'label' => 'Plan', 'icon' => 'calendar-week', 'match' => 'plan'],
        ['route' => 'recipes', 'label' => 'Recipes', 'icon' => 'book-open-variant', 'match' => 'recipes*'],
        ['route' => 'kitchen', 'label' => 'Kitchen', 'icon' => 'fridge-outline', 'match' => 'kitchen*'],
        ['route' => 'kid-foods', 'label' => 'Kid foods', 'icon' => 'human-child', 'match' => 'kid-foods'],
        ['route' => 'settings', 'label' => 'Settings', 'icon' => 'cog-outline', 'match' => 'settings'],
        ['route' => 'dashboard', 'label' => 'Dashboard', 'icon' => 'view-dashboard-outline', 'match' => 'dashboard', 'navigate' => false, 'phone' => false],
    ];
@endphp

<nav
    aria-label="Main"
    class="fixed inset-x-0 bottom-0 z-30 grid h-tab-bar grid-cols-5 border-t border-line bg-card pb-[env(safe-area-inset-bottom)] pl-[env(safe-area-inset-left)] pr-[env(safe-area-inset-right)]
        dark:border-night-line dark:bg-night-card
        sm:static sm:z-auto sm:ml-auto sm:flex sm:h-auto sm:items-center sm:gap-1 sm:border-0 sm:bg-transparent sm:p-0 sm:dark:bg-transparent"
>
    @foreach ($links as $link)
        @php($active = request()->routeIs($link['match'] ?? $link['route']))

        <a
            href="{{ route($link['route']) }}"
            @if ($link['navigate'] ?? true) wire:navigate @endif
            @if ($active) aria-current="page" @endif
            title="{{ $link['label'] }}"
            @class([
                'min-h-11 flex-col items-center justify-center gap-0.5 text-xs font-semibold transition',
                'sm:flex-row sm:gap-1.5 sm:rounded-full sm:px-3 sm:text-sm',
                'flex' => $link['phone'] ?? true,
                'hidden sm:flex' => ! ($link['phone'] ?? true),
                'text-primary-deep dark:text-night-primary sm:bg-primary/15' => $active,
                'text-ink-soft hover:text-ink dark:text-night-soft dark:hover:text-night-ink sm:hover:bg-ink/5 sm:dark:hover:bg-night-ink/10' => ! $active,
            ])
        >
            <span @class([
                'rounded-full px-4 py-0.5 sm:px-0 sm:py-0',
                'bg-primary/15 sm:bg-transparent' => $active,
            ])>
                <x-icon :name="$link['icon']" class="text-xl" />
            </span>
            {{-- Between a phone and a laptop (`sm` to `md`) the row has room for the icons alone. --}}
            <span class="sm:sr-only md:not-sr-only">{{ $link['label'] }}</span>
        </a>
    @endforeach
</nav>
