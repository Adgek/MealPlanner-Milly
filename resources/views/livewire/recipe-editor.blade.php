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

    {{--
        A photo still on its way up holds the save (MM-35): saving then would keep the
        recipe without it, and on a slow phone that is easy to do.
    --}}
    <form
        wire:submit="save"
        class="space-y-6 pb-4"
        x-data="{ uploading: false, held: false }"
        x-on:livewire-upload-start="uploading = true"
        x-on:livewire-upload-finish="uploading = false; held = false"
        x-on:livewire-upload-error="uploading = false; held = false"
        x-on:livewire-upload-cancel="uploading = false; held = false"
        x-on:submit.capture="if (uploading) { $event.preventDefault(); $event.stopImmediatePropagation(); held = true }"
    >
        <x-form.notices :saved="filled($status) && ! $errors->any()" :message="$status" :heading="null" />

        @if ($toCheck !== [])
            <x-notice tone="prep" role="status">
                <span class="font-medium">The recipe file left these for you:</span>
                {{ \App\Vault\RecipeFile\RecipeFileSaved::fieldList($toCheck) }}. They are marked below.
                Fill them in and save: until then the picker leaves this recipe out. Saving counts as checked.
            </x-notice>
        @endif

        @if ($retired)
            <x-notice role="status" icon="archive-outline">
                This recipe is out of the vault, so the picker will not choose it. Editing it is
                fine — bring it back from the recipe list when you want it planned again.
            </x-notice>
        @endif

        <x-settings-section
            title="Photo"
            description="A picture of the dish, for the dashboard and the lists. Yours, or one from the web."
            icon="camera-outline"
            tone="dinner"
            id="photo"
        >
            @php($change = $this->photoChange())
            @php($dish = $name !== '' ? $name : 'The dish')

            @if ($this->photoPreview('large'))
                <div class="flex flex-col gap-4 sm:flex-row sm:items-start" data-photo-preview>
                    <x-card :padded="false" class="overflow-hidden sm:w-72">
                        <x-recipe-photo size="card" :url="$this->photoPreview('large')" :alt="$dish" class="rounded-none" />
                    </x-card>

                    {{-- How it shows in a list. --}}
                    <div class="flex items-center gap-3 sm:flex-col sm:items-start">
                        <x-recipe-photo :url="$this->photoPreview('small')" alt="" />
                        <p class="text-xs text-ink-soft dark:text-night-soft">In a list</p>
                    </div>
                </div>
            @else
                {{-- No photo: what stands in for it in every list. --}}
                <div class="flex items-center gap-3" data-photo-preview>
                    <x-recipe-photo :alt="$dish" />
                    <p class="text-sm text-ink-soft dark:text-night-soft">How it shows in a list until it has a photo.</p>
                </div>
            @endif

            <div data-photo-state>
                @switch($change)
                    @case('upload')
                        <x-notice tone="primary" icon="image-check-outline" role="status">
                            <span class="font-semibold">New photo picked.</span> It is kept when you save the recipe.
                        </x-notice>
                        @break
                    @case('link')
                        <x-notice tone="primary" icon="link-variant" role="status">
                            <span class="font-semibold">The picture at the link</span> is downloaded when you save the recipe,
                            and kept here, so it stays if the site goes away.
                        </x-notice>
                        @break
                    @case('remove')
                        <x-notice tone="prep" icon="image-remove-outline" role="status">
                            <span class="font-semibold">The photo comes off</span> when you save the recipe.
                        </x-notice>
                        @break
                    @default
                        <p class="text-sm text-ink dark:text-night-ink" role="status">
                            @if ($photo === null)
                                No photo yet.
                            @elseif ($photoSavedLink)
                                Downloaded from <span class="break-all">{{ $photoSavedLink }}</span>, and kept here.
                            @else
                                Uploaded from a phone or computer.
                            @endif
                        </p>
                @endswitch
            </div>

            <div>
                {{--
                    The button opens the hidden file input. No `capture` on it: a phone
                    then offers both the camera and its photos.
                --}}
                <input
                    id="photoUpload"
                    x-ref="photoInput"
                    type="file"
                    accept="image/jpeg,image/png,image/webp,image/gif,image/*"
                    wire:model="photoUpload"
                    class="sr-only"
                    tabindex="-1"
                    aria-hidden="true"
                >
                <x-button
                    icon="camera-outline"
                    x-on:click="$refs.photoInput.click()"
                    :aria-invalid="$photoProblem || $errors->has('photoUpload') ? 'true' : null"
                    aria-describedby="photoUpload-problem photoUpload-error"
                >{{ $photo === null && $change !== 'upload' ? 'Take or choose a photo' : 'Take or choose another photo' }}</x-button>

                <p class="mt-2 text-sm text-ink-soft dark:text-night-soft" x-show="uploading" style="display: none">Uploading the photo…</p>
                <div x-show="held" style="display: none" class="mt-2">
                    <x-notice tone="prep" compact role="alert">
                        The photo is still uploading. Save once it has arrived, or cancel it.
                    </x-notice>
                </div>
                {{-- A phone that drops off the wifi mid-upload may never hear back: this lets go. --}}
                <x-button
                    class="mt-2"
                    icon="close"
                    :block="false"
                    x-show="uploading"
                    style="display: none"
                    x-on:click="$wire.cancelUpload('photoUpload'); uploading = false; held = false"
                >Cancel the upload</x-button>

                <p class="mt-1 text-xs text-ink-soft dark:text-night-soft">JPEG, PNG, WebP or GIF, up to {{ \App\Photos\PhotoRules::maxMegabytes() }} MB.</p>
                @if ($photoProblem)
                    <p id="photoUpload-problem" class="mt-1 flex items-start gap-1.5 text-sm font-semibold text-warn-deep dark:text-night-warn" role="alert">
                        <x-icon name="alert-circle-outline" class="mt-0.5 text-base" />
                        <span>{{ $photoProblem }}</span>
                    </p>
                @endif
                <x-form.error field="photoUpload" id="photoUpload-error" />
            </div>

            <x-form.input
                field="photoLink"
                label="Or paste a link to a picture"
                :value="$photoLink"
                inputmode="url"
                autocomplete="off"
                maxlength="{{ \App\Photos\PhotoRules::LINK_MAX }}"
                placeholder="https://…"
                x-on:change="$wire.$commit()"
                hint="The picture's own address, or a recipe page's: Milly takes the photo the page shows when it is shared. Downloaded once, when you save."
            />

            @if ($change !== null)
                <x-button icon="undo" wire:click="keepPhoto" :block="false">
                    {{ $photo === null ? 'Never mind, no photo' : 'Keep the photo as it was' }}
                </x-button>
            @elseif ($photo !== null)
                <x-button tone="danger" icon="image-remove-outline" wire:click="removePhoto" :block="false">Remove the photo</x-button>
            @endif
        </x-settings-section>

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
                        <x-notice tone="prep" compact class="mt-1">Who can cook it — the file could not know this.</x-notice>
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
                        <x-notice tone="prep" compact class="mt-1">How much cooking — the file could not know this.</x-notice>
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
                    <x-notice tone="prep" compact class="mt-1">Kid off-ramp — the file could not know this.</x-notice>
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
            title="Bulk packs it splits"
            description="Tag the shared ingredients this recipe draws on, so the planner can pair it with another meal that uses the same pack and buy one between them."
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
                    No bulk ingredients yet. Add one on the
                    <a class="font-medium underline" href="{{ route('recipes.bulk-ingredients') }}" wire:navigate>bulk
                        ingredients page</a>
                    and it will be tickable here.
                </x-empty-state>
            @endforelse

            <x-form.error field="bulkIngredientIds" />
            {{-- A tag that has gone missing is an error on the row, not on the list. --}}
            <x-form.error field="bulkIngredientIds.*" />
        </x-settings-section>

        <x-settings-section
            title="Ingredients"
            description="What the shop has to cover. Amounts and units are kept apart so the grocery list can add them up: 1 lb and 1 lb become 2 lb."
        >
            <x-ingredient-rows
                :ingredients="$ingredients"
                :sections="$this->storeSections()"
                empty="No ingredients yet. A recipe needs at least one, even if it is only something you already have."
            />
        </x-settings-section>

        <x-settings-section
            title="Upstream prep"
            description="Anything that has to happen before the night of: beans soaked, meat marinated, a soup thawed. The hours ahead are what turns it into a reminder at the right time."
        >
            <x-form.error field="prepSteps" />

            @forelse ($prepSteps as $index => $step)
                <div wire:key="prep-{{ $index }}" class="rounded-tile border border-line dark:border-night-line p-3">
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
