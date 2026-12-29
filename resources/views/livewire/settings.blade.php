{{--
    The settings page (MM-4): every household value on one page, in the MM-30 look
    (MM-38).

    Built for a phone first: grouped cards of settings rows (x-row-group,
    x-settings-row: an icon circle, the label, the value's control), 44px tap
    targets, and Save in the sticky bar. The week is a row per night, the cook a
    chip in their colour and the time a second chip.
--}}
<div>
    <x-page-heading
        title="Settings"
        description="Every household value lives here, so changing the week never means changing code."
    />

    <form wire:submit="save" class="space-y-6 pb-4">
        <x-form.notices
            :saved="$saved"
            message="The next plan uses these settings. Dinners already planned stay as they are until someone re-plans or re-rolls them. The cooks’ names, the aisle order and the time beside a solo night’s dinner change on them straight away."
        />

        <x-row-group
            title="The cooks"
            icon="account-multiple"
            description="Who the two of you are. These names appear on the plan, in the reminders and in the week below."
        >
            <x-settings-row field="cookNames.me" label="Your name" icon="account" tone="me" width="w-36">
                <x-form.input bare field="cookNames.me" :value="$cookNames['me'] ?? ''" autocomplete="off" maxlength="40" />
            </x-settings-row>

            <x-settings-row field="cookNames.partner" label="Your partner's name" icon="account" tone="partner" width="w-36">
                <x-form.input bare field="cookNames.partner" :value="$cookNames['partner'] ?? ''" autocomplete="off" maxlength="40" />
            </x-settings-row>
        </x-row-group>

        <x-row-group
            title="The week"
            icon="calendar-week"
            description="The normal week: who cooks each night and how much time they have. A one-off change for a single date belongs on the plan page, not here."
        >
            <x-slot:before>
                <x-form.error field="schedule" />
            </x-slot:before>

            @php
                // The chip's colour follows the cook as it is picked, before the save:
                // Alpine swaps the classes, the server draws the first paint.
                $cookTints = [];
                $cookIcons = [];
                foreach (\App\Enums\CookAssignment::cases() as $case) {
                    $meaning = \App\View\Meaning::forCook($case);
                    $cookTints[$case->value] = $meaning->tint();
                    // Nobody is grey with no one in the circle (as on /plan, MM-37).
                    $cookIcons[$case->value] = [$case === \App\Enums\CookAssignment::Nobody ? 'account-off-outline' : $meaning->icon(), $meaning->text()];
                }
            @endphp

            @foreach ($this->nights() as $night)
                @php($cook = $schedule[$night->value]['cook'] ?? null)
                <div
                    wire:key="night-{{ $night->value }}"
                    class="px-3 py-2"
                    x-data="{ cook: @js($cook) }"
                    data-settings-row
                >
                    <div class="flex min-h-11 items-center gap-2">
                        <span class="w-11 shrink-0 font-bold text-ink dark:text-night-ink">
                            <span aria-hidden="true">{{ Str::substr($night->label(), 0, 3) }}</span>
                            <span class="sr-only">{{ $night->label() }}</span>
                        </span>

                        <div class="relative min-w-0 flex-1">
                            <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-lg">
                                @foreach ($cookIcons as $value => [$iconName, $iconColour])
                                    <x-icon
                                        :name="$iconName"
                                        class="{{ $iconColour }}"
                                        x-show="cook === {{ \Illuminate\Support\Js::from($value) }}"
                                        :style="$cook === $value ? null : 'display: none'"
                                    />
                                @endforeach
                            </span>
                            <x-form.select
                                bare
                                :chip="\App\View\Meaning::forCook(\App\Enums\CookAssignment::tryFrom((string) $cook) ?? \App\Enums\CookAssignment::Nobody)"
                                field="schedule.{{ $night->value }}.cook"
                                aria-label="Who cooks on {{ $night->label() }}"
                                :options="$this->cookOptions()"
                                :selected="$cook"
                                x-on:change="cook = $event.target.value"
                                x-bind:class="Object.fromEntries(Object.entries({{ \Illuminate\Support\Js::from($cookTints) }}).map(([value, tint]) => [tint, value === cook]))"
                            />
                            <span class="pointer-events-none absolute inset-y-0 right-2 flex items-center text-xl text-ink-soft dark:text-night-soft"><x-icon name="menu-down" /></span>
                        </div>

                        <div class="relative w-32 shrink-0">
                            <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-lg text-ink-soft dark:text-night-soft"><x-icon name="timer-outline" /></span>
                            <x-form.select
                                bare
                                chip="plain"
                                field="schedule.{{ $night->value }}.time_budget"
                                aria-label="How much time there is on {{ $night->label() }}"
                                :options="$this->weekTimeOptions()"
                                :selected="$schedule[$night->value]['time_budget'] ?? null"
                            />
                            <span class="pointer-events-none absolute inset-y-0 right-2 flex items-center text-xl text-ink-soft dark:text-night-soft"><x-icon name="menu-down" /></span>
                        </div>
                    </div>

                    <x-form.error field="schedule.{{ $night->value }}.cook" id="schedule-{{ $night->value }}-cook-error" />
                    <x-form.error field="schedule.{{ $night->value }}.time_budget" id="schedule-{{ $night->value }}-time_budget-error" />
                </div>
            @endforeach
        </x-row-group>

        <x-row-group
            title="Shopping days"
            icon="cart"
            description="A shopping day covers every night from the next day through to the next shop. With Sunday and Wednesday, Sunday covers Monday to Wednesday and Wednesday covers Thursday to Sunday."
        >
            <x-slot:before>
                @if ($this->shoppingSummary() !== '')
                    <p class="text-sm text-ink-soft dark:text-night-soft">
                        Right now: <span class="font-medium text-ink dark:text-night-ink">{{ $this->shoppingSummary() }}</span>
                    </p>
                @endif

                <x-form.error field="shoppingTimes" />
            </x-slot:before>

            @foreach ($shoppingTimes as $index => $window)
                <div
                    wire:key="shopping-{{ $index }}-{{ $window['weekday'] ?? 'none' }}"
                    class="flex items-start gap-2 px-3 py-2.5"
                    data-settings-row
                >
                    <x-icon-dot tone="shop" icon="cart" size="36" class="mt-1" />

                    <div class="min-w-0 flex-1">
                        <div class="flex gap-2">
                            <div class="min-w-0 flex-1">
                                <x-form.select
                                    bare
                                    field="shoppingTimes.{{ $index }}.weekday"
                                    aria-label="Shopping day {{ $index + 1 }}"
                                    :options="$this->weekdayOptions()"
                                    :selected="$window['weekday'] ?? null"
                                />
                            </div>

                            <div class="w-36 shrink-0">
                                <x-form.input
                                    bare
                                    field="shoppingTimes.{{ $index }}.time"
                                    aria-label="Time of shopping day {{ $index + 1 }}"
                                    type="time"
                                    :value="$window['time'] ?? ''"
                                />
                            </div>
                        </div>

                        <x-form.error field="shoppingTimes.{{ $index }}.weekday" id="shoppingTimes-{{ $index }}-weekday-error" />
                        <x-form.error field="shoppingTimes.{{ $index }}.time" id="shoppingTimes-{{ $index }}-time-error" />
                    </div>

                    <button
                        type="button"
                        wire:click="removeShoppingTime({{ $index }})"
                        class="grid min-h-11 min-w-11 shrink-0 place-items-center rounded-full text-xl text-ink-soft transition hover:bg-ink/5 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40 dark:text-night-soft dark:hover:bg-night-ink/10"
                    >
                        <x-icon name="close" />
                        <span class="sr-only">Remove shopping day {{ $index + 1 }}</span>
                    </button>
                </div>
            @endforeach

            <x-slot:empty>
                <x-empty-state icon="cart">
                    No shopping days. Add at least one: the plan is built around the shop.
                </x-empty-state>
            </x-slot:empty>

            <x-slot:footer>
                <x-button icon="plus" wire:click="addShoppingTime" :disabled="count($shoppingTimes) >= 7">
                    Add a shopping day
                </x-button>
            </x-slot:footer>
        </x-row-group>

        <x-row-group
            title="The prep block"
            icon="knife"
            description="The weekly kitchen block the week is built around: stock and sauces, beans soaked for Wednesday's chili, soups batched for the freezer."
        >
            <x-settings-row field="prepBlock.weekday" label="Day" icon="calendar" tone="prep" width="w-40">
                <x-form.select bare field="prepBlock.weekday" :options="$this->weekdayOptions()" :selected="$prepBlock['weekday'] ?? null" />
            </x-settings-row>

            <x-settings-row field="prepBlock.start" label="Starts" icon="clock-start" tone="prep">
                <x-form.input bare field="prepBlock.start" type="time" :value="$prepBlock['start'] ?? ''" />
            </x-settings-row>

            <x-settings-row field="prepBlock.end" label="Ends" icon="clock-end" tone="prep">
                <x-form.input bare field="prepBlock.end" type="time" :value="$prepBlock['end'] ?? ''" />
            </x-settings-row>
        </x-row-group>

        <x-row-group
            id="when-things-happen"
            title="When things happen"
            icon="clock-outline"
            description="Every time on this page is a time on the kitchen clock. The app stores instants in UTC and renders them in the zone below, so these stay right across a time change."
        >
            <x-settings-row field="timeZone" label="Time zone" icon="earth" hint="The clock the household reads, and the one the reminders fire on." stacked>
                <x-form.select bare field="timeZone" :options="$this->timeZoneOptions()" :selected="$timeZone" />
            </x-settings-row>

            <x-settings-row field="dinnerTime" label="Dinner" icon="silverware-fork-knife" tone="dinner" hint="When dinner lands on the table.">
                <x-form.input bare field="dinnerTime" type="time" :value="$dinnerTime" />
            </x-settings-row>

            <x-settings-row field="planPostTime" label="Plan goes out" icon="calendar-week" tone="shop" hint="The evening before each shopping day.">
                <x-form.input bare field="planPostTime" type="time" :value="$planPostTime" />
            </x-settings-row>

            <x-settings-row field="dailyDinnerReminderTime" label="Daily reminder" icon="bell-outline" tone="dinner" hint="Tonight's dinner, who is cooking, and the kid off-ramp, in Slack. Sent until dinner time.">
                <x-form.input bare field="dailyDinnerReminderTime" type="time" :value="$dailyDinnerReminderTime" />
            </x-settings-row>

            <x-settings-row field="prepReminderTime" label="Prep reminder" icon="water" tone="prep" hint="What to start ahead — soak, marinate, thaw — in Slack, up to this time the next day. Each start is said once, and late rather than never if this time moves past it.">
                <x-form.input bare field="prepReminderTime" type="time" :value="$prepReminderTime" />
            </x-settings-row>
        </x-row-group>

        {{-- MM-31: is Slack working, where it posts, and a test post. The token stays in .env. --}}
        <x-row-group
            id="slack"
            title="Slack"
            icon="slack"
            description="The plan and the reminders go to the household's Slack channel. The bot token that lets the app post lives in .env on the machine, not here, and this page never shows it."
        >
            @php($slack = $this->slackConnection())

            <div class="space-y-3 px-3 py-3">

            <div
                role="status"
                aria-live="polite"
                @if ($slack === null) wire:init="checkSlack" @endif
                @class([
                    'rounded-tile border px-4 py-3 text-sm text-ink dark:text-night-ink',
                    'border-line bg-page dark:border-night-line dark:bg-night-page' => $slack === null,
                    'border-done/40 bg-done/15' => $slack?->connected(),
                    'border-prep/40 bg-prep/15' => $slack !== null && ! $slack->connected(),
                ])
            >
                @if ($slack === null)
                    <p wire:loading.remove wire:target="checkSlack">The connection has not been checked yet.</p>
                    <p wire:loading wire:target="checkSlack">Asking Slack…</p>
                @else
                    <p class="font-medium">{{ $slack->headline }}</p>

                    @if ($slack->fix)
                        <p class="mt-1">{{ $slack->fix }}</p>
                    @endif

                    @if ($slack->envLine)
                        <code class="mt-2 block overflow-x-auto rounded-lg bg-card px-2 py-1 font-mono text-sm text-ink ring-1 ring-line dark:bg-night-card dark:text-night-ink dark:ring-night-line">{{ $slack->envLine }}</code>
                    @endif

                    @if ($slack->channelNote)
                        <p class="mt-1">{{ $slack->channelNote }}</p>
                    @endif
                @endif
            </div>

            <x-button icon="connection" wire:click="checkSlack" wire:loading.attr="disabled" wire:target="checkSlack">
                <span wire:loading.remove wire:target="checkSlack">Check connection</span>
                <span wire:loading wire:target="checkSlack">Checking…</span>
            </x-button>
            </div>

            <x-settings-row field="slackChannel" label="Channel" icon="pound" tone="primary" :hint="$this->slackChannelHint()" stacked>
                <x-form.input
                    bare
                    field="slackChannel"
                    :value="$slackChannel"
                    autocomplete="off"
                    autocapitalize="none"
                    spellcheck="false"
                    :placeholder="$this->slackChannelPlaceholder()"
                />
            </x-settings-row>

            <div class="space-y-2 px-3 py-3">
                <x-button icon="send-outline" wire:click="sendSlackTestPost" wire:loading.attr="disabled" wire:target="sendSlackTestPost">
                    <span wire:loading.remove wire:target="sendSlackTestPost">Send a test post</span>
                    <span wire:loading wire:target="sendSlackTestPost">Sending…</span>
                </x-button>

                @if ($slackTestPost)
                    <p
                        role="status"
                        @class([
                            'text-sm font-semibold',
                            'text-done-deep dark:text-night-done' => $slackTestPost['ok'],
                            'text-warn-deep dark:text-night-warn' => ! $slackTestPost['ok'],
                        ])
                    >{{ $slackTestPost['message'] }}</p>
                @endif

                <p class="text-xs text-ink-soft dark:text-night-soft">
                    Posts a short message to the saved channel, so you can see it land. It does not use up a plan post or a reminder.
                </p>
            </div>

            <p class="px-3 py-3 text-sm text-ink-soft dark:text-night-soft">
                When Slack hears from the app: {{ $this->slackTimings() }}
                <a href="#when-things-happen" class="font-semibold text-primary-deep underline underline-offset-2 dark:text-night-primary">Change the times under When things happen</a>.
            </p>
        </x-row-group>

        <x-row-group
            title="How dinners are picked"
            icon="dice-5-outline"
            description="The picker draws each dinner by chance, then leans it the way you set here."
        >
            <x-slot:before>
                <p class="text-sm text-ink-soft dark:text-night-soft">
                    Right now: <span class="font-medium text-ink dark:text-night-ink">{{ $this->pickerSummary() }}</span>
                </p>
            </x-slot:before>

            <x-settings-row
                field="varietyLookbackDays"
                label="Favourites come back round after about… (days)"
                icon="history"
                tone="dinner"
                width="w-24"
                hint="A dinner you just had is less likely to come up again, and a little more likely each day, until this many days have passed. 0 means it doesn’t matter what you had last week. Nothing repeats between one shop and the next either way."
            >
                <x-form.input bare field="varietyLookbackDays" type="number" inputmode="numeric" min="0" max="90" step="1" :value="$varietyLookbackDays" />
            </x-settings-row>

            <x-settings-row
                field="partnerSoloEffortCap"
                :label="'The most time '.$this->partnerName().' has on her own'"
                icon="account"
                tone="partner"
                width="w-40"
                :hint="'On a night '.$this->partnerName().' cooks alone, the picker only looks at recipes that fit in this, however much time the week gives the night. A solo night already planned keeps its dinner and shows the new time beside it. One where nothing fitted keeps the time it was judged against until the next plan tries it again.'"
            >
                <x-form.select bare field="partnerSoloEffortCap" :options="$this->timeBudgetOptions()" :selected="$partnerSoloEffortCap" />
            </x-settings-row>

            <x-settings-row
                field="rawSplitPreference"
                label="Prefer dinners that share a bulk pack (times as likely)"
                icon="call-split"
                tone="prep"
                width="w-24"
                hint="A dinner that would split a bulk pack with another on the same shop, while the raw half still keeps, gets this many times its usual chance. 1 means no preference. Whatever this says, a second half that would be past its fridge life is left out while anything else fits."
            >
                <x-form.input
                    bare
                    field="rawSplitPreference"
                    type="number"
                    inputmode="numeric"
                    :min="\App\Planning\PlanningRules::LEAST_RAW_SPLIT_PREFERENCE"
                    :max="\App\Planning\PlanningRules::MOST_RAW_SPLIT_PREFERENCE"
                    step="1"
                    :value="$rawSplitPreference"
                />
            </x-settings-row>

            <x-settings-row icon="snowflake" tone="thaw">
                <x-form.checkbox
                    field="freezerMealsOnSoloOrChaosNightsOnly"
                    :label="'Keep freezer meals for '.$this->partnerName().'’s solo nights and 15-minute nights'"
                    :checked="(bool) $freezerMealsOnSoloOrChaosNightsOnly"
                    hint="Untick it to let a freezer meal come up on any night. Picking one yourself on the plan page works either way."
                />
            </x-settings-row>
        </x-row-group>

        <x-row-group
            title="Planning rules"
            icon="tune-variant"
            description="The numbers the planner works to when it spaces out unhealthy dinners, pairs meals and watches the freezer."
        >
            <x-settings-row
                field="unhealthyDinnersInARow"
                label="Unhealthy dinners in a row"
                icon="hamburger"
                width="w-24"
                hint="How many are fine before the planner looks for something else. If nothing else fits the night, it still plans an unhealthy one. Dinners from the shop before and after count too, and a recipe that isn’t rated counts as medium. 0 turns this off."
            >
                <x-form.input
                    bare
                    field="unhealthyDinnersInARow"
                    type="number"
                    inputmode="numeric"
                    :min="\App\Planning\PlanningRules::LEAST_UNHEALTHY_DINNERS_IN_A_ROW"
                    :max="\App\Planning\PlanningRules::MOST_UNHEALTHY_DINNERS_IN_A_ROW"
                    step="1"
                    :value="$unhealthyDinnersInARow"
                />
            </x-settings-row>

            <x-settings-row
                field="rawSplitFridgeLifeDays"
                label="Raw-split fridge life (days)"
                icon="call-split"
                tone="prep"
                width="w-24"
                hint="How long the raw second half of a bulk pack keeps, counted from the shop. Past that, the plan says freeze it. An ingredient that records its own fridge life wins."
            >
                <x-form.input
                    bare
                    field="rawSplitFridgeLifeDays"
                    type="number"
                    inputmode="numeric"
                    :min="\App\Planning\BulkPack::SHORTEST_FRIDGE_LIFE_DAYS"
                    :max="\App\Planning\BulkPack::LONGEST_FRIDGE_LIFE_DAYS"
                    step="1"
                    :value="$rawSplitFridgeLifeDays"
                />
            </x-settings-row>

            <x-settings-row
                field="lowFreezerStashPortions"
                label="Low freezer stash (portions)"
                icon="snowflake-alert"
                tone="thaw"
                width="w-24"
                hint="Flag a freezer meal as low when it drops to this many portions, and put the kitchen project that makes it on the next prep block that is planned. Zero means never."
            >
                <x-form.input bare field="lowFreezerStashPortions" type="number" inputmode="numeric" min="0" max="99" step="1" :value="$lowFreezerStashPortions" />
            </x-settings-row>

            <x-settings-row
                field="defaultThawLeadTimeHours"
                label="Thaw time for a new freezer meal (hours)"
                icon="snowflake-melt"
                tone="thaw"
                width="w-24"
                hint="What a new freezer meal on the Kitchen page starts with. Each meal keeps its own thaw time, so changing this changes none of them. 0 means it goes straight in the pot."
            >
                <x-form.input
                    bare
                    field="defaultThawLeadTimeHours"
                    type="number"
                    inputmode="numeric"
                    min="0"
                    :max="\App\Reminders\AheadOfDinner::LONGEST_LEAD_HOURS"
                    step="1"
                    :value="$defaultThawLeadTimeHours"
                />
            </x-settings-row>
        </x-row-group>

        <x-row-group
            title="Your walk round the store"
            icon="walk"
            description="The grocery list’s sections in the order you meet them. A section you leave out still appears on the list, after these, A to Z. “Check you have” is always last."
        >
            <x-slot:before>
                <p class="text-sm text-ink-soft dark:text-night-soft">
                    Right now: <span class="font-medium text-ink dark:text-night-ink">{{ $this->storeWalkSummary() }}</span>
                </p>

                <x-form.error field="storeSectionOrder" />

                {{-- The sections already in use, so a typo cannot start a second aisle. --}}
                <datalist id="walk-sections">
                    @foreach ($this->sectionsInUse as $section)
                        <option value="{{ $section }}"></option>
                    @endforeach
                </datalist>
            </x-slot:before>

            @if ($storeSectionOrder !== [])
                <ol class="divide-y divide-line dark:divide-night-line">
                    @foreach ($storeSectionOrder as $index => $section)
                        <li wire:key="walk-{{ $index }}" class="flex items-start gap-1.5 px-3 py-2" data-settings-row>
                            <span class="mt-2 grid size-7 shrink-0 place-items-center rounded-full bg-shop/15 text-sm font-bold text-ink tabular-nums dark:text-night-ink" aria-hidden="true">{{ $index + 1 }}</span>

                            <div class="min-w-0 flex-1">
                                <x-form.input
                                    field="storeSectionOrder.{{ $index }}"
                                    :label="($index + 1).'.'"
                                    label-class="sr-only"
                                    :aria-label="'Section '.($index + 1).' of your walk'"
                                    :value="$section"
                                    list="walk-sections"
                                    autocomplete="off"
                                    maxlength="60"
                                    placeholder="A section, like Produce"
                                    class="!mt-0"
                                />
                            </div>

                            <button type="button" wire:click="moveStoreSection({{ $index }}, -1)" @disabled($index === 0) class="grid min-h-11 min-w-11 shrink-0 place-items-center rounded-full text-xl text-ink-soft transition hover:bg-ink/5 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40 disabled:cursor-not-allowed disabled:opacity-40 dark:text-night-soft dark:hover:bg-night-ink/10">
                                <x-icon name="chevron-up" />
                                <span class="sr-only">Up section {{ $index + 1 }}</span>
                            </button>

                            <button type="button" wire:click="moveStoreSection({{ $index }}, 1)" @disabled($index === count($storeSectionOrder) - 1) class="grid min-h-11 min-w-11 shrink-0 place-items-center rounded-full text-xl text-ink-soft transition hover:bg-ink/5 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40 disabled:cursor-not-allowed disabled:opacity-40 dark:text-night-soft dark:hover:bg-night-ink/10">
                                <x-icon name="chevron-down" />
                                <span class="sr-only">Down section {{ $index + 1 }}</span>
                            </button>

                            <button type="button" wire:click="removeStoreSection({{ $index }})" class="grid min-h-11 min-w-11 shrink-0 place-items-center rounded-full text-xl text-ink-soft transition hover:bg-ink/5 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40 disabled:cursor-not-allowed disabled:opacity-40 dark:text-night-soft dark:hover:bg-night-ink/10">
                                <x-icon name="close" />
                                <span class="sr-only">Remove section {{ $index + 1 }}</span>
                            </button>
                        </li>
                    @endforeach
                </ol>
            @endif

            <x-slot:footer>
                @php($unplaced = $this->unplacedSections())

                @if ($unplaced !== [])
                    <div class="rounded-tile border border-line bg-card p-3 dark:border-night-line dark:bg-night-card">
                        <p class="text-sm text-ink dark:text-night-ink">
                            <span class="font-medium">Not on your walk yet.</span>
                            Your recipes and kitchen projects use these, so the list shows them after your walk, A to Z. Tap one to put it at the end.
                        </p>

                        <div class="mt-3 flex flex-wrap gap-2">
                            @foreach ($unplaced as $section)
                                <x-button
                                    wire:key="unplaced-{{ $section }}"
                                    wire:click="addStoreSection({{ \Illuminate\Support\Js::from($section) }})"
                                    :block="false"
                                >
                                    Add {{ $section }}
                                </x-button>
                            @endforeach
                        </div>

                        <x-button wire:click="addEveryUnplacedSection" class="mt-3">
                            Add them all, A to Z
                        </x-button>
                    </div>
                @endif

                @if ($walkNote)
                    <p role="status" class="text-sm text-ink dark:text-night-ink">{{ $walkNote }}</p>
                @endif

                <x-button
                    wire:click="addStoreSection"
                    :disabled="count($storeSectionOrder) >= \App\Grocery\StoreWalk::MOST_SECTIONS"
                >
                    Add a section by name
                </x-button>

                <p class="text-xs text-ink-soft dark:text-night-soft">
                    The list already out is put in the new order straight away. Nothing on it is added, taken off or unticked.
                </p>
            </x-slot:footer>
        </x-row-group>

        <x-save-bar label="Save settings" note="Dinners already planned stay as they are." />
    </form>
</div>
