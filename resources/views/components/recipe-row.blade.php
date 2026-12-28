{{--
    A recipe's row on /recipes (MM-42), in the vault and out of it: layout 3 of the MM-41
    mockup, the household's pick (docs/design.md, "The recipe card").

        <x-recipe-row :recipe="$recipe" :cook="$cookLabels[$recipe->cookable_by->value]" wire:key="recipe-{{ $recipe->id }}" />

    The dish's photo, or its initials; its name; the health rating with a small icon for
    prep and one for a bulk pack; and the two facts people choose by, the time over who can
    cook it, in a column that is in the same place on every row. The whole row opens the
    recipe's card, which says the rest.

    `cook` is the cook under the household's own name for them. The recipe needs
    `prep_steps_count` and `bulkIngredients` loaded. `trailing` is x-list-row's: "Bring back".
--}}
@props([
    'recipe',
    'cook',
])

@php
    $toCheck = $recipe->to_check ?? [];
    $packs = $recipe->bulkIngredients->pluck('name')->join(', ');
@endphp

<x-list-row :href="route('recipes.show', $recipe)" wire:navigate dense trailing-below {{ $attributes }}>
    <x-slot:title><span class="break-words">{{ $recipe->name }}</span></x-slot:title>

    <x-slot:media>
        <x-recipe-photo :url="$recipe->photoUrl()" alt="" size="56" :initials="\App\Vault\RecipeGlance::initials($recipe->name)" />
    </x-slot:media>

    <x-slot:meta>
        <span><span class="sr-only">Health rating:</span> {{ \App\Enums\Healthiness::labelFor($recipe->healthiness) }}</span>

        @if ($recipe->prep_steps_count > 0 || $packs !== '')
            {{-- No words beside these two, so each is an image with a name for a screen reader. --}}
            <span class="inline-flex items-center gap-1.5 text-base text-prep">
                @if ($recipe->prep_steps_count > 0)
                    <x-icon name="water" :label="$recipe->prep_steps_count.' '.Str::plural('prep step', $recipe->prep_steps_count)" />
                @endif
                @if ($packs !== '')
                    <x-icon name="call-split" :label="'Splits a bulk pack: '.$packs" />
                @endif
            </span>
        @endif

        @if ($recipe->isWaitingToBeChecked())
            {{-- "To check" is all a phone has room for; the card the row opens says what. --}}
            <span class="mt-0.5 flex basis-full items-start gap-1.5 rounded-lg bg-prep/15 px-2 py-1 font-semibold text-ink dark:text-night-ink">
                <x-icon name="alert-outline" class="mt-0.5 text-base text-prep" />
                <span>To check<span class="sr-only font-normal sm:not-sr-only">: {{ \App\Vault\RecipeFile\RecipeFileSaved::fieldList($toCheck) }}. Not planned until you save it.</span></span>
            </span>
        @endif
    </x-slot:meta>

    {{-- What a recipe file didn't know holds a stand-in, so it isn't stated as a fact (MM-41). --}}
    <x-slot:aside>
        <span class="block w-[4.5rem] shrink-0 text-sm text-ink dark:text-night-ink">
            <span class="block font-bold">{{ in_array('effort_tier', $toCheck, true) ? 'Time?' : $recipe->effort_tier->shortLabel() }}</span>
            <span class="flex items-center gap-1.5">
                @if (in_array('cookable_by', $toCheck, true))
                    Cook?
                @else
                    <span class="size-2.5 shrink-0 rounded-full {{ \App\View\Meaning::forCookableBy($recipe->cookable_by)->solid() }}" aria-hidden="true"></span>
                    <span class="truncate">{{ $cook }}<span class="sr-only"> can cook</span></span>
                @endif
            </span>
        </span>
    </x-slot:aside>

    @isset($trailing)
        <x-slot:trailing>{{ $trailing }}</x-slot:trailing>
    @endisset
</x-list-row>
