{{--
    The bulk packs a recipe can split, and how long the raw half keeps (MM-15), in
    the MM-30 look (MM-38).

    One list row per ingredient, which opens in place to its fields and its Remove;
    one save for the lot (App\Livewire\Concerns\EditsRows).
--}}
<div class="space-y-6">
    <x-page-heading
        title="Bulk ingredients"
        description="The shared packs worth buying whole: ground beef across the bulgogi and the tacos. Mark an ingredient as a bulk pack on the recipe's own page, and its pack is made or reused there."
    />

    <x-form.notices :saved="filled($status)" :message="$status" :heading="null" />

    {{--
        novalidate: a folded row keeps its fields (hidden), and a browser that finds a
        hidden field out of its min/max refuses the submit without a word, because it
        cannot show it. The server's rules say it in a sentence, and open the row.
    --}}
    <form wire:submit="save" class="space-y-6 pb-4" novalidate>
        <x-form.notices
            :saved="$saved"
            message="The planner pairs meals that split a pack whenever the second one still falls inside the fridge life."
        />

        <x-row-group
            title="The packs"
            icon="package-variant-closed"
            description="Leave the fridge life empty to use the household default from Settings, which is {{ $this->defaultFridgeLifeDays() }} days."
        >
            <x-slot:before>
                <x-form.error field="rows" />
            </x-slot:before>

            @foreach ($rows as $index => $row)
                @php($id = $row['id'] ?? null)
                <x-list-row
                    wire:key="bulk-row-{{ $index }}-{{ $id ?? 'new' }}"
                    :title="filled($row['name'] ?? '') ? $row['name'] : 'New bulk ingredient'"
                    tone="prep"
                    icon="package-variant-closed"
                    :expanded="$this->isOpen($index, $row)"
                    :wire:click="$id === null ? null : 'toggleRow('.$id.')'"
                >
                    <x-slot:meta>
                        <span class="inline-flex items-center gap-1">
                            <x-icon name="fridge-outline" />
                            @if (filled($row['fridge_life_days'] ?? ''))
                                {{ $row['fridge_life_days'] }} {{ Str::plural('day', (int) $row['fridge_life_days']) }} in the fridge
                            @else
                                {{ $this->defaultFridgeLifeDays() }} {{ Str::plural('day', $this->defaultFridgeLifeDays()) }} in the fridge, from Settings
                            @endif
                        </span>
                    </x-slot:meta>

                    <x-form.input
                        field="rows.{{ $index }}.name"
                        label="Name"
                        :value="$row['name'] ?? ''"
                        autocomplete="off"
                        maxlength="120"
                        placeholder="Ground beef"
                    />

                    <x-form.input
                        field="rows.{{ $index }}.fridge_life_days"
                        label="Fridge life (days)"
                        type="number"
                        inputmode="numeric"
                        :min="\App\Planning\BulkPack::SHORTEST_FRIDGE_LIFE_DAYS"
                        :max="\App\Planning\BulkPack::LONGEST_FRIDGE_LIFE_DAYS"
                        step="1"
                        :value="$row['fridge_life_days'] ?? ''"
                    />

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
                            :title="'Remove '.$row['name'].'?'"
                            :warnings="$this->removalWarnings()"
                            class="!mt-0"
                        >
                            <x-button tone="danger" wire:click="remove({{ $id }})">
                                Remove it
                            </x-button>

                            <x-button wire:click="cancelRemove">Keep it</x-button>
                        </x-confirm-panel>
                    @endif
                </x-list-row>
            @endforeach

            <x-slot:empty>
                <x-empty-state icon="package-variant-closed">
                    No bulk ingredients yet. Add the packs you buy whole and split across two meals.
                </x-empty-state>
            </x-slot:empty>

            <x-slot:footer>
                <x-button icon="plus" wire:click="addRow">Add a bulk ingredient</x-button>
            </x-slot:footer>
        </x-row-group>

        <x-save-bar label="Save bulk ingredients" note="Split notes and list labels on plans already out change straight away. Dinners already planned stay put until someone re-plans or re-rolls." />
    </form>

    <x-button tone="plain" icon="arrow-left" as="a" href="{{ route('recipes') }}" wire:navigate>Back to the recipes</x-button>
</div>
