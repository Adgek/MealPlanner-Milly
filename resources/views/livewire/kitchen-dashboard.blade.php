{{--
    The kitchen dashboard (MM-14): the week at a glance, read from across the room.

    Laid out for the tablet MM-1 chose — landscape, about 1280×800, full screen —
    with nothing to tap. Tonight is the biggest thing on it; the rest of the week
    sits under it, and the right-hand side is what needs doing: prep and thaws,
    the next shop and prep block, projects and the stash.

    Every word comes from App\Dashboard\KitchenBoard, and a night's words from the
    same NightCard `/plan` and the Slack post use, so the three always agree.

    It redraws itself every 30 seconds. `keep-alive`, because Livewire otherwise
    skips 19 in 20 polls while the browser calls the page hidden — which a kiosk
    browser with a dimmed screen may well do — and the board must be current the
    moment anyone looks. Nothing here holds the date, so after
    midnight in the kitchen the next redraw is simply the new day.

    The board is exactly one screen high and never scrolls, because nobody is
    there to scroll it. If a long week does not fit, the furthest nights are the
    ones cut off at the bottom of "The rest of the week"; tonight never is.
--}}
@php
    // Kept short so the board fits the tablet without scrolling: nobody is there to scroll it.
    $prepLimit = 2;
    $stashLimit = 5;
    $projectLimit = 3;
@endphp

