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
        the first.
    --}}
    <nav aria-label="Shopping window" class="flex flex-col gap-2 sm:flex-row">
        @foreach ($windows as $date => $tab)
            <x-button
                wire:key="window-{{ $date }}"
                :tone="$date === $shoppingDate ? 'primary' : 'secondary'"
                :aria-current="$date === $shoppingDate ? 'true' : null"
                wire:click="show('{{ $date }}')"
            >
                {{ $tab['label'] }}: {{ $tab['window']->label() }}
            </x-button>
        @endforeach
    </nav>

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
        <x-settings-section
            title="The nights"
            :description="'Shopping '.$shopping.'. Until you shop you can change any night — and after it, any night that has not gone by.'"
        >
            @forelse ($cards as $card)
                <article
                    wire:key="night-{{ $card->id }}"
                    class="rounded-tile border border-line dark:border-night-line p-3 {{ $card->isReadOnly() ? 'bg-page dark:bg-night-page' : '' }}"
                >
                    <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                        <h3 class="text-base font-semibold text-ink dark:text-night-ink">{{ $card->date }}</h3>

                        {{--
                            Who cooks, under the household's own name for them (MM-4), and
                            the time the picker allowed — capped on her solo nights (MM-20).
                        --}}
                        <p class="text-sm text-ink-soft dark:text-night-soft">{{ $card->cookAndTime() }}</p>
                    </div>

                    @if ($card->badges() !== [])
                        <p class="mt-1 flex flex-wrap gap-1">
                            @foreach ($card->badges() as $badge)
                                <x-chip>{{ $badge }}</x-chip>
                            @endforeach
                        </p>
                    @endif

                    <p class="mt-2 text-base font-medium text-ink dark:text-night-ink">{{ $card->dinner }}</p>

                    {{-- The planner talking. The household's own reason is further down, as theirs (MM-20). --}}
                    @if ($card->explanation)
                        <p class="mt-1 text-sm text-ink-soft dark:text-night-soft">{{ $card->explanation }}</p>
                    @endif

                    @if ($card->deadEndAdvice())
                        <p class="mt-1 text-sm text-ink-soft dark:text-night-soft">{{ $card->deadEndAdvice() }}</p>
                    @endif

                    {{-- A dinner the household removed from the vault, kept by a lock (MM-15). --}}
                    @if ($card->retirementNote())
                        <x-notice tone="prep" compact class="mt-1">{{ $card->retirementNote() }}</x-notice>
                    @endif

                    @if ($card->kidOffRamp)
                        <p class="mt-2 text-sm text-ink dark:text-night-ink">
                            <span class="font-medium">Kids:</span> {{ $card->kidOffRamp }}
                        </p>
                    @endif

                    @if ($card->householdNote())
                        <p class="mt-1 text-sm text-ink-soft dark:text-night-soft">{{ $card->householdNote() }}</p>
                    @endif

                    @if ($card->isReadOnly())
                        <p class="mt-2 text-xs text-ink-soft dark:text-night-soft">
                            This night has gone by, so it is the record of what was cooked. Nothing here changes it.
                        </p>
                    @else
                        {{--
                            Two groups, 16px apart. Re-roll is the one control that changes
                            what is for dinner and it has no undo, so it is not a mis-tap
                            away from the others: on a phone the buttons stack, and it sits
                            last, below the gap, where a thumb that misses lands on nothing.
                        --}}
                        <div class="mt-3 space-y-4">
                        <div class="flex flex-col gap-2 sm:flex-row sm:flex-wrap">
                            @if ($card->canLock())
                                <x-button wire:click="lock({{ $card->id }})">
                                    Lock<span class="sr-only"> {{ $card->date }}</span>
                                </x-button>
                            @endif

                            @if ($card->canUnlock())
                                <x-button wire:click="unlock({{ $card->id }})">
                                    Unlock<span class="sr-only"> {{ $card->date }}</span>
                                </x-button>
                            @endif

                            @if ($changing === $card->id)
                                <x-button wire:click="closeChanges">
                                    Done<span class="sr-only"> changing {{ $card->date }}</span>
                                </x-button>
                            @else
                                <x-button wire:click="change({{ $card->id }})">
                                    Change this night<span class="sr-only">: {{ $card->date }}</span>
                                </x-button>
                            @endif
                        </div>

                        @if ($card->canReroll())
                            <div class="flex">
                                <x-button wire:click="reroll({{ $card->id }})">
                                    Re-roll<span class="sr-only"> {{ $card->date }}</span>
                                </x-button>
                            </div>
                        @endif
                        </div>

                        @if ($changing === $card->id)
                            <div
                                role="group"
                                aria-label="Change {{ $card->date }}"
                                class="mt-3 space-y-3 rounded-tile border border-line dark:border-night-line bg-page dark:bg-night-page p-3"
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
                    @endif
                </article>
            @empty
                <x-empty-state>
                    No nights left in this window: every one of them has been cooked.
                </x-empty-state>
            @endforelse
        </x-settings-section>

        {{--
            The kitchen projects on this window's prep block (MM-12). Under the
            nights and over the list, because their ingredients are on the list:
            this says what those lines are for. "Done" asks first, in the page.
        --}}
        <x-settings-section
            title="Prep block"
            :description="$prepBlockLabel === null
                ? $nextPrepBlock
                : $prepBlockLabel.' Kitchen projects that come due go on it, and what they need goes on this shop’s list.'"
        >
            @if ($prepBlockLabel !== null && $projects->isEmpty())
                <x-empty-state>Nothing is due on this prep block.</x-empty-state>
            @endif

            @foreach ($projects as $project)
                <article
                    wire:key="project-{{ $project->id }}-{{ (int) $project->isDone() }}"
                    class="rounded-tile border border-line dark:border-night-line p-3 {{ $project->isDone() ? 'bg-page dark:bg-night-page' : '' }}"
                >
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
                                <x-button wire:click="confirmProjectDone({{ $project->id }})">
                                    Done<span class="sr-only">: {{ $project->name }}</span>
                                </x-button>
                            </div>
                        @endif
                    @endif
                </article>
            @endforeach
        </x-settings-section>

        {{--
            The freezer stash counts (MM-12): every freezer meal in the vault, what is
            left, and a flag on the ones at or under the household's warning level.
            Beside the prep block, because a low count is what puts a project on it.
        --}}
        <x-settings-section
            title="Freezer stash"
            :description="$lowThreshold > 0
                ? 'Portions in the freezer, after the nights planned have taken theirs. Low means '.$lowThreshold.' '.Str::plural('portion', $lowThreshold).' or fewer, as set in Settings.'
                : 'Portions in the freezer, after the nights planned have taken theirs. No warning level is set in Settings, so nothing is flagged low.'"
        >
            @if ($stash === [])
                <x-empty-state>No freezer meals kept. Add them on the Kitchen page.</x-empty-state>
            @else
                <ul class="divide-y divide-line dark:divide-night-line">
                    @foreach ($stash as $item)
                        <li wire:key="stash-{{ $loop->index }}" class="py-2">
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
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-settings-section>

        {{-- The list sits under the meals, because that is the order the household uses it in. --}}
        <div id="grocery-list" class="scroll-mt-20">
            <x-settings-section
                title="Grocery list"
                description="Stand at the fridge and cross off what you already have. Both phones see the same ticks while they can reach the app (home wifi, or Tailscale)."
            >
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
                    @foreach ($list->allSections() as $section)
                        <section wire:key="section-{{ $loop->index }}">
                            <h3 class="text-sm font-semibold uppercase tracking-wide text-ink-soft dark:text-night-soft">
                                {{ $section->name }}
                                @if ($section->name === GrocerySection::PANTRY_BASICS)
                                    <span class="font-normal normal-case tracking-normal">(look, don’t buy)</span>
                                @endif
                            </h3>

                            {{--
                                Two lines for one ingredient can sit side by side — a bag of tortillas
                                from the off-ramp and the eight the tacos want — because nothing
                                converts between units (MM-7). They are rendered as they come.
                            --}}
                            <ul class="mt-1 divide-y divide-line dark:divide-night-line">
                                @foreach ($section->lines as $line)
                                    {{--
                                        Keyed on the tick as well as the line. Livewire patches the
                                        `checked` attribute, and a box the household has tapped keeps
                                        the state the browser gave it — so a line the other phone put
                                        back could still show crossed off, and the next tap would do
                                        the opposite of what it showed. A key that moves with the
                                        state makes the morph replace the box instead.
                                    --}}
                                    <li wire:key="line-{{ $line->id }}-{{ (int) $line->checked }}">
                                        <label for="line-{{ $line->id }}" class="flex min-h-11 items-center gap-3 py-1">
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
                                                class="size-6 shrink-0 rounded accent-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
                                            >

                                            <span class="min-w-0">
                                                <span class="block text-base {{ $line->checked ? 'text-ink-soft dark:text-night-soft line-through' : 'text-ink dark:text-night-ink' }}">
                                                    {{ $line->describe() }}
                                                </span>

                                                @if ($line->mealsLabel())
                                                    <span class="block text-xs text-ink-soft dark:text-night-soft">{{ $line->mealsLabel() }}</span>
                                                @endif
                                            </span>
                                        </label>
                                    </li>
                                @endforeach
                            </ul>
                        </section>
                    @endforeach
                @endif
            </x-settings-section>
        </div>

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
