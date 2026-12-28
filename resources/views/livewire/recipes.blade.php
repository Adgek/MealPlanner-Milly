{{--
    The recipe vault (MM-15), in the MM-30 look (MM-38).

    "Add" in the app bar; the recipe-file upload (MM-29) where it always was; a
    search field and filter chips that narrow the vault on the page
    (App\Vault\VaultFilter); then one x-recipe-row per recipe (MM-42), the whole row the
    way to its card (MM-41), with the editor behind it. Removing a recipe is in the editor,
    behind the confirm panel; only "Bring back" stays on a row, beside it.
--}}
<div class="space-y-6">
    @section('app-bar-action')<x-button tone="primary" icon="plus" as="a" href="{{ route('recipes.new') }}" wire:navigate :block="false">Add<span class="sr-only"> a recipe</span></x-button>@endsection

    <x-page-heading
        title="Recipes"
        description="The vault the picker draws from. Every field the plan, the grocery list and the reminders use lives on a recipe."
    />

    <x-form.notices :saved="filled($status)" :message="$status" :heading="null" />

    <livewire:recipe-upload />

    <div class="space-y-3">
        <label class="flex min-h-11 items-center gap-2 rounded-full border border-line bg-card px-4 focus-within:border-primary focus-within:ring-2 focus-within:ring-primary/25 dark:border-night-line dark:bg-night-card">
            <x-icon name="magnify" class="text-xl text-ink-soft dark:text-night-soft" />
            <span class="sr-only">Search the vault</span>
            <input
                type="search"
                wire:model.live.debounce.250ms="search"
                placeholder="Search the vault"
                autocomplete="off"
                enterkeyhint="search"
                class="min-h-11 w-full min-w-0 border-0 bg-transparent text-base text-ink placeholder:text-ink-soft focus:outline-none dark:text-night-ink dark:placeholder:text-night-soft"
            >
        </label>

        {{-- The chips: who can cook it, 15 min, a bulk pack. They narrow together. --}}
        @php
            $chip = 'inline-flex min-h-11 shrink-0 items-center gap-1.5 rounded-full border px-4 text-sm transition focus:outline-none focus-visible:ring-2 focus-visible:ring-primary/40';
            $on = 'border-transparent bg-primary font-bold text-white';
            $off = 'border-line bg-card font-semibold text-ink hover:bg-page dark:border-night-line dark:bg-night-card dark:text-night-ink dark:hover:bg-night-page';
        @endphp

        <div class="-mx-4 flex gap-2 overflow-x-auto px-4 pb-1 sm:mx-0 sm:flex-wrap sm:px-0" role="group" aria-label="Filter the vault">
            <button type="button" wire:click="showAll" aria-pressed="{{ $filter->isActive() ? 'false' : 'true' }}" class="{{ $chip }} {{ $filter->isActive() ? $off : $on }}">
                All <span class="tabular-nums">{{ $vault->count() }}</span>
            </button>

            @foreach ($cookChips as $cookValue => $cookLabel)
                @php($chosen = $cook === $cookValue)
                <button type="button" wire:key="chip-{{ $cookValue }}" wire:click="chooseCook('{{ $cookValue }}')" aria-pressed="{{ $chosen ? 'true' : 'false' }}" class="{{ $chip }} {{ $chosen ? $on : $off }}">
                    <span @class(['size-2.5 rounded-full', \App\View\Meaning::forCookableBy(\App\Enums\CookableBy::from($cookValue))->solid(), 'ring-2 ring-white' => $chosen]) aria-hidden="true"></span>
                    {{ $cookLabel }}
                </button>
            @endforeach

            <button type="button" wire:click="toggleQuick" aria-pressed="{{ $quick ? 'true' : 'false' }}" class="{{ $chip }} {{ $quick ? $on : $off }}">
                <x-icon name="lightning-bolt" class="{{ $quick ? '' : 'text-dinner' }}" />
                {{ \App\Enums\EffortTier::Chaos15->minutes() }} min
            </button>

            <button type="button" wire:click="toggleSplits" aria-pressed="{{ $splits ? 'true' : 'false' }}" class="{{ $chip }} {{ $splits ? $on : $off }}">
                <x-icon name="call-split" class="{{ $splits ? '' : 'text-prep' }}" />
                Splits a bulk pack
            </button>
        </div>
    </div>

    <x-row-group title="In the vault" icon="book-open-variant" :description="$vaultDescription">
        <x-slot:before>
            @if ($filter->isActive() && $vault->isNotEmpty())
                <p class="text-sm font-semibold text-ink dark:text-night-ink" role="status" aria-live="polite">
                    Showing {{ $shown->count() }} of {{ $vault->count() }}.
                </p>
            @endif
        </x-slot:before>

        @foreach ($shown as $recipe)
            <x-recipe-row
                wire:key="recipe-{{ $recipe->id }}"
                :recipe="$recipe"
                :cook="$cookLabels[$recipe->cookable_by->value]"
            />
        @endforeach

        <x-slot:empty>
            @if ($vault->isEmpty())
                <x-empty-state icon="book-open-variant">
                    No recipes yet. Add the meals you already cook — the picker needs something to
                    choose from before it can plan a week.
                </x-empty-state>
            @else
                <x-empty-state icon="magnify">
                    <p>No recipe in the vault matches that.</p>
                    <button type="button" wire:click="showAll" class="mt-1 inline-flex min-h-11 items-center gap-1 font-semibold text-primary-deep underline underline-offset-2 dark:text-night-primary">
                        Show all {{ $vault->count() }}
                    </button>
                </x-empty-state>
            @endif
        </x-slot:empty>
    </x-row-group>

    <x-tile
        tone="prep"
        icon="package-variant-closed"
        title="Bulk ingredients"
        :state="$bulkPackCount === 0 ? 'None yet: the packs worth buying whole' : $bulkPackCount.' '.Str::plural('pack', $bulkPackCount).' the picker can split'"
        :href="route('recipes.bulk-ingredients')"
        wire:navigate
    />

    @if ($retired->isNotEmpty())
        <x-row-group
            title="Out of the vault"
            icon="archive-outline"
            description="Kept, but never planned. The nights these were cooked on, and the record of cooking them, are untouched — bring one back and the picker can choose it again."
        >
            @foreach ($retired as $recipe)
                <x-recipe-row
                    wire:key="retired-{{ $recipe->id }}"
                    :recipe="$recipe"
                    :cook="$cookLabels[$recipe->cookable_by->value]"
                >
                    <x-slot:trailing>
                        <x-button wire:click="bringBack({{ $recipe->id }})" icon="undo" :block="false" class="!px-3">
                            Bring back<span class="sr-only"> {{ $recipe->name }}</span>
                        </x-button>
                    </x-slot:trailing>
                </x-recipe-row>
            @endforeach
        </x-row-group>
    @endif
</div>
