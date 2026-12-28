{{--
    The kitchen dashboard (MM-14), in the household's "Smart home tiles" (MM-36,
    docs/design.md "The kitchen dashboard"): today first, read from across the room,
    with the details for whoever walks up.

    Laid out for the tablet MM-1 chose — landscape, about 1280×800, full screen —
    with nothing to tap but a small Settings button at the end of Today's heading:

      - the top bar: the date, the badges (the next shop, counting down on the day;
        the next prep block; the freezer), the clock;
      - left, Tonight: the photo, the dish, the cook and the time, a raw split, the kids;
      - right, Today then Tomorrow: one tile per job, in time order;
      - along the bottom, This week: the nights after tonight, with a tile where a
        shop falls.

    Every word comes from App\Dashboard\KitchenBoard, and a night's words from the
    same NightCard `/plan` and the Slack post use, so the three always agree. How a
    night looks is its card's too (dishTone(), cookTone(), timeTone(), as on `/plan`,
    MM-37), with the board's photo of the dish; a day's jobs are the board's Jobs.

    It redraws itself every 30 seconds. `keep-alive`, because Livewire otherwise
    skips 19 in 20 polls while the browser calls the page hidden — which a kiosk
    browser with a dimmed screen may well do — and the board must be current the
    moment anyone looks. Nothing here holds the date, so after midnight in the
    kitchen the next redraw is simply the new day.

    Light by day and dark by the tablet's own switch (`dark:`, MM-34). Tonight's card
    is a white card now, so the soft ink is fine on it; words on a tint are ink.

    The board is exactly one screen high and never scrolls, because nobody is there
    to scroll it. The columns cut what does not fit ("and N more"), and tonight's
    photo gives up height before anything else on the card does.
--}}
@php
    // Kept short so the board fits the tablet without scrolling: nobody is there to scroll it.
    // Four of today's, then two of tomorrow's, or one when today is full. What a
    // full column shows is Job::fitting()'s: a shop gone by or a project done gives
    // up its place first.
    $todayLimit = 4;
    $tomorrowLimit = count($board->todayJobs) >= $todayLimit ? 1 : 2;

    $card = $board->tonight;
@endphp

