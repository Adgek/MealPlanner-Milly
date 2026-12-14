{{--
    The kitchen (MM-15): the recurring projects, and the freezer stash they fill,
    in the MM-30 look (MM-38).

    Phone first. Every project, stash meal and retired meal is a list row. A
    project's row opens its own page, because it carries an ingredients list, and
    its Remove is there. The stash counts are the thing that changes most often, so
    a stash row opens in place to its fields, its Remove under them, with one save
    for the lot (App\Livewire\Concerns\EditsRows).
--}}
<div class="space-y-6">
    <x-page-heading
        title="Kitchen"
        description="What you make ahead, and what is in the freezer because of it. A chaos night or a solo night pulls a portion out of here."
    />

    <x-form.notices :saved="filled($status)" :message="$status" :heading="null" />

    <x-row-group
        title="Kitchen projects"
        icon="knife"
        description="Things you do on an “every X days” cadence: stock, sauces, hummus, a big batch of soup. A project that has never been done is due now."
    >
        @foreach ($projects as $project)
            <x-list-row
                wire:key="project-{{ $project->id }}"
                :href="route('kitchen.projects.edit', $project)"
                wire:navigate
                :title="$project->name"
                tone="prep"
                icon="knife"
            >
                <x-slot:meta>
                    <span class="inline-flex items-center gap-1">
                        <x-icon name="calendar-sync" />
                        Every {{ $project->every_days }} {{ Str::plural('day', $project->every_days) }}
                    </span>
                    <span class="font-semibold text-ink dark:text-night-ink">{{ $this->dueLabel($project) }}</span>
                    <span class="basis-full">
                        {{ $this->producesLabel($project) }}
                        &middot;
                        {{ $project->ingredients_count }} {{ Str::plural('ingredient', $project->ingredients_count) }}
                        @if ($project->last_done_on)
                            &middot; last done {{ $project->last_done_on->format('D j M') }}
                        @else
                            &middot; never done
                        @endif
                    </span>
                </x-slot:meta>
            </x-list-row>
        @endforeach

        <x-slot:empty>
            <x-empty-state icon="knife">
                No kitchen projects yet. Add the things you batch ahead — they are what keeps the
                freezer stocked for a solo night.
            </x-empty-state>
        </x-slot:empty>

        <x-slot:footer>
            <x-button icon="plus" as="a" href="{{ route('kitchen.projects.new') }}" wire:navigate>
                Add a kitchen project
            </x-button>
        </x-slot:footer>
    </x-row-group>

    {{--
        novalidate: a folded row keeps its fields (hidden), and a browser that finds a
        hidden field out of its min/max refuses the submit without a word, because it
        cannot show it. The server's rules say it in a sentence, and open the row.
    --}}
    <form wire:submit="save" class="space-y-6 pb-4" novalidate>
        <x-form.notices
            :saved="$saved"
            message="The planner spends a portion when it plans a freezer meal, and puts it back if the night is re-rolled."
        />

        <x-row-group
            title="Freezer stash"
            icon="snowflake"
            description="The 80%-prepped meals and how many portions are left. This is the only thing the app counts, so keep it honest: zero is fine and means you know the meal but have none right now."
        >
            <x-slot:before>
                <x-form.error field="rows" />
            </x-slot:before>

            @foreach ($rows as $index => $row)
                @php($id = $row['id'] ?? null)
                @php($portions = (int) ($row['portions_left'] ?? 0))
                <x-list-row
                    wire:key="stash-row-{{ $index }}-{{ $id ?? 'new' }}"
                    :title="filled($row['name'] ?? '') ? $row['name'] : 'New freezer meal'"
                    tone="thaw"
                    icon="snowflake"
                    :expanded="$this->isOpen($index, $row)"
                    :wire:click="$id === null ? null : 'toggleRow('.$id.')'"
                >
                    <x-slot:meta>
                        <span class="tabular-nums">{{ $row['portions_left'] ?? '' }} {{ Str::plural('portion', $portions) }}</span>
                            <span class="inline-flex items-center gap-1">
                            <x-icon name="snowflake-melt" class="text-thaw" />
                            thaw {{ $row['thaw_lead_time_hours'] ?? '' }} h
                        </span>
                    </x-slot:meta>

                    <x-form.input
                        field="rows.{{ $index }}.name"
                        label="Freezer meal"
                        :value="$row['name'] ?? ''"
                        autocomplete="off"
                        maxlength="120"
                        placeholder="Frozen minestrone"
                    />

                    <div class="grid grid-cols-2 gap-3">
                        <x-form.input
                            field="rows.{{ $index }}.portions_left"
                            label="Portions left"
                            type="number"
                            inputmode="numeric"
                            min="0"
                            max="99"
                            step="1"
                            :value="$row['portions_left'] ?? ''"
                        />

                        <x-form.input
                            field="rows.{{ $index }}.thaw_lead_time_hours"
                            label="Thaw hours"
                            type="number"
                            inputmode="numeric"
                            min="0"
                            :max="\App\Reminders\AheadOfDinner::LONGEST_LEAD_HOURS"
                            step="1"
                            :value="$row['thaw_lead_time_hours'] ?? ''"
                        />
                    </div>

                    <x-form.textarea
                        field="rows.{{ $index }}.kid_off_ramp"
                        label="Kid off-ramp"
                        rows="2"
                        hint="How to serve it to the kids. Shown with the dinner reminder."
                    >{{ $row['kid_off_ramp'] ?? '' }}</x-form.textarea>

                    @if ($id === null)
                        <x-button tone="danger" icon="close" wire:click="dropRow({{ $index }})">
                            Remove<span class="sr-only"> the new row</span>
                        </x-button>
                    @elseif ($removing !== $id)
                        <x-button tone="danger" icon="delete-outline" wire:click="confirmRemove({{ $id }})">
                            Remove<span class="sr-only"> {{ $row['name'] }}</span>
                        </x-button>
                    @else
                        <x-confirm-panel
                            :title="'Remove '.$row['name'].' from the stash?'"
                            :warnings="$this->usage()?->warnings() ?? []"
                            class="!mt-0"
                        >
                            <x-button tone="danger" wire:click="retire({{ $id }})">
                                Take it out of the stash
                            </x-button>

                            @if ($this->usage()?->canBeDeletedForGood())
                                <x-button tone="danger" wire:click="deleteForGood({{ $id }})">
                                    Delete it for good
                                </x-button>
                            @endif

                            <x-button wire:click="cancelRemove">Keep it</x-button>

                            @unless ($this->usage()?->canBeDeletedForGood())
                                <p class="text-sm font-medium text-ink sm:basis-full dark:text-night-ink">
                                    There is no "delete for good" here.
                                    {{ $this->usage()?->whyItCannotBeDeleted() }}
                                    Out of the stash, it stops being planned and everything else stays true.
                                </p>
                            @endunless
                        </x-confirm-panel>
                    @endif
                </x-list-row>
            @endforeach

            <x-slot:empty>
                <x-empty-state icon="snowflake">
                    Nothing in the freezer yet. Add the meals you batch ahead, so a chaos night has
                    something to pull out.
                </x-empty-state>
            </x-slot:empty>

            <x-slot:footer>
                <x-button icon="plus" wire:click="addRow">Add a freezer meal</x-button>
            </x-slot:footer>
        </x-row-group>

        <x-save-bar label="Save the stash" note="The counts are what the planner spends." />
    </form>

    @if ($retiredStash->isNotEmpty())
        <x-row-group
            title="Out of the stash"
            icon="archive-outline"
            description="Kept, but never planned. The nights these were eaten on are untouched, and so is the count — bring one back and the picker can plan it again."
        >
            @foreach ($retiredStash as $item)
                @php($retiredOpen = in_array($item->id, $open, true) || $removing === $item->id)
                <x-list-row
                    wire:key="retired-stash-{{ $item->id }}"
                    :title="$item->name"
                    icon="snowflake"
                    :expanded="$retiredOpen"
                    wire:click="toggleRow({{ $item->id }})"
                >
                    <x-slot:meta>
                        {{ $item->portions_left }} {{ Str::plural('portion', $item->portions_left) }} still counted
                    </x-slot:meta>

                    <x-slot:trailing>
                        <x-button wire:click="bringBack({{ $item->id }})" icon="undo" :block="false" class="!px-3">
                            Bring back<span class="sr-only"> {{ $item->name }}</span>
                        </x-button>
                    </x-slot:trailing>

                    @if ($removing !== $item->id)
                        <x-button tone="danger" icon="delete-outline" wire:click="confirmRemove({{ $item->id }})">
                            Delete<span class="sr-only"> {{ $item->name }}</span>
                        </x-button>
                    @else
                        <x-confirm-panel
                            :title="'Delete '.$item->name.' for good?'"
                            :warnings="$this->usage()?->warnings() ?? []"
                            class="!mt-0"
                        >
                            @if ($this->usage()?->canBeDeletedForGood())
                                <x-button tone="danger" wire:click="deleteForGood({{ $item->id }})">
                                    Delete it for good
                                </x-button>
                            @else
                                <p class="text-sm font-medium text-ink sm:basis-full dark:text-night-ink">
                                    It cannot be deleted. {{ $this->usage()?->whyItCannotBeDeleted() }}
                                    Leaving it out of the stash keeps all of that true.
                                </p>
                            @endif

                            <x-button wire:click="cancelRemove">Keep it</x-button>
                        </x-confirm-panel>
                    @endif
                </x-list-row>
            @endforeach
        </x-row-group>
    @endif
</div>
