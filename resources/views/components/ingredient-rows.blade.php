{{--
    The "what to buy for it" repeater, shared by the recipe editor and the
    kitchen-project editor (MM-15).

    Both bind to an `ingredients` property of the same shape
    (App\Livewire\Concerns\EditsIngredients), so the two screens cannot drift
    apart — which matters, because the grocery list merges what they produce into
    one table.

    One tinted block per ingredient (MM-38: the page's grey inside the card), with
    full-width controls, and the amount and unit side by side because they are read
    as one thing.

    `bulk` turns on the recipe editor's bulk mark (MM-28): "this row is a bulk
    pack, named like the row". A kitchen project has no packs, so it is off
    there. `bulkNotes` says what each marked row's mark does, and the first
    marked row of each pack carries its fridge life.
--}}
@props([
    'ingredients' => [],
    'sections' => [],
    'empty' => 'No ingredients yet.',
    'bulk' => false,
    'bulkNotes' => [],
    'defaultFridgeLife' => null,
])

<x-form.error field="ingredients" />

{{-- The sections already in use, so a typo cannot split one in two. --}}
<datalist id="store-sections">
    @foreach ($sections as $section)
        <option value="{{ $section }}"></option>
    @endforeach
</datalist>

@forelse ($ingredients as $index => $ingredient)
    <div wire:key="ingredient-{{ $index }}" class="rounded-tile bg-page p-3 dark:bg-night-page">
        <x-form.input
            field="ingredients.{{ $index }}.name"
            label="Ingredient"
            :value="$ingredient['name'] ?? ''"
            autocomplete="off"
            maxlength="120"
        />

        <div class="mt-3 grid grid-cols-2 gap-3">
            <x-form.input
                field="ingredients.{{ $index }}.quantity"
                label="Amount"
                type="number"
                inputmode="decimal"
                step="0.01"
                min="0"
                :value="$ingredient['quantity'] ?? ''"
            />

            <x-form.input
                field="ingredients.{{ $index }}.unit"
                label="Unit"
                :value="$ingredient['unit'] ?? ''"
                autocomplete="off"
                maxlength="40"
                placeholder="lb, g, can"
            />
        </div>

        @if ($ingredient['quantity_guessed'] ?? false)
            <x-notice tone="prep" compact class="mt-1">
                Amount guessed — check it.
            </x-notice>
        @endif

        <div class="mt-3">
            <x-form.input
                field="ingredients.{{ $index }}.store_section"
                label="Store section"
                :value="$ingredient['store_section'] ?? ''"
                autocomplete="off"
                maxlength="60"
                list="store-sections"
                placeholder="Produce, Meat, Dairy…"
            />
        </div>

        <div class="mt-2 flex items-center justify-between gap-2">
            <x-form.checkbox
                field="ingredients.{{ $index }}.pantry_basic"
                label="Something we probably already have"
                :checked="(bool) ($ingredient['pantry_basic'] ?? false)"
            />

            <x-button tone="danger" icon="close" wire:click="removeIngredient({{ $index }})" :block="false">
                Remove<span class="sr-only"> ingredient {{ $index + 1 }}</span>
            </x-button>
        </div>

        @if ($bulk)
            @php
                $marked = (bool) ($ingredient['bulk_pack'] ?? false);
                // Every row has one, so a screen reader hears which row it is.
                $bulkLabel = new \Illuminate\Support\HtmlString(
                    'Bulk pack: buy one and split it with another dinner<span class="sr-only"> (ingredient '.($index + 1).')</span>'
                );
            @endphp

            {{-- A raw split's colour is prep's (MM-30), as on the plan's split line. --}}
            <div @class(['mt-2', 'rounded-xl border border-prep/40 bg-card p-2 dark:bg-night-card' => $marked])>
                <x-form.checkbox
                    field="ingredients.{{ $index }}.bulk_pack"
                    :label="$bulkLabel"
                    :checked="$marked"
                    :live="true"
                />

                @if ($marked)
                    <p class="mt-1 text-sm text-ink-soft dark:text-night-soft">{{ $bulkNotes[$index] ?? '' }}</p>

                    {{-- The pack's own fridge life, on the first row of its name. --}}
                    @if (($ingredient['fridge_life_for'] ?? '') !== '')
                        <div class="mt-2 sm:w-56">
                            <x-form.input
                                field="ingredients.{{ $index }}.fridge_life_days"
                                label="Days the raw half keeps"
                                type="number"
                                inputmode="numeric"
                                min="{{ \App\Planning\BulkPack::SHORTEST_FRIDGE_LIFE_DAYS }}"
                                max="{{ \App\Planning\BulkPack::LONGEST_FRIDGE_LIFE_DAYS }}"
                                step="1"
                                :value="$ingredient['fridge_life_days'] ?? ''"
                                :hint="'Leave it empty for the Settings default, '.$defaultFridgeLife.' days.'"
                            />
                        </div>
                    @endif
                @endif
            </div>
        @endif
    </div>
@empty
    <x-empty-state>{{ $empty }}</x-empty-state>
@endforelse

<x-button icon="plus" wire:click="addIngredient">Add an ingredient</x-button>