<div wire:poll.30s.keep-alive class="flex h-dvh flex-col gap-3 overflow-hidden px-6 py-4">
    {{--
        Shown by the kiosk layout's script, never by the server: after a few polls in a
        row fail (or none succeeds for as long), the board says how old it is. A poll
        that gets through redraws this hidden again. The time is this board's own.
    --}}
    <p
        data-stale-marker
        data-stale-after-polls="3"
        hidden
        role="status"
        class="fixed inset-x-0 top-0 z-10 bg-prep px-6 py-3 text-2xl font-semibold text-ink"
    >
        Last updated {{ $board->clock() }}. The app could not be reached since, so this may be out of date.
    </p>

    <header class="flex items-center gap-6">
        <div class="flex shrink-0 items-center gap-3">
            <span class="grid size-11 place-items-center rounded-xl bg-primary text-3xl text-white">
                <x-icon name="pot-steam" />
            </span>
            <div>
                <p class="text-3xl font-bold leading-none tracking-tight">{{ $board->dateLine() }}</p>
                <p class="text-base text-ink-soft dark:text-night-soft">{{ config('app.name') }}</p>
            </div>
        </div>

        {{--
            A long date and long badges can meet ("Wednesday 30 September", "Prep block now,
            until 10:30 pm"): then the badges give up width and end in "…", rather than
            push the clock off the screen.
        --}}
        <div class="flex min-w-0 flex-1 justify-center gap-2" aria-label="At a glance">
            <x-badge tone="shop" icon="cart" size="lg" shrink data-badge="shop">{{ $board->shopBadge() }}</x-badge>
            <x-badge tone="prep" icon="knife" size="lg" shrink data-badge="prep-block">{{ $board->prepBlockBadge() }}</x-badge>
            <x-badge tone="thaw" icon="snowflake" size="lg" data-badge="freezer">{{ $board->freezerBadge() }}</x-badge>
        </div>

        <p class="shrink-0 text-4xl font-bold tabular-nums" data-clock>{{ $board->clock() }}</p>
    </header>

    <div class="grid min-h-0 flex-1 grid-cols-12 gap-5">
        {{-- Left: tonight, one picture card with its facts as tiles. --}}
        <section aria-labelledby="tonight" class="col-span-7 flex min-h-0 flex-col">
            <x-section-title id="tonight" icon="silverware-fork-knife" tone="dinner" size="lg">{{ $board->tonightHeading() }}</x-section-title>

            <x-card as="article" :padded="false" class="flex min-h-0 flex-1 flex-col gap-3 overflow-hidden p-3">
                {{-- The photo, or the night's icon in its place: it gives up height first. --}}
                <div class="relative min-h-24 flex-1 overflow-hidden rounded-tile" data-tonight-picture>
                    {{-- Decorative, as on /plan: the dish's name is printed under it. --}}
                    @if ($board->tonightPhoto)
                        <x-recipe-photo size="card" :url="$board->tonightPhoto" alt="" class="absolute inset-0 h-full" />
                    @else
                        @php($tone = $card?->dishTone() ?? \App\View\Meaning::Plain)
                        <div class="absolute inset-0 grid place-items-center {{ $tone->tint() }} {{ $tone->text() }}" data-photo-placeholder>
                            <x-icon :name="$card?->dishIcon() ?? 'calendar-blank-outline'" class="text-8xl" />
                        </div>
                    @endif
                </div>

                <div class="space-y-2 px-2 pb-1">
                    @if ($card === null)
                        <p class="text-5xl font-extrabold leading-tight tracking-tight">No plan yet</p>
                        <p class="text-xl">Nothing is planned for tonight. Plan the shop on a phone, on the Plan page.</p>
                    @elseif ($card->isNightOff)
                        <p class="text-5xl font-extrabold leading-tight tracking-tight">Night off</p>
                        <p class="line-clamp-2 text-xl">{{ $card->dinner }}</p>
                    @else
                        <div class="flex items-center gap-3">
                            <p class="line-clamp-1 text-5xl font-extrabold leading-tight tracking-tight {{ $card->nothingFits ? 'text-warn-deep dark:text-night-warn' : '' }}">{{ $card->dinner }}</p>

                            {{-- A retired dinner a lock kept, labelled as /plan labels it (MM-27). --}}
                            @if ($card->retiredLabel())
                                <x-chip tone="prep" icon="archive-outline" size="lg" class="shrink-0">{{ $card->retiredLabel() }}</x-chip>
                            @endif
                        </div>

                        {{-- Under the household's own name for the cook (MM-4), with the time the picker allowed (MM-20). --}}
                        <div class="grid grid-cols-2 gap-2">
                            <x-tile scale="md" :tone="$card->cookTone()" :icon="$card->cookIcon()" :title="$card->cook" state="{{ \App\Dashboard\KitchenBoard::COOK_LABEL }}" />
                            <x-tile scale="md" :tone="$card->timeTone()" :icon="$card->timeIcon()" :title="$card->timeAvailable" state="{{ \App\Dashboard\KitchenBoard::TIME_LABEL }}" />
                        </div>

                        @if ($card->splitNote)
                            <div class="flex items-center gap-3 rounded-tile border border-line px-3 py-2 dark:border-night-line">
                                <x-icon-dot tone="prep" icon="call-split" />
                                <p class="line-clamp-2 text-lg leading-snug">{{ $card->splitNote }}</p>
                            </div>
                        @endif

                        @if ($card->kidOffRamp)
                            <div class="flex items-center gap-3 rounded-tile border border-line px-3 py-2 dark:border-night-line">
                                <x-icon-dot tone="kids" icon="human-child" />
                                <p class="line-clamp-2 text-xl leading-snug"><span class="font-semibold">Kids:</span> {{ $card->kidOffRamp }}</p>
                            </div>
                        @endif

                        @if ($card->nothingFits)
                            {{-- Why, and what to do: words in ink on warn's tint (docs/design.md, "Words in colour"). --}}
                            <div class="flex items-center gap-3 rounded-tile border px-3 py-2 {{ \App\View\Meaning::Warn->tint() }} {{ \App\View\Meaning::Warn->border() }}" role="note">
                                <x-icon-dot tone="warn" />
                                <p class="line-clamp-3 text-lg leading-snug">@if ($card->plannerNote){{ $card->plannerNote }} @endif{{ $card->deadEndAdvice() }}</p>
                            </div>
                        @elseif ($card->plannerNote)
                            <p class="line-clamp-2 text-lg text-ink-soft dark:text-night-soft">{{ $card->plannerNote }}</p>
                        @endif
                    @endif

                    @if ($card?->householdNote())
                        <p class="line-clamp-1 text-lg text-ink-soft dark:text-night-soft">{{ $card->householdNote() }}</p>
                    @endif
                </div>
            </x-card>
        </section>

        {{-- Right: what needs doing, today then tomorrow, one tile per job in time order. --}}
        <div class="col-span-5 flex min-h-0 flex-col overflow-hidden">
            <section aria-labelledby="today" class="relative">
                <x-section-title id="today" icon="calendar-check" tone="primary" size="lg">Today</x-section-title>

                {{--
                    The one thing to tap: a small way back to Settings for whoever walks up,
                    since the kiosk layout has no navigation. At the end of Today's heading row,
                    which always has room (the header's badges use every pixel of theirs), and
                    no taller than the heading and its margin, so the board still fits one
                    screen. A plain link, not wire:navigate, so the kiosk's recovery script
                    stays on this page (layouts/kiosk.blade.php).
                --}}
                <a
                    href="{{ route('settings') }}"
                    class="absolute top-0 right-0 flex h-8 items-center gap-1.5 rounded-full border border-line px-3 text-base font-semibold text-ink-soft transition hover:bg-ink/5 active:bg-ink/10 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40 dark:border-night-line dark:text-night-soft dark:hover:bg-night-ink/10"
                    data-settings-link
                >
                    <x-icon name="cog-outline" class="text-xl" />
                    Settings
                </a>

                @include('dashboard.jobs', [
                    'jobs' => $board->todayJobs,
                    'limit' => $todayLimit,
                    'scale' => 'xl',
                    // Two lines for a title and a state while the column holds no more than two jobs.
                    'roomy' => count($board->todayJobs) <= 2,
                    'quiet' => \App\Dashboard\KitchenBoard::quietDay('today'),
                ])
            </section>

            <section aria-labelledby="tomorrow" class="mt-4">
                <x-section-title id="tomorrow" icon="calendar-arrow-right" size="lg">Tomorrow</x-section-title>

                @include('dashboard.jobs', [
                    'jobs' => $board->tomorrowJobs,
                    'limit' => $tomorrowLimit,
                    'scale' => 'lg',
                    'roomy' => count($board->tomorrowJobs) <= 2 && count($board->todayJobs) <= 1,
                    'quiet' => \App\Dashboard\KitchenBoard::quietDay('tomorrow'),
                ])
            </section>
        </div>
    </div>

    {{-- Along the bottom: the nights after tonight, with a tile where a shop falls. --}}
    <section aria-labelledby="this-week" class="shrink-0">
        <x-section-title id="this-week" icon="calendar-week" size="lg">This week</x-section-title>

        <ul class="flex gap-2">
            @foreach ($board->comingUp as $row)
                @if ($row['kind'] === 'shop')
                    <li class="flex w-32 shrink-0 flex-col justify-center rounded-tile border px-3 py-2 {{ \App\View\Meaning::Shop->tint() }} {{ \App\View\Meaning::Shop->border() }}" data-week-shop>
                        <p class="flex items-center gap-1.5 text-lg font-bold leading-tight"><x-icon name="cart" class="text-xl text-shop" />{{ \App\Dashboard\KitchenBoard::SHOP_LABEL }}</p>
                        <p class="text-sm leading-snug">{{ $row['when'] }}</p>
                    </li>
                @else
                    @php($night = $row['card'])
                    <li class="flex min-w-0 flex-1">
                        <x-tile scale="md" class="w-full">
                            <x-slot:media>
                                @if ($row['photo'])
                                    <x-recipe-photo :url="$row['photo']" alt="" size="40" />
                                @else
                                    <x-icon-dot :tone="$night?->dishTone() ?? 'plain'" :icon="$night?->dishIcon() ?? 'calendar-blank-outline'" />
                                @endif
                            </x-slot:media>

                            <x-slot:title>
                                <span @class(['line-clamp-2', 'text-warn-deep dark:text-night-warn' => $night?->nothingFits])>
                                    @if ($night === null)
                                        Not planned yet
                                    @elseif ($night->isNightOff)
                                        Night off
                                    @else
                                        {{ $night->dinner }}
                                    @endif
                                </span>
                            </x-slot:title>

                            <x-slot:state>
                                {{-- "Tue ● Milly": the day, then the cook's dot and name (or the night's own words). --}}
                                <span class="flex items-center gap-1 whitespace-nowrap">
                                    <span class="shrink-0">{{ $row['day'] }}</span>
                                    @if ($night && ! $night->isNightOff)
                                        <span class="size-2 shrink-0 rounded-full {{ $night->cookTone()->solid() }}" aria-hidden="true"></span>
                                    @endif
                                    <span class="truncate">@if ($night?->isNightOff && $night->overrideNote)· {{ $night->overrideNote }}@elseif ($night?->retiredLabel()){{ $night->retiredLabel() }}@elseif ($night && ! $night->isNightOff){{ $night->cook }}@endif</span>
                                </span>
                            </x-slot:state>
                        </x-tile>
                    </li>
                @endif
            @endforeach
        </ul>
    </section>
</div>