<div wire:poll.30s.keep-alive class="flex h-dvh flex-col gap-4 overflow-hidden px-6 py-4">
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
        class="fixed inset-x-0 top-0 z-10 bg-amber-300 px-6 py-3 text-2xl font-semibold text-stone-950"
    >
        Last updated {{ $board->clock() }}. The app could not be reached since, so this may be out of date.
    </p>

    <header class="flex items-baseline justify-between">
        <p class="text-3xl font-semibold tracking-tight text-stone-100">{{ $board->dateLine() }}</p>
        <p class="text-3xl font-semibold tabular-nums text-stone-100" data-clock>{{ $board->clock() }}</p>
    </header>

    <div class="grid min-h-0 flex-1 grid-cols-12 gap-4">
        {{-- Left: tonight, then the rest of the week. --}}
        <div class="col-span-7 flex min-h-0 flex-col gap-4">
            <section aria-labelledby="tonight" class="rounded-2xl bg-amber-100 px-6 py-5 text-stone-950">
                <h2 id="tonight" class="text-lg font-semibold uppercase tracking-widest text-amber-900">Tonight</h2>

                @php($card = $board->tonight)

                @if ($card === null)
                    <p class="mt-1 text-6xl font-semibold leading-tight">No plan yet</p>
                    <p class="mt-3 text-2xl text-stone-700">
                        Nothing is planned for tonight. Plan the shop on a phone, on the Plan page.
                    </p>
                @elseif ($card->isNightOff)
                    <p class="mt-1 text-6xl font-semibold leading-tight">Night off</p>
                    <p class="mt-3 text-2xl text-stone-700">{{ $card->dinner }}</p>
                @else
                    <p class="mt-1 text-6xl font-semibold leading-tight {{ $card->nothingFits ? 'text-amber-900' : '' }}">
                        {{ $card->dinner }}
                    </p>

                    {{-- A retired dinner a lock kept, labelled as /plan labels it (MM-27). --}}
                    @if ($card->retiredLabel())
                        <p class="mt-1 text-xl font-semibold uppercase tracking-wider text-amber-900">{{ $card->retiredLabel() }}</p>
                    @endif

                    {{-- Under the household's own name for the cook (MM-4), with the time the picker allowed (MM-20). --}}
                    <p class="mt-2 text-2xl font-medium text-stone-800">
                        <span class="text-stone-600">Cooking:</span> {{ $card->cookAndTime() }}
                    </p>

                    @if ($card->kidOffRamp)
                        <p class="mt-2 text-2xl text-stone-800">
                            <span class="font-semibold">Kids:</span> {{ $card->kidOffRamp }}
                        </p>
                    @endif

                    @if ($card->nothingFits)
                        @if ($card->explanation)
                            <p class="mt-2 line-clamp-3 text-lg text-stone-700">{{ $card->explanation }}</p>
                        @endif
                        <p class="mt-1 text-lg text-stone-700">{{ $card->deadEndAdvice() }}</p>
                    @elseif ($card->explanation)
                        <p class="mt-2 line-clamp-2 text-lg text-stone-700">{{ $card->explanation }}</p>
                    @endif
                @endif

                @if ($card?->householdNote())
                    <p class="mt-2 text-lg text-stone-700">{{ $card->householdNote() }}</p>
                @endif
            </section>

            <section aria-labelledby="coming-up" class="min-h-0 flex-1 overflow-hidden rounded-2xl bg-stone-900 px-5 py-4">
                <h2 id="coming-up" class="text-lg font-semibold uppercase tracking-widest text-stone-400">
                    The rest of the week
                </h2>

                @if ($board->tonightEndsAWindow)
                    <p class="mt-1 text-base text-stone-400">Tonight is the last night of this shop.</p>
                @endif

                <ul class="mt-1 divide-y divide-stone-800">
                    @foreach ($board->comingUp as $row)
                        @if ($row['kind'] === 'shop')
                            <li class="pb-1 pt-2 text-base font-semibold uppercase tracking-wider text-emerald-300">
                                {{ $row['label'] }}
                            </li>
                        @else
                            @php($night = $row['card'])
                            <li class="flex items-baseline gap-4 py-1.5 text-xl">
                                <span class="w-32 shrink-0 font-medium text-stone-300">{{ $row['date'] }}</span>

                                @if ($night === null)
                                    <span class="text-stone-500">Not planned yet</span>
                                @elseif ($night->isNightOff)
                                    <span class="min-w-0 leading-snug text-stone-300">Night off<span class="text-stone-500">{{ $night->overrideNote ? ' — '.$night->overrideNote : '' }}</span></span>
                                @else
                                    <span class="min-w-0 font-semibold leading-snug {{ $night->nothingFits ? 'text-amber-300' : 'text-stone-50' }}">{{ $night->dinner }}</span>
                                    @if ($night->retiredLabel())
                                        <span class="shrink-0 text-base font-medium text-amber-300">{{ $night->retiredLabel() }}</span>
                                    @endif
                                    <span class="ml-auto shrink-0 text-lg text-stone-400">{{ $night->cookAndTime() }}</span>
                                @endif
                            </li>
                        @endif
                    @endforeach
                </ul>
            </section>
        </div>

        {{-- Right: what needs doing. --}}
        <div class="col-span-5 flex min-h-0 flex-col gap-4">
            <section aria-labelledby="prep" class="rounded-2xl bg-stone-900 px-5 py-4">
                @foreach (['Prep today' => $board->prepToday, 'Prep tomorrow' => $board->prepTomorrow] as $heading => $due)
                    <div class="{{ $loop->first ? '' : 'mt-3 border-t border-stone-800 pt-3' }}">
                        <h2 @if ($loop->first) id="prep" @endif class="text-lg font-semibold uppercase tracking-widest text-stone-400">
                            {{ $heading }}
                        </h2>

                        @if ($due === [])
                            <p class="mt-1 text-xl text-stone-500">
                                Nothing to prep or thaw {{ $loop->first ? 'today' : 'tomorrow' }}.
                            </p>
                        @else
                            <ul class="mt-1 space-y-1.5">
                                @foreach (array_slice($due, 0, $prepLimit) as $item)
                                    {{-- A start gone by is dimmed and says so, in the prep reminder's words (MM-27). --}}
                                    @php($overdue = $item->isOverdueAt($board->now))
                                    <li @if ($overdue) data-overdue @endif>
                                        <p class="text-2xl font-semibold leading-snug {{ $overdue ? 'text-stone-500' : 'text-stone-50' }}">{{ $item->what() }}</p>
                                        <p class="text-lg {{ $overdue ? 'text-stone-500' : 'text-stone-300' }}">
                                            {{ $item->startLabelAt($board->now) }} · {{ $item->forWhat($board->today) }}
                                        </p>
                                    </li>
                                @endforeach
                            </ul>

                            @if (count($due) > $prepLimit)
                                <p class="mt-1 text-base text-stone-400">and {{ count($due) - $prepLimit }} more</p>
                            @endif
                        @endif
                    </div>
                @endforeach
            </section>

            <section aria-label="Next shop and prep block" class="space-y-3 rounded-2xl bg-stone-900 px-5 py-4">
                <div class="flex items-baseline gap-4">
                    <h2 class="w-32 shrink-0 text-lg font-semibold uppercase tracking-widest text-stone-400">Next shop</h2>
                    <div>
                        <p class="text-2xl font-semibold text-stone-50">{{ $board->nextShopLabel() }}</p>
                        <p class="text-base text-stone-400">
                            @if ($board->nextShopPlanned === null)
                                No plan yet for {{ $board->nextShopNights() }}.
                            @else
                                Planned: {{ $board->nextShopPlanned }}.
                            @endif
                        </p>
                    </div>
                </div>

                <div class="flex items-baseline gap-4 border-t border-stone-800 pt-3">
                    <h2 class="w-32 shrink-0 text-lg font-semibold uppercase tracking-widest text-stone-400">Prep block</h2>
                    <p class="text-2xl font-semibold {{ $board->isPrepBlockUnderway() ? 'text-emerald-300' : 'text-stone-50' }}">
                        {{ $board->prepBlockLabel() }}
                    </p>
                </div>
            </section>

            <div class="grid min-h-0 flex-1 grid-cols-2 gap-4">
                {{--
                    The kitchen projects on the next prep block (MM-12): what the plan put
                    there, done or not, or — before its shop is planned — what planning it
                    will put there. Still nothing to tap: "done" is on /plan.
                --}}
                <section aria-labelledby="projects" class="overflow-hidden rounded-2xl bg-stone-900 px-5 py-4">
                    <h2 id="projects" class="text-lg font-semibold uppercase tracking-widest text-stone-400">On the prep block</h2>

                    @if ($board->prepProjects === [])
                        <p class="mt-1 text-xl text-stone-500">Nothing due on the prep block.</p>

                        @if ($board->nextProject)
                            <p class="mt-1 text-base text-stone-400">
                                Next: {{ $board->nextProject['name'] }}, {{ $board->nextProject['when'] }}.
                            </p>
                        @endif
                    @else
                        <ul class="mt-1 space-y-1">
                            @foreach (array_slice($board->prepProjects, 0, $projectLimit) as $project)
                                <li>
                                    <p class="text-xl font-semibold {{ $project['done'] ? 'text-stone-400' : 'text-stone-50' }}">{{ $project['name'] }}</p>
                                    <p class="text-base {{ $project['done'] ? 'text-emerald-300' : 'text-stone-400' }}">{{ $project['status'] }}</p>
                                </li>
                            @endforeach
                        </ul>

                        @if (count($board->prepProjects) > $projectLimit)
                            <p class="mt-1 text-base text-stone-400">and {{ count($board->prepProjects) - $projectLimit }} more</p>
                        @endif

                        @if ($board->prepBlockUnplannedShop)
                            <p class="mt-1 text-base text-stone-400">
                                On the list once the {{ $board->prepBlockUnplannedShop->format('D j M') }} shop is planned.
                            </p>
                        @endif
                    @endif
                </section>

                <section aria-labelledby="stash" class="overflow-hidden rounded-2xl bg-stone-900 px-5 py-4">
                    <h2 id="stash" class="text-lg font-semibold uppercase tracking-widest text-stone-400">Freezer stash</h2>

                    @if ($board->stashIsEmpty())
                        <p class="mt-1 text-xl text-amber-300">The freezer stash is empty.</p>
                    @else
                        <ul class="mt-1 space-y-1">
                            @foreach (array_slice($board->stash, 0, $stashLimit) as $item)
                                <li class="flex items-baseline justify-between gap-3 text-xl">
                                    <span class="truncate text-stone-200">{{ $item['name'] }}</span>
                                    <span class="shrink-0 font-semibold tabular-nums {{ $item['low'] ? 'text-amber-300' : 'text-stone-50' }}">
                                        {{ $item['portions'] }}
                                        @if ($item['low'])
                                            <span class="text-base font-medium">low</span>
                                        @endif
                                    </span>
                                </li>
                            @endforeach
                        </ul>

                        @if (count($board->stash) > $stashLimit)
                            <p class="mt-1 text-base text-stone-400">and {{ count($board->stash) - $stashLimit }} more</p>
                        @endif
                    @endif
                </section>
            </div>
        </div>
    </div>
</div>
