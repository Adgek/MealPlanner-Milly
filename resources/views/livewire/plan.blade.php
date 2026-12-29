{{--
    The plan page (MM-8): the nights of a shopping window, then the grocery list
    to cross off at the fridge.

    Phone first, one-handed. Every control is a 44px tap target, every field is
    full width at 16px so iOS does not zoom the page, one night's controls are
    open at a time, and the bar at the bottom keeps the list a thumb away from
    wherever the household has scrolled to.

    What a night offers is asked of App\Review\NightCard rather than decided
    here: a past night must not be shown a re-roll the planner would refuse
    (MM-6).
--}}
@php
    use App\Grocery\GrocerySection;

    $shopping = $shopMoment === null
        ? $window->shoppingDate->format('D j M')
        : $shopMoment->format('D j M, g:i a');
@endphp

{{--
    The page refreshes itself so both phones agree about the ticks (MM-1: this
    only has to work on the home network). It keeps refreshing while a night's
    controls are open: that phone is the one whose list would otherwise go stale,
    and a stale list is what makes a checkbox disagree with the database. What is
    typed into the controls survives, because a deferred `wire:model` holds the
    value on the phone and sends it with the next request, poll included.
--}}
<div wire:poll.10s class="space-y-6">
    <x-page-heading
        title="Plan"
        description="The meals for the shopping window, who is cooking each night, and the grocery list to cross off at the fridge."
    />

    {{--
        The two windows this page is about: the one being cooked out of, and the
        one the next shop is for. A night that has gone by only ever appears in
        the first. A segmented control (MM-37): the name on top, the nights under.
    --}}
    <x-segmented label="Shopping window" as="nav">
        @foreach ($windows as $date => $tab)
            <x-segmented.option
                wire:key="window-{{ $date }}"
                :current="$date === $shoppingDate"
                wire:click="show('{{ $date }}')"
            >
                {{ $tab['label'] }}
                <x-slot:detail>{{ $tab['window']->label() }}</x-slot:detail>
            </x-segmented.option>
        @endforeach
    </x-segmented>

    @if ($problem)
        <x-notice tone="prep" role="alert">
            {{ $problem }}
        </x-notice>
    @endif

    @if ($status)
        <x-notice tone="done" role="status">
            {{ $status }}
        </x-notice>
    @endif

    @if ($plan === null)
        <x-settings-section
            title="Nothing planned yet"
            description="The plan arrives the evening before shopping. You can also roll it now."
        >
            <x-empty-state>
                No dinners for the {{ $window->shoppingDate->format('D j M') }} shop yet —
                {{ $window->nightCount() }} {{ Str::plural('night', $window->nightCount()) }}:
                {{ $window->label() }}.
            </x-empty-state>

            <x-button tone="primary" wire:click="planTheWindow">Plan these nights</x-button>
        </x-settings-section>
    @else
        {{--
            The badges, as on the dashboard (MM-37): when the shop is, how much is
            still to buy, and what is on the prep block. A row that scrolls sideways
            on a phone rather than wrapping.
        --}}
        <div class="-mx-4 flex gap-2 overflow-x-auto px-4 sm:mx-0 sm:flex-wrap sm:px-0" data-testid="plan-badges">
            <x-badge tone="shop" icon="cart">Shop {{ $shopping }}</x-badge>

            @if ($list !== null && ! $list->isEmpty())
                <x-badge tone="shop" icon="format-list-checks">{{ $list->toBuyCount() }} to buy</x-badge>
            @endif

            @if ($prepBlockLabel !== null)
                <x-badge tone="prep" icon="knife">
                    {{ $projects->isEmpty() ? 'No projects' : $projects->count().' '.Str::plural('project', $projects->count()) }}
                </x-badge>
            @endif
        </div>

        <section aria-labelledby="the-nights">
            <x-section-title icon="calendar-week" id="the-nights">The nights</x-section-title>

            <p class="mb-3 text-sm text-ink-soft dark:text-night-soft">
                Shopping {{ $shopping }}. Until you shop you can change any night — and after it, any night that has not gone by.
            </p>

            <div class="space-y-3">
            @forelse ($cards as $card)
                @php($readOnly = $card->isReadOnly())
                <article
                    wire:key="night-{{ $card->id }}"
                    @class([
                        'overflow-hidden rounded-tile border border-line dark:border-night-line',
                        'bg-card dark:bg-night-card' => ! $readOnly,
                        'bg-page dark:bg-night-page' => $readOnly,
                    ])
                >
                    {{-- The dish opens its recipe's card (MM-41): the whole top of the night, not only
                         the words. The card leads back here, to this shop (MM-42). --}}
                    @php($recipe = $recipes[$card->id] ?? null)
                    <{{ $recipe === null ? 'div' : 'a' }}
                        @if ($recipe !== null) href="{{ route('recipes.show', [$recipe, 'plan' => $shoppingDate]) }}" wire:navigate @endif
                        @class([
                            'flex min-h-11 gap-3 p-3',
                            'transition hover:bg-ink/[0.03] active:bg-ink/5 dark:hover:bg-night-ink/5 dark:active:bg-night-ink/10' => $recipe !== null,
                            'focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary/40' => $recipe !== null,
                        ])
                    >
                        {{--
                            The dish's photo (MM-35), or its tinted icon. Decorative: the
                            dish's name is printed beside it, so the photo has no alt.
                        --}}
                        @if ($card->dishTone() === \App\View\Meaning::Dinner)
                            <x-recipe-photo :url="$photos[$card->id] ?? null" alt="" size="56" />
                        @else
                            <x-icon-dot :tone="$card->dishTone()" :icon="$card->dishIcon()" size="56" />
                        @endif

                        <div class="min-w-0 flex-1">
                            <h3 class="text-sm font-semibold text-ink-soft dark:text-night-soft">{{ $card->date }}</h3>

                            <p class="text-xl font-bold leading-tight text-ink dark:text-night-ink">{{ $card->dinner }}</p>

                            {{--
                                Who cooks, under the household's own name for them (MM-4), in
                                their role's colour, and the time the picker allowed — capped on
                                her solo nights (MM-20). Then what makes the night unlike the
                                others: Cooked, Locked, Just this date, a retired dinner.
                            --}}
                            <p class="mt-1.5 flex flex-wrap gap-1.5">
                                <x-chip :tone="$card->cookTone()" :icon="$card->cookIcon()">{{ $card->cook }}</x-chip>

                                @if ($card->timeAvailable !== null)
                                    <x-chip :tone="$card->timeTone()" :icon="$card->timeIcon()">{{ $card->timeAvailable }}</x-chip>
                                @endif

                                @foreach ($card->chips() as $chip)
                                    <x-chip :tone="$chip['tone']" :icon="$chip['icon']">{{ $chip['label'] }}</x-chip>
                                @endforeach
                            </p>
                        </div>

                        @if ($recipe !== null)
                            <x-icon name="chevron-right" class="self-center text-2xl text-ink-soft dark:text-night-soft" />
                        @endif
                    </{{ $recipe === null ? 'div' : 'a' }}>

                    <div class="space-y-2 px-3 pb-3 text-sm text-ink dark:text-night-ink">
                        {{-- Unhealthy dinners in a row, this one past the limit in Settings (MM-49). --}}
                        @isset($unhealthyRows[$card->id])
                            <x-notice tone="prep" icon="hamburger" compact data-testid="unhealthy-row">{{ $unhealthyRows[$card->id] }}</x-notice>
                        @endisset

                        {{-- What to start ahead (a soak, a marinade) and the raw split: tinted prep lines. --}}
                        @foreach ($ahead[$card->id] ?? [] as $line)
                            <p class="flex items-start gap-2 rounded-xl bg-prep/10 px-3 py-2">
                                <x-icon name="water" class="mt-0.5 text-base text-prep" />
                                <span>{{ $line }}</span>
                            </p>
                        @endforeach

                        @if ($card->splitNote)
                            <p class="flex items-start gap-2 rounded-xl bg-prep/10 px-3 py-2">
                                <x-icon name="call-split" class="mt-0.5 text-base text-prep" />
                                <span>{{ $card->splitNote }}</span>
                            </p>
                        @endif

                        {{-- The planner talking. The household's own reason is further down, as theirs (MM-20). --}}
                        @if ($card->plannerNote)
                            <p class="text-ink-soft dark:text-night-soft">{{ $card->plannerNote }}</p>
                        @endif

                        @if ($card->deadEndAdvice())
                            <p class="text-ink-soft dark:text-night-soft">{{ $card->deadEndAdvice() }}</p>
                        @endif

                        {{-- A dinner the household removed from the vault, kept by a lock (MM-15). --}}
                        @if ($card->retirementNote())
                            <x-notice tone="prep" compact>{{ $card->retirementNote() }}</x-notice>
                        @endif

                        @if ($card->kidOffRamp)
                            <p class="flex items-start gap-2">
                                <x-icon name="human-child" class="mt-0.5 text-base text-kids" />
                                <span><span class="font-semibold">Kids:</span> {{ $card->kidOffRamp }}</span>
                            </p>
                        @endif

                        @if ($card->householdNote())
                            <p class="flex items-start gap-2 text-ink-soft dark:text-night-soft">
                                <x-icon name="note-text-outline" class="mt-0.5 text-base" />
                                <span>{{ $card->householdNote() }}</span>
                            </p>
                        @endif

                        @if ($readOnly)
                            <p class="text-xs text-ink-soft dark:text-night-soft">
                                This night has gone by, so it is the record of what was cooked. Nothing here changes it.
                            </p>
                        @endif
                    </div>

                    @unless ($readOnly)
                        {{--
                            One row of three labelled icon buttons, each a 48px cell: Lock ·
                            Change · Re-roll (MM-37, the household's choice in MM-30). Re-roll
                            is last, at the far end from Lock, and greyed out while the night is
                            locked — it is the one control that changes what is for dinner with
                            no undo, and a lock is exactly the household saying not to.
                        --}}
                        <div class="grid grid-cols-3 gap-1 border-t border-line p-1 dark:border-night-line" data-testid="night-actions">
                            @if ($card->canUnlock())
                                <x-button tone="plain" shape="cell" words="done" icon="lock" wire:click="unlock({{ $card->id }})">
                                    Unlock<span class="sr-only"> {{ $card->date }}</span>
                                </x-button>
                            @elseif ($card->canLock())
                                <x-button tone="plain" shape="cell" icon="lock-open-variant-outline" wire:click="lock({{ $card->id }})">
                                    Lock<span class="sr-only"> {{ $card->date }}</span>
                                </x-button>
                            @endif

                            @if ($changing === $card->id)
                                <x-button tone="plain" shape="cell" icon="check" aria-expanded="true" wire:click="closeChanges">
                                    Done<span class="sr-only"> changing {{ $card->date }}</span>
                                </x-button>
                            @else
                                <x-button tone="plain" shape="cell" icon="swap-horizontal" aria-expanded="false" wire:click="change({{ $card->id }})">
                                    Change<span class="sr-only"> this night: {{ $card->date }}</span>
                                </x-button>
                            @endif

                            @if ($card->canReroll())
                                <x-button tone="plain" shape="cell" words="primary" icon="dice-5-outline" wire:click="reroll({{ $card->id }})">
                                    Re-roll<span class="sr-only"> {{ $card->date }}</span>
                                </x-button>
                            @else
                                <x-button tone="plain" shape="cell" icon="dice-5-outline" disabled>
                                    Re-roll<span class="sr-only"> {{ $card->date }}: unlock it first</span>
                                </x-button>
                            @endif
                        </div>

                        @if ($changing === $card->id)
                            <div
                                role="group"
                                aria-label="Change {{ $card->date }}"
                                class="space-y-3 border-t border-line bg-page p-3 dark:border-night-line dark:bg-night-page"
                            >
                                @if ($card->canChoose())
                                    <x-form.select
                                        field="meal"
                                        label="Put a dinner on by hand"
                                        :options="$mealChoices"
                                        :selected="$meal"
                                        hint="Your choice, whatever the picking rules would have said. A meal already on another night here can go on this one too. Freezer meals with none left are not listed. It locks the night, so nothing re-rolls it out from under you."
                                    />

                                    <x-button wire:click="choose({{ $card->id }})">
                                        Put it on {{ $card->date }}
                                    </x-button>
                                @endif

                                <x-form.select
                                    field="cook"
                                    label="Who cooks"
                                    :options="$cookChoices"
                                    :selected="$cook"
                                />

                                <x-form.select
                                    field="timeAvailable"
                                    label="Time available"
                                    :options="$timeChoices"
                                    :selected="$timeAvailable"
                                />

                                <x-form.input
                                    field="note"
                                    label="Why, just for this date"
                                    :value="$note"
                                    maxlength="200"
                                    autocomplete="off"
                                    placeholder="At her parents’"
                                />

                                <div class="flex flex-col gap-2 sm:flex-row sm:flex-wrap">
                                    <x-button tone="primary" wire:click="overrideNight({{ $card->id }})">
                                        Change this date only
                                    </x-button>

                                    <x-button wire:click="nightOff({{ $card->id }})">
                                        Night off
                                    </x-button>

                                    @if ($card->canGoBackToTheWeek())
                                        <x-button wire:click="backToTheWeek({{ $card->id }})">
                                            Back to the normal week
                                        </x-button>
                                    @endif
                                </div>

                                <p class="text-xs text-ink-soft dark:text-night-soft">
                                    A one-off change stays on this date only: the normal week in Settings is untouched,
                                    and the grocery list is made again for whatever the night ends up being.
                                </p>
                            </div>
                        @endif
                    @endunless
                </article>
            @empty
                <x-empty-state>
                    No nights left in this window: every one of them has been cooked.
                </x-empty-state>
            @endforelse
            </div>
        </section>

        {{--
            The kitchen projects on this window's prep block (MM-12). Under the
            nights and over the list, because their ingredients are on the list:
            this says what those lines are for. "Done" asks first, in the page.
        --}}
        <section aria-labelledby="prep-block">
            <x-section-title icon="knife" id="prep-block">Prep block</x-section-title>

            <p class="mb-3 text-sm text-ink-soft dark:text-night-soft">
                {{ $prepBlockLabel === null
                    ? $nextPrepBlock
                    : $prepBlockLabel.' Kitchen projects that come due go on it, and what they need goes on this shop’s list.' }}
            </p>

            <div class="space-y-3">
                @if ($prepBlockLabel !== null && $projects->isEmpty())
                    <x-empty-state>Nothing is due on this prep block.</x-empty-state>
                @endif

                @foreach ($projects as $project)
                    <article
                        wire:key="project-{{ $project->id }}-{{ (int) $project->isDone() }}"
                        @class([
                            'rounded-tile border border-line p-3 dark:border-night-line',
                            'bg-card dark:bg-night-card' => ! $project->isDone(),
                            'bg-page dark:bg-night-page' => $project->isDone(),
                        ])
                    >
                        <div class="flex items-start gap-3">
                            <x-icon-dot :tone="$project->isDone() ? 'done' : 'prep'" :icon="$project->isDone() ? 'check' : 'knife'" size="40" />

                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                                    <h3 class="text-base font-semibold text-ink dark:text-night-ink">{{ $project->name }}</h3>
                                    <p class="text-sm {{ $project->isDone() ? 'font-semibold text-done-deep dark:text-night-done' : 'text-ink-soft dark:text-night-soft' }}">
                                        @if ($project->isDone())<x-icon name="check" />@endif
                                        {{ $project->status() }}
                                    </p>
                                </div>

                                <p class="mt-1 text-sm text-ink-soft dark:text-night-soft">{{ $project->makesLabel() }}.</p>

                                @if ($project->ingredientCount > 0)
                                    <p class="mt-1 text-sm text-ink-soft dark:text-night-soft">Its ingredients are on the list below.</p>
                                @endif

                                @if ($project->notYetNote($kitchenToday))
                                    <p class="mt-1 text-sm text-ink-soft dark:text-night-soft">{{ $project->notYetNote($kitchenToday) }}</p>
                                @endif
                            </div>
                        </div>

                        @if ($project->canBeDone($kitchenToday))
                            @if ($confirmingProject === $project->id)
                                <x-confirm-panel :title="$project->confirmation($kitchenToday)" tone="done">
                                    <x-button tone="primary" wire:click="markProjectDone({{ $project->id }})">
                                        Yes, it’s done<span class="sr-only">: {{ $project->name }}</span>
                                    </x-button>
                                    <x-button wire:click="cancelProjectDone">Not yet</x-button>
                                </x-confirm-panel>
                            @else
                                <div class="mt-3 flex">
                                    <x-button icon="check" wire:click="confirmProjectDone({{ $project->id }})">
                                        Done<span class="sr-only">: {{ $project->name }}</span>
                                    </x-button>
                                </div>
                            @endif
                        @endif
                    </article>
                @endforeach
            </div>
        </section>

        {{--
            The freezer stash counts (MM-12): every freezer meal in the vault, what is
            left, and a flag on the ones at or under the household's warning level.
            Beside the prep block, because a low count is what puts a project on it.
        --}}
        <section aria-labelledby="freezer-stash">
            <x-section-title icon="snowflake" id="freezer-stash">Freezer stash</x-section-title>

            <p class="mb-3 text-sm text-ink-soft dark:text-night-soft">
                {{ $lowThreshold > 0
                    ? 'Portions in the freezer, after the nights planned have taken theirs. Low means '.$lowThreshold.' '.Str::plural('portion', $lowThreshold).' or fewer, as set in Settings.'
                    : 'Portions in the freezer, after the nights planned have taken theirs. No warning level is set in Settings, so nothing is flagged low.' }}
            </p>

            @if ($stash === [])
                <x-empty-state>No freezer meals kept. Add them on the Kitchen page.</x-empty-state>
            @else
                <x-card :padded="false">
                    <ul class="divide-y divide-line dark:divide-night-line">
                        @foreach ($stash as $item)
                            <li wire:key="stash-{{ $loop->index }}" class="flex items-start gap-3 px-3 py-2.5">
                                <x-icon-dot :tone="$item->low ? 'prep' : 'thaw'" icon="snowflake" size="36" />

                                <div class="min-w-0 flex-1">
                                    <div class="flex items-baseline justify-between gap-3">
                                        <span class="text-base text-ink dark:text-night-ink">{{ $item->name }}</span>
                                        <span class="flex items-baseline gap-2 text-sm text-ink dark:text-night-ink">
                                            {{ $item->countLabel() }}
                                            @if ($item->low)
                                                <x-chip tone="prep" icon="alert-outline">Low</x-chip>
                                            @endif
                                        </span>
                                    </div>

                                    @if ($item->lowNote())
                                        <p class="mt-1 text-xs text-ink-soft dark:text-night-soft">{{ $item->lowNote() }}</p>
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </x-card>
            @endif
        </section>

        {{-- The list sits under the meals, because that is the order the household uses it in. --}}
        <section id="grocery-list" aria-labelledby="grocery-list-title" class="scroll-mt-20">
            <x-section-title icon="format-list-checks" id="grocery-list-title">Grocery list</x-section-title>

            <p class="mb-3 text-sm text-ink-soft dark:text-night-soft">
                Stand at the fridge and cross off what you already have. Both phones see the same ticks while they can reach the app (home wifi, or Tailscale).
            </p>

            <div class="space-y-3">
                @if ($changedAfterShopping)
                    <x-notice tone="prep" role="alert">
                        <span class="font-semibold">The plan changed after the shop.</span>
                        <span>This is not the list you carried round the shop:</span>
                        <span>something has been added or taken off since you shopped{{ $shopMoment === null ? '' : ' on '.$shopMoment->format('D j M') }}.</span>
                        <span>Anything still unticked may not be in the fridge.</span>
                    </x-notice>
                @endif

                @if ($list === null || $list->isEmpty())
                    <x-empty-state>
                        Nothing to buy for this window. A night off buys nothing, and a freezer meal was
                        shopped for weeks ago.
                    </x-empty-state>
                @else
                    {{-- One card per store section, in the order the household walks the store (MM-22). --}}
                    @foreach ($list->allSections() as $section)
                        <x-card as="section" :padded="false" class="overflow-hidden" wire:key="section-{{ $loop->index }}">
                            <h3 class="flex items-center gap-2 px-4 pb-1 pt-3 text-sm font-semibold uppercase tracking-wide text-ink-soft dark:text-night-soft">
                                @if ($section->name === GrocerySection::PANTRY_BASICS)
                                    <x-icon name="eye-outline" class="text-base" />
                                @else
                                    <x-icon name="cart-outline" class="text-base text-shop" />
                                @endif
                                <span data-grocery-section>
                                    {{ $section->name }}
                                    @if ($section->name === GrocerySection::PANTRY_BASICS)
                                        <span class="font-normal normal-case tracking-normal">(look, don’t buy)</span>
                                    @endif
                                </span>
                            </h3>

                            {{--
                                Two lines for one ingredient can sit side by side — a bag of tortillas
                                from the off-ramp and the eight the tacos want — because nothing
                                converts between units (MM-7). They are rendered as they come.
                            --}}
                            <ul class="divide-y divide-line dark:divide-night-line">
                                @foreach ($section->lines as $line)
                                    {{--
                                        Keyed on the tick as well as the line. Livewire patches the
                                        `checked` attribute, and a box the household has tapped keeps
                                        the state the browser gave it — so a line the other phone put
                                        back could still show crossed off, and the next tap would do
                                        the opposite of what it showed. A key that moves with the
                                        state makes the morph replace the box instead.
                                    --}}
                                    <li wire:key="line-{{ $line->id }}-{{ (int) $line->checked }}" @class(['bg-done/10' => $line->checked])>
                                        {{--
                                            The whole row is the tap target, 56px tall, the box 28px:
                                            at the fridge, one-handed (MM-37).
                                        --}}
                                        <label for="line-{{ $line->id }}" class="flex min-h-14 cursor-pointer items-center gap-3 px-4 py-2">
                                            {{--
                                                Crossing off and putting back are two actions, so what
                                                the household taps is what the request asks for: a phone
                                                a few seconds behind cannot un-cross a line the other
                                                phone just crossed off.
                                            --}}
                                            <input
                                                id="line-{{ $line->id }}"
                                                type="checkbox"
                                                wire:click="{{ $line->checked ? 'untick' : 'tick' }}({{ $line->id }})"
                                                @checked($line->checked)
                                                class="size-7 shrink-0 cursor-pointer rounded-md accent-done focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
                                            >

                                            <span class="min-w-0 flex-1">
                                                <span class="block text-base {{ $line->checked ? 'text-ink-soft dark:text-night-soft line-through' : 'text-ink dark:text-night-ink' }}">
                                                    {{ $line->describe() }}
                                                </span>

                                                @if ($line->mealsLabel())
                                                    <span class="block text-xs text-ink-soft dark:text-night-soft">{{ $line->mealsLabel() }}</span>
                                                @endif
                                            </span>

                                            @if ($line->checked)
                                                <x-icon name="check" class="text-xl text-done-deep dark:text-night-done" />
                                            @endif
                                        </label>
                                    </li>
                                @endforeach
                            </ul>
                        </x-card>
                    @endforeach
                @endif
            </div>
        </section>

        @if ($list !== null && ! $list->isEmpty())
            {{--
                Sticky at the bottom on a phone: at the fridge the list has to be
                reachable with a thumb from anywhere on the page, however many
                nights are above it.
            --}}
            <x-action-bar icon="format-list-checks">
                <x-slot:message>
                    <span class="font-semibold">{{ $list->checkedCount() }} of {{ $list->count() }} crossed off</span>
                </x-slot:message>

                <x-button as="a" href="#grocery-list" tone="primary" :block="false">
                    Go to the list
                </x-button>
            </x-action-bar>
        @endif
    @endif

    {{--
        The household's own clock, not config('app.timezone'): the app stores
        instants in UTC and renders them in kitchen time. It is on this page
        because it is the clock that decides which nights have gone by.
    --}}
    <p class="text-xs text-ink-soft dark:text-night-soft">
        Kitchen clock ({{ $kitchenTimeZone }}) —
        <span class="font-mono" data-testid="household-time">{{ $this->householdTime($kitchenTimeZone) }}</span>.
        A night is history once this clock is past it, so tonight is still yours to change.
    </p>
</div>
