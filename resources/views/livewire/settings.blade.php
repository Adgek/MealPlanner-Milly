{{--
    The settings page (MM-4): every household value on one page.

    Built for a phone first — one column of cards, full-width controls, 44px tap
    targets — and widened at `sm` for the kitchen tablet and a laptop.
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

        <x-settings-section
            title="The cooks"
            description="Who the two of you are. These names appear on the plan, in the reminders and in the week below."
        >
            <div class="grid gap-4 sm:grid-cols-2">
                <x-form.input
                    field="cookNames.me"
                    label="Your name"
                    :value="$cookNames['me'] ?? ''"
                    autocomplete="off"
                    maxlength="40"
                />

                <x-form.input
                    field="cookNames.partner"
                    label="Your partner's name"
                    :value="$cookNames['partner'] ?? ''"
                    autocomplete="off"
                    maxlength="40"
                />
            </div>
        </x-settings-section>

        <x-settings-section
            title="The week"
            description="The normal week: who cooks each night and how much time they have. A one-off change for a single date belongs on the plan page, not here."
        >
            <x-form.error field="schedule" />

            <div class="hidden text-xs font-medium uppercase tracking-wide text-ink-soft dark:text-night-soft sm:grid sm:grid-cols-[6rem_1fr_1fr] sm:gap-4">
                <span>Night</span>
                <span>Who cooks</span>
                <span>How much time</span>
            </div>

            <div class="space-y-3 sm:space-y-0">
                @foreach ($this->nights() as $night)
                    <div
                        wire:key="night-{{ $night->value }}"
                        class="rounded-tile border border-line dark:border-night-line p-3 sm:grid sm:grid-cols-[6rem_1fr_1fr] sm:items-center sm:gap-4 sm:rounded-none sm:border-0 sm:border-t sm:border-line sm:dark:border-night-line sm:p-0 sm:py-2"
                    >
                        <div class="mb-2 text-sm font-semibold text-ink dark:text-night-ink sm:mb-0 sm:font-medium">
                            {{ $night->label() }}
                        </div>

                        <div class="grid grid-cols-2 gap-2 sm:contents">
                            <x-form.select
                                field="schedule.{{ $night->value }}.cook"
                                label="Who cooks"
                                label-class="text-xs font-normal text-ink-soft dark:text-night-soft sm:sr-only"
                                aria-label="Who cooks on {{ $night->label() }}"
                                :options="$this->cookOptions()"
                                :selected="$schedule[$night->value]['cook'] ?? null"
                            />

                            <x-form.select
                                field="schedule.{{ $night->value }}.time_budget"
                                label="How much time"
                                label-class="text-xs font-normal text-ink-soft dark:text-night-soft sm:sr-only"
                                aria-label="How much time there is on {{ $night->label() }}"
                                :options="$this->timeBudgetOptions()"
                                :selected="$schedule[$night->value]['time_budget'] ?? null"
                            />
                        </div>
                    </div>
                @endforeach
            </div>
        </x-settings-section>

        <x-settings-section
            title="Shopping days"
            description="A shopping day covers every night from the next day through to the next shop. With Sunday and Wednesday, Sunday covers Monday to Wednesday and Wednesday covers Thursday to Sunday."
        >
            @if ($this->shoppingSummary() !== '')
                <p class="text-sm text-ink-soft dark:text-night-soft">
                    Right now: <span class="font-medium text-ink dark:text-night-ink">{{ $this->shoppingSummary() }}</span>
                </p>
            @endif

            <x-form.error field="shoppingTimes" />

            @forelse ($shoppingTimes as $index => $window)
                <div
                    wire:key="shopping-{{ $index }}-{{ $window['weekday'] ?? 'none' }}"
                    class="rounded-tile border border-line dark:border-night-line p-3 sm:flex sm:items-start sm:gap-3 sm:rounded-none sm:border-0 sm:border-t sm:border-line sm:dark:border-night-line sm:p-0 sm:pt-3"
                >
                    <div class="grid grid-cols-2 gap-3 sm:flex sm:flex-1 sm:gap-3">
                        <x-form.select
                            field="shoppingTimes.{{ $index }}.weekday"
                            label="Day"
                            aria-label="Shopping day {{ $index + 1 }}"
                            :options="$this->weekdayOptions()"
                            :selected="$window['weekday'] ?? null"
                            class="sm:w-48"
                        />

                        <x-form.input
                            field="shoppingTimes.{{ $index }}.time"
                            label="Time"
                            aria-label="Time of shopping day {{ $index + 1 }}"
                            type="time"
                            :value="$window['time'] ?? ''"
                            class="sm:w-40"
                        />
                    </div>

                    <x-button
                        wire:click="removeShoppingTime({{ $index }})"
                        class="mt-3 sm:mt-6"
                    >
                        Remove<span class="sr-only"> shopping day {{ $index + 1 }}</span>
                    </x-button>
                </div>
            @empty
                <x-empty-state>
                    No shopping days. Add at least one: the plan is built around the shop.
                </x-empty-state>
            @endforelse

            <x-button wire:click="addShoppingTime" :disabled="count($shoppingTimes) >= 7">
                Add a shopping day
            </x-button>
        </x-settings-section>

        <x-settings-section
            title="The prep block"
            description="The weekly kitchen block the week is built around: stock and sauces, beans soaked for Wednesday's chili, soups batched for the freezer."
        >
            <div class="grid gap-4 sm:grid-cols-3">
                <x-form.select
                    field="prepBlock.weekday"
                    label="Day"
                    :options="$this->weekdayOptions()"
                    :selected="$prepBlock['weekday'] ?? null"
                />

                <x-form.input
                    field="prepBlock.start"
                    label="Starts"
                    type="time"
                    :value="$prepBlock['start'] ?? ''"
                />

                <x-form.input
                    field="prepBlock.end"
                    label="Ends"
                    type="time"
                    :value="$prepBlock['end'] ?? ''"
                />
            </div>
        </x-settings-section>

        <x-settings-section
            id="when-things-happen"
            title="When things happen"
            description="Every time on this page is a time on the kitchen clock. The app stores instants in UTC and renders them in the zone below, so these stay right across a time change."
        >
            <x-form.select
                field="timeZone"
                label="Time zone"
                :options="$this->timeZoneOptions()"
                :selected="$timeZone"
                hint="The clock the household reads, and the one the reminders fire on."
            />

            <div class="grid gap-4 sm:grid-cols-2">
                <x-form.input
                    field="dinnerTime"
                    label="Dinner"
                    type="time"
                    :value="$dinnerTime"
                    hint="When dinner lands on the table."
                />

                <x-form.input
                    field="planPostTime"
                    label="Plan goes out"
                    type="time"
                    :value="$planPostTime"
                    hint="The evening before each shopping day."
                />

                <x-form.input
                    field="dailyDinnerReminderTime"
                    label="Daily reminder"
                    type="time"
                    :value="$dailyDinnerReminderTime"
                    hint="Tonight's dinner, who is cooking, and the kid off-ramp, in Slack. Sent until dinner time."
                />

                <x-form.input
                    field="prepReminderTime"
                    label="Prep reminder"
                    type="time"
                    :value="$prepReminderTime"
                    hint="What to start ahead — soak, marinate, thaw — in Slack, up to this time the next day. Each start is said once, and late rather than never if this time moves past it."
                />
            </div>
        </x-settings-section>

        {{-- MM-31: is Slack working, where it posts, and a test post. The token stays in .env. --}}
        <x-settings-section
            id="slack"
            title="Slack"
            description="The plan and the reminders go to the household's Slack channel. The bot token that lets the app post lives in .env on the machine, not here, and this page never shows it."
        >
            @php($slack = $this->slackConnection())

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

            <x-button wire:click="checkSlack" wire:loading.attr="disabled" wire:target="checkSlack">
                <span wire:loading.remove wire:target="checkSlack">Check connection</span>
                <span wire:loading wire:target="checkSlack">Checking…</span>
            </x-button>

            <x-form.input
                field="slackChannel"
                label="Channel"
                :value="$slackChannel"
                autocomplete="off"
                autocapitalize="none"
                spellcheck="false"
:placeholder="$this->slackChannelPlaceholder()"
                :hint="$this->slackChannelHint()"
            />

            <div class="space-y-2">
                <x-button wire:click="sendSlackTestPost" wire:loading.attr="disabled" wire:target="sendSlackTestPost">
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

            <p class="text-sm text-ink-soft dark:text-night-soft">
                When Slack hears from the app: {{ $this->slackTimings() }}
                <a href="#when-things-happen" class="font-semibold text-primary-deep underline underline-offset-2 dark:text-night-primary">Change the times under When things happen</a>.
            </p>
        </x-settings-section>

        <x-settings-section
            title="How dinners are picked"
            description="The picker draws each dinner by chance, then leans it the way you set here."
        >
            <p class="text-sm text-ink-soft dark:text-night-soft">
                Right now: <span class="font-medium text-ink dark:text-night-ink">{{ $this->pickerSummary() }}</span>
            </p>

            <div class="grid gap-4 sm:grid-cols-2">
                <x-form.input
                    field="varietyLookbackDays"
                    label="Favourites come back round after about… (days)"
                    type="number"
                    inputmode="numeric"
                    min="0"
                    max="90"
                    step="1"
                    :value="$varietyLookbackDays"
                    hint="A dinner you just had is less likely to come up again, and a little more likely each day, until this many days have passed. 0 means it doesn’t matter what you had last week. Nothing repeats between one shop and the next either way."
                />

                <x-form.select
                    field="partnerSoloEffortCap"
                    :label="'The most time '.$this->partnerName().' has on her own'"
                    :options="$this->timeBudgetOptions()"
                    :selected="$partnerSoloEffortCap"
                    :hint="'On a night '.$this->partnerName().' cooks alone, the picker only looks at recipes that fit in this, however much time the week gives the night. A solo night already planned keeps its dinner and shows the new time beside it. One where nothing fitted keeps the time it was judged against until the next plan tries it again.'"
                />
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <x-form.input
                    field="rawSplitPreference"
                    label="Prefer dinners that share a bulk pack (times as likely)"
                    type="number"
                    inputmode="numeric"
                    :min="\App\Planning\PlanningRules::LEAST_RAW_SPLIT_PREFERENCE"
                    :max="\App\Planning\PlanningRules::MOST_RAW_SPLIT_PREFERENCE"
                    step="1"
                    :value="$rawSplitPreference"
                    hint="A dinner that would split a bulk pack with another on the same shop, while the raw half still keeps, gets this many times its usual chance. 1 means no preference. Whatever this says, a second half that would be past its fridge life is left out while anything else fits."
                />
            </div>

            <x-form.checkbox
                field="freezerMealsOnSoloOrChaosNightsOnly"
                :label="'Keep freezer meals for '.$this->partnerName().'’s solo nights and 15-minute nights'"
                :checked="(bool) $freezerMealsOnSoloOrChaosNightsOnly"
                hint="Untick it to let a freezer meal come up on any night. Picking one yourself on the plan page works either way."
            />
        </x-settings-section>

        <x-settings-section
            title="Planning rules"
            description="The numbers the planner works to when it pairs meals and watches the freezer."
        >
            <div class="grid gap-4 sm:grid-cols-2">
                <x-form.input
                    field="rawSplitFridgeLifeDays"
                    label="Raw-split fridge life (days)"
                    type="number"
                    inputmode="numeric"
                    :min="\App\Planning\BulkPack::SHORTEST_FRIDGE_LIFE_DAYS"
                    :max="\App\Planning\BulkPack::LONGEST_FRIDGE_LIFE_DAYS"
                    step="1"
                    :value="$rawSplitFridgeLifeDays"
                    hint="How long the raw second half of a bulk pack keeps, counted from the shop. Past that, the plan says freeze it. An ingredient that records its own fridge life wins."
                />

                <x-form.input
                    field="lowFreezerStashPortions"
                    label="Low freezer stash (portions)"
                    type="number"
                    inputmode="numeric"
                    min="0"
                    max="99"
                    step="1"
                    :value="$lowFreezerStashPortions"
                    hint="Flag a freezer meal as low when it drops to this many portions, and put the kitchen project that makes it on the next prep block that is planned. Zero means never."
                />

                <x-form.input
                    field="defaultThawLeadTimeHours"
                    label="Thaw time for a new freezer meal (hours)"
                    type="number"
                    inputmode="numeric"
                    min="0"
                    :max="\App\Reminders\AheadOfDinner::LONGEST_LEAD_HOURS"
                    step="1"
                    :value="$defaultThawLeadTimeHours"
                    hint="What a new freezer meal on the Kitchen page starts with. Each meal keeps its own thaw time, so changing this changes none of them. 0 means it goes straight in the pot."
                />
            </div>
        </x-settings-section>

        <x-settings-section
            title="Your walk round the store"
            description="The grocery list’s sections in the order you meet them. A section you leave out still appears on the list, after these, A to Z. “Check you have” is always last."
        >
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

            @if ($storeSectionOrder !== [])
                <ol class="space-y-3">
                    @foreach ($storeSectionOrder as $index => $section)
                        <li
                            wire:key="walk-{{ $index }}"
                            class="rounded-tile border border-line dark:border-night-line p-3 sm:flex sm:items-start sm:gap-3"
                        >
                            <div class="sm:flex-1">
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
                                />
                            </div>

                            <div class="mt-3 grid grid-cols-3 gap-2 sm:mt-1 sm:flex sm:gap-2">
                                <x-button
                                    wire:click="moveStoreSection({{ $index }}, -1)"
                                    :disabled="$index === 0"
                                    :block="false"
                                    class="w-full sm:w-auto"
                                >
                                    Up<span class="sr-only"> section {{ $index + 1 }}</span>
                                </x-button>

                                <x-button
                                    wire:click="moveStoreSection({{ $index }}, 1)"
                                    :disabled="$index === count($storeSectionOrder) - 1"
                                    :block="false"
                                    class="w-full sm:w-auto"
                                >
                                    Down<span class="sr-only"> section {{ $index + 1 }}</span>
                                </x-button>

                                <x-button
                                    wire:click="removeStoreSection({{ $index }})"
                                    :block="false"
                                    class="w-full sm:w-auto"
                                >
                                    Remove<span class="sr-only"> section {{ $index + 1 }}</span>
                                </x-button>
                            </div>
                        </li>
                    @endforeach
                </ol>
            @endif

            @php($unplaced = $this->unplacedSections())

            @if ($unplaced !== [])
                <div class="rounded-lg bg-page dark:bg-night-page p-3">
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
        </x-settings-section>

        <x-save-bar label="Save settings" note="Dinners already planned stay as they are." />
    </form>
</div>
