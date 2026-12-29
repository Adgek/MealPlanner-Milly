{{--
    One recipe, every field (MM-15), in the MM-30 look (MM-38).

    Phone first: a single column of cards, each with its icon circle, each
    ingredient and prep step its own tinted block with full-width controls, and the
    save button sticky at the bottom so a long recipe never has to be scrolled to be
    saved. Each card opens and closes from its top (MM-50): an existing recipe opens with
    only "The recipe" open, and a shut card shows one line of what is in it. Removing the
    recipe is the last card (MM-38: it left the vault's rows),
    behind the same confirm panel.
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

        <x-folding-section
            title="Photo"
            description="A picture of the dish, for the dashboard and the lists. Yours, or one from the web."
            icon="camera-outline"
            tone="dinner"
            id="photo"
            :peek="$this->photoPeek()"
            :errors-in="['photoUpload', 'photoLink']"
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
        </x-folding-section>

        <x-folding-section
            title="The recipe"
            description="What it is, how to cook it, and what the picker needs to match it to a night."
            icon="silverware-fork-knife"
            tone="dinner"
            open
            :peek="$name"
            :errors-in="['name', 'cookableBy', 'effortTier', 'healthiness', 'cookSteps', 'kidOffRamp', 'source']"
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

            <x-form.select
                field="healthiness"
                label="How healthy"
                :options="$this->healthinessOptions()"
                :selected="$healthiness"
                hint="Your own call. It shows on the recipe and in the list."
            />

            <x-form.textarea
                field="cookSteps"
                label="How to cook it"
                rows="6"
                placeholder="Brown the beef, then the seasoning. Warm the tortillas last."
                hint="One step per line, and a single line is fine. To read while you cook: none of it goes to Slack, so anything to start ahead goes under Upstream prep."
            >{{ $cookSteps }}</x-form.textarea>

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
        </x-folding-section>

        <x-folding-section
            title="Ingredients"
            description="What the shop has to cover. Amounts and units are kept apart so the grocery list can add them up: 1 lb and 1 lb become 2 lb."
            icon="cart"
            tone="shop"
            :open="$recipeId === null || $this->waitsForYou(\App\Vault\RecipeFile\RecipeFileFormat::GUESSED_AMOUNTS)"
            :peek="$this->ingredientsPeek()"
            :errors-in="['ingredients', 'ingredients.*']"
        >
            <x-ingredient-rows
                :ingredients="$ingredients"
                :sections="$this->storeSections()"
                empty="No ingredients yet. A recipe needs at least one, even if it is only something you already have."
                :bulk="true"
                :bulk-notes="$bulkNotes"
                :default-fridge-life="$defaultFridgeLife"
            />
        </x-folding-section>

        {{--
            The packs no ingredient row is named like (MM-28). A pack named like a
            row is marked on that row instead, so each pack has one control and
            the two can never disagree.
        --}}
        <x-folding-section
            title="Other bulk packs it splits"
            description="Mark an ingredient above as a bulk pack to split it with another dinner. Tick a pack here only when no ingredient is called by its name, like Lean ground beef from the Ground beef pack."
            icon="call-split"
            tone="prep"
            :peek="$this->otherPacksPeek($bulkIngredients)"
            :errors-in="['bulkIngredientIds', 'bulkIngredientIds.*']"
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
        </x-folding-section>

        <x-folding-section
            title="Upstream prep"
            description="Anything that has to happen before the night of: beans soaked, meat marinated, a soup thawed. The hours ahead are what turns it into a reminder at the right time."
            icon="water"
            tone="prep"
            :peek="$this->prepPeek()"
            :errors-in="['prepSteps', 'prepSteps.*']"
        >
            <x-form.error field="prepSteps" />

            @forelse ($prepSteps as $index => $step)
                <div wire:key="prep-{{ $index }}" class="rounded-tile bg-page p-3 dark:bg-night-page">
                    <x-form.input
                        field="prepSteps.{{ $index }}.description"
                        label="Step {{ $index + 1 }}"
                        :value="$step['description'] ?? ''"
                        autocomplete="off"
                        maxlength="255"
                        placeholder="Soak the beans"
                    />

                    <div class="mt-3 flex items-end justify-between gap-2">
                        <div class="min-w-0 flex-1 sm:w-56 sm:flex-none">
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

                        <x-button tone="danger" icon="close" wire:click="removePrepStep({{ $index }})" :block="false">
                            Remove<span class="sr-only"> prep step {{ $index + 1 }}</span>
                        </x-button>
                    </div>
                </div>
            @empty
                <x-empty-state>
                    Nothing to do ahead of time.
                </x-empty-state>
            @endforelse

            <x-button icon="plus" wire:click="addPrepStep">Add a prep step</x-button>
        </x-folding-section>

        <x-save-bar
            :label="$recipeId === null ? 'Add the recipe' : 'Save the recipe'"
            :note="$recipeId === null ? 'Saving takes you back to the vault.' : 'Saving takes you back to the recipe.'"
        />

        <x-button tone="plain" icon="arrow-left" as="a" href="{{ $recipeId === null ? route('recipes') : $this->recipeAddress('recipes.show', $recipeId) }}" wire:navigate>
            {{ $recipeId === null ? 'Back to the recipes without saving' : 'Back to the recipe without saving' }}
        </x-button>
    </form>

    {{--
        Removing the recipe (MM-38: here, not on the vault's rows). Out of the vault
        when anything points at it, deleted for good only when nothing does; the
        panel says which before anything is pressed (MealUsage).
    --}}
    @if ($recipeId !== null)
        <x-settings-section
            :title="$retired ? 'Delete it' : 'Remove it'"
            :description="$retired
                ? 'It is out of the vault already. Deleting it for good is only possible while nothing you have cooked or planned points at it.'
                : 'Out of the vault, it stops being planned. What you have cooked with it stays true.'"
            icon="delete-outline"
            tone="warn"
            id="remove"
            class="mt-6"
        >
            @if ($removalNote)
                <x-notice tone="warn" role="alert">{{ $removalNote }}</x-notice>
            @endif

            @if (! $removing)
                <x-button tone="danger" icon="delete-outline" wire:click="confirmRemove">
                    {{ $retired ? 'Delete' : 'Remove' }}<span class="sr-only"> {{ $savedName }}</span>
                </x-button>
            @elseif ($retired)
                <x-confirm-panel
                    :title="'Delete '.$savedName.' for good?'"
                    :warnings="$this->usage()?->warnings() ?? []"
                    class="!mt-0"
                >
                    @if ($this->usage()?->canBeDeletedForGood())
                        <x-button tone="danger" wire:click="deleteForGood">
                            Delete it for good
                        </x-button>
                    @else
                        <p class="text-sm font-medium text-ink sm:basis-full dark:text-night-ink">
                            It cannot be deleted. {{ $this->usage()?->whyItCannotBeDeleted() }}
                            Leaving it out of the vault keeps all of that true.
                        </p>
                    @endif

                    <x-button wire:click="cancelRemove">Keep it</x-button>
                </x-confirm-panel>
            @else
                <x-confirm-panel
                    :title="'Remove '.$savedName.' from the vault?'"
                    :warnings="$this->usage()?->warnings() ?? []"
                    class="!mt-0"
                >
                    <x-button tone="danger" wire:click="retire">
                        Take it out of the vault
                    </x-button>

                    @if ($this->usage()?->canBeDeletedForGood())
                        <x-button tone="danger" wire:click="deleteForGood">
                            Delete it for good
                        </x-button>
                    @endif

                    <x-button wire:click="cancelRemove">Keep it</x-button>

                    @unless ($this->usage()?->canBeDeletedForGood())
                        <p class="text-sm font-medium text-ink sm:basis-full dark:text-night-ink">
                            There is no "delete for good" here.
                            {{ $this->usage()?->whyItCannotBeDeleted() }}
                            Out of the vault, it stops being planned and everything else stays true.
                        </p>
                    @endunless
                </x-confirm-panel>
            @endif
        </x-settings-section>
    @endif
</div>
