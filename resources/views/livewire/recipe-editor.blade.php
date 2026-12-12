{{--
    One recipe, every field (MM-15).

    Phone first: a single column of cards, each ingredient and prep step its own
    bordered block with full-width controls, and the save button sticky at the
    bottom so a long recipe never has to be scrolled to be saved.
--}}
<div>
    <x-page-heading
        :title="$recipeId === null ? 'Add a recipe' : 'Edit '.($name !== '' ? $name : 'recipe')"
        description="What the picker matches against, what the grocery list buys, and what the reminders say."
    />

    <form wire:submit="save" class="space-y-6 pb-4">
        <x-form.notices :saved="filled($status) && ! $errors->any()" :message="$status" :heading="null" />

        @if ($toCheck !== [])
            <div role="status" class="rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                <span class="font-medium">The recipe file left these for you:</span>
                {{ \App\Vault\RecipeFile\RecipeFileSaved::fieldList($toCheck) }}. They are marked below.
                Fill them in and save: until then the picker leaves this recipe out. Saving counts as checked.
            </div>
        @endif

        @if ($retired)
            <div role="status" class="rounded-lg border border-stone-300 bg-stone-50 px-4 py-3 text-sm text-stone-700">
                This recipe is out of the vault, so the picker will not choose it. Editing it is
                fine — bring it back from the recipe list when you want it planned again.
            </div>
        @endif

        <x-settings-section
            title="The recipe"
            description="The three things the picker needs to match a recipe to a night."
        >
            <x-form.input
                field="name"
                label="Name"
                :value="$name"
                autocomplete="off"
                maxlength="120"
                hint="What you call it in the kitchen. It appears on the plan, in the Slack post and on the dashboard."
            />

            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <x-form.select
                        field="cookableBy"
                        label="Who can cook it"
                        :options="$this->cookableByOptions()"
                        :selected="$cookableBy"
                        hint="A recipe tagged for one person is never handed to the other on a solo night."
                    />
                    @if ($this->waitsForYou('cookable_by'))
                        <p class="mt-1 rounded-md bg-amber-50 px-2 py-1 text-sm font-medium text-amber-900">Who can cook it — the file could not know this.</p>
                    @endif
                </div>

                <div>
                    <x-form.select
                        field="effortTier"
                        label="How much cooking"
                        :options="$this->effortTierOptions()"
                        :selected="$effortTier"
                        hint="Matched against how much time the night has. A 15-minute meal is fine on a long night; the reverse is not."
                    />
                    @if ($this->waitsForYou('effort_tier'))
                        <p class="mt-1 rounded-md bg-amber-50 px-2 py-1 text-sm font-medium text-amber-900">How much cooking — the file could not know this.</p>
                    @endif
                </div>
            </div>

            <div>
                <x-form.textarea
                    field="kidOffRamp"
                    label="Kid off-ramp"
                    rows="3"
                    hint="How to adapt it for the kids: what to pull out early, what to leave off. Shown with the dinner reminder."
                >{{ $kidOffRamp }}</x-form.textarea>
                @if ($this->waitsForYou('kid_off_ramp'))
                    <p class="mt-1 rounded-md bg-amber-50 px-2 py-1 text-sm font-medium text-amber-900">Kid off-ramp — the file could not know this.</p>
                @endif
            </div>

            <x-form.input
                field="source"
                label="Where it is from"
                :value="$source"
                autocomplete="off"
                maxlength="{{ \App\Vault\RecipeRules::SOURCE_MAX }}"
                placeholder="https://… or YouTube: …"
                hint="Optional. A recipe file fills this in; it is here so you can find the original again."
            />
        </x-settings-section>

        <x-settings-section
            title="Ingredients"
            description="What the shop has to cover. Amounts and units are kept apart so the grocery list can add them up: 1 lb and 1 lb become 2 lb."
        >
            <x-ingredient-rows
                :ingredients="$ingredients"
                :sections="$this->storeSections()"
                empty="No ingredients yet. A recipe needs at least one, even if it is only something you already have."
                :bulk="true"
                :bulk-notes="$bulkNotes"
                :default-fridge-life="$defaultFridgeLife"
            />
        </x-settings-section>

        {{--
            The packs no ingredient row is named like (MM-28). A pack named like a
            row is marked on that row instead, so each pack has one control and
            the two can never disagree.
        --}}
        <x-settings-section
            title="Other bulk packs it splits"
            description="Mark an ingredient above as a bulk pack to split it with another dinner. Tick a pack here only when no ingredient is called by its name, like Lean ground beef from the Ground beef pack."
        >
            @forelse ($bulkIngredients as $ingredient)
                <div wire:key="bulk-{{ $ingredient->id }}">
                    <x-form.checkbox
                        field="bulkIngredientIds"
                        :id="'bulk-ingredient-'.$ingredient->id"
                        :label="$ingredient->name.' ('.$ingredient->fridgeLifeDays().' days in the fridge)'"
                        :value="$ingredient->id"
                        :checked="in_array((string) $ingredient->id, array_map('strval', $bulkIngredientIds), true)"
                    />
                </div>
            @empty
                <x-empty-state>
                    @if ($anyPacks)
                        Every bulk pack has the name of one of this recipe's ingredients: mark it on that row above.
                    @else
                        No bulk packs yet. Mark an ingredient above and saving makes one.
                    @endif
                    The packs and their fridge life are kept on the
                    <a class="font-medium underline" href="{{ route('recipes.bulk-ingredients') }}" wire:navigate>bulk
                        ingredients page</a>.
                </x-empty-state>
            @endforelse

            <x-form.error field="bulkIngredientIds" />
            {{-- A tag that has gone missing is an error on the row, not on the list. --}}
            <x-form.error field="bulkIngredientIds.*" />
        </x-settings-section>

        <x-settings-section
            title="Upstream prep"
            description="Anything that has to happen before the night of: beans soaked, meat marinated, a soup thawed. The hours ahead are what turns it into a reminder at the right time."
        >
            <x-form.error field="prepSteps" />

            @forelse ($prepSteps as $index => $step)
                <div wire:key="prep-{{ $index }}" class="rounded-lg border border-stone-200 p-3">
                    <x-form.input
                        field="prepSteps.{{ $index }}.description"
                        label="Step {{ $index + 1 }}"
                        :value="$step['description'] ?? ''"
                        autocomplete="off"
                        maxlength="255"
                        placeholder="Soak the beans"
                    />

                    <div class="mt-3 flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
                        <div class="sm:w-56">
                            <x-form.input
                                field="prepSteps.{{ $index }}.lead_time_hours"
                                label="Hours before dinner"
                                type="number"
                                inputmode="numeric"
                                min="0"
                                max="168"
                                step="1"
                                :value="$step['lead_time_hours'] ?? ''"
                                hint="0 is part of cooking, 24 is the night before."
                            />
                        </div>

                        <x-button tone="danger" wire:click="removePrepStep({{ $index }})" :block="false">
                            Remove<span class="sr-only"> prep step {{ $index + 1 }}</span>
                        </x-button>
                    </div>
                </div>
            @empty
                <x-empty-state>
                    Nothing to do ahead of time.
                </x-empty-state>
            @endforelse

            <x-button wire:click="addPrepStep">Add a prep step</x-button>
        </x-settings-section>

        <x-save-bar
            :label="$recipeId === null ? 'Add the recipe' : 'Save the recipe'"
            note="Saving takes you back to the vault."
        />

        <x-button as="a" href="{{ route('recipes') }}" wire:navigate>
            Back to the recipes without saving
        </x-button>
    </form>
</div>
