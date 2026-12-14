{{--
    The kid off-ramp inventory (MM-15), in the MM-30 look (MM-38).

    One list row per food, which opens in place to its fields and its Remove; one
    save for the lot (App\Livewire\Concerns\EditsRows).
--}}
<div class="space-y-6">
    <x-page-heading
        title="Kid foods"
        description="The guaranteed-safe backup items to keep stocked. These go on every grocery list, so the answer to “they won't eat it” is already in the house."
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
            message="These are added to the grocery list for every shop."
        />

        <x-row-group
            title="Always in the house"
            icon="human-child"
            description="How much to keep stocked, in the units you buy it in. If a recipe needs the same thing, it stays its own line on the list — a bag of tortillas and “8 count” are not the same shopping decision."
        >
            <x-slot:before>
                <x-form.error field="rows" />
            </x-slot:before>

            @foreach ($rows as $index => $row)
                @php($id = $row['id'] ?? null)
                <x-list-row
                    wire:key="kid-row-{{ $index }}-{{ $id ?? 'new' }}"
                    :title="filled($row['name'] ?? '') ? $row['name'] : 'New backup food'"
                    tone="kids"
                    icon="human-child"
                    :expanded="$this->isOpen($index, $row)"
                    :wire:click="$id === null ? null : 'toggleRow('.$id.')'"
                >
                    <x-slot:meta>
                        @if (filled($row['quantity'] ?? '') || filled($row['unit'] ?? ''))
                            <span>Keep {{ trim(($row['quantity'] ?? '').' '.($row['unit'] ?? '')) }}</span>
                        @else
                            <span>Not counted</span>
                        @endif
                    </x-slot:meta>

                    <x-form.input
                        field="rows.{{ $index }}.name"
                        label="Food"
                        :value="$row['name'] ?? ''"
                        autocomplete="off"
                        maxlength="120"
                        placeholder="Chicken nuggets"
                    />

                    <div class="grid grid-cols-2 gap-3">
                        <x-form.input
                            field="rows.{{ $index }}.quantity"
                            label="Amount"
                            type="number"
                            inputmode="decimal"
                            step="0.01"
                            min="0"
                            :value="$row['quantity'] ?? ''"
                        />

                        <x-form.input
                            field="rows.{{ $index }}.unit"
                            label="Unit"
                            :value="$row['unit'] ?? ''"
                            autocomplete="off"
                            maxlength="40"
                            placeholder="box, bag, loaf"
                        />
                    </div>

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
                            :title="'Take '.$row['name'].' off the list?'"
                            :warnings="['It stops being added to the grocery list. A list already out keeps the line it was built with until someone opens it again.']"
                            class="!mt-0"
                        >
                            <x-button tone="danger" wire:click="remove({{ $id }})">
                                Take it off
                            </x-button>

                            <x-button wire:click="cancelRemove">Keep it</x-button>
                        </x-confirm-panel>
                    @endif
                </x-list-row>
            @endforeach

            <x-slot:empty>
                <x-empty-state icon="human-child">
                    No backup foods yet. Add the handful of things the kids will always eat, so the
                    grocery list keeps them in stock.
                </x-empty-state>
            </x-slot:empty>

            <x-slot:footer>
                <x-button icon="plus" wire:click="addRow">Add a backup food</x-button>
            </x-slot:footer>
        </x-row-group>

        <x-save-bar label="Save kid foods" note="Added to every grocery list." />
    </form>
</div>
