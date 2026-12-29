{{--
    "Upload recipe" (MM-29): one recipe file in, one recipe saved.

    Phone first like the rest of /recipes: a full-width file box and button, the
    problems listed under them in the file's own field names, and the "already in
    the vault" question inline rather than in a dialog.
--}}
<x-settings-section
    title="Upload a recipe file"
    description="A recipe file is what your recipe agent in Claude writes from a web page or a video. Upload it here and the recipe goes into the vault."
>
    <form wire:submit="uploadRecipe" class="space-y-3">
        <div>
            <label for="recipe-file" class="block text-sm font-semibold text-ink dark:text-night-ink">Recipe file (.json)</label>

            <input
                id="recipe-file"
                type="file"
                wire:model="file"
                accept=".json,application/json"
                @error('file') aria-invalid="true" aria-describedby="recipe-file-error" @enderror
                class="mt-1 block min-h-11 w-full rounded-xl border border-line bg-card px-3 py-2 text-base text-ink file:mr-3 file:rounded-full file:border-0 file:bg-primary/15 file:px-3 file:py-1 file:text-sm file:font-semibold file:text-primary-deep dark:border-night-line dark:bg-night-page dark:text-night-ink dark:file:text-night-primary"
            >

            <x-form.error field="file" id="recipe-file-error" />

            <p class="mt-1 text-xs text-ink-soft dark:text-night-soft">
                How the file is written, and the instructions to give your agent:
                <a class="font-semibold text-primary-deep underline underline-offset-2 dark:text-night-primary" href="{{ route('recipes.file-format') }}">the recipe file format</a>
                (docs/recipe-file-format.md).
            </p>
        </div>

        <x-button type="submit" tone="primary" wire:loading.attr="disabled" wire:target="file,uploadRecipe">
            Upload recipe
        </x-button>
    </form>

    @if ($headline)
        <x-notice tone="warn" role="alert">
            <p class="font-semibold">{{ $headline }}</p>

            <ul class="mt-2 space-y-1">
                @foreach ($problems as $problem)
                    <li class="break-words font-mono text-xs">{{ $problem }}</li>
                @endforeach
            </ul>

            <p class="mt-2">
                Fix the file, or paste these lines back to your recipe agent and ask it to correct them, then upload it again.
            </p>
        </x-notice>
    @endif

    @if ($duplicateId !== null)
        <x-confirm-panel
            :title="$duplicateName.' is already in the vault.'"
            :warnings="[
                'Replace it: the recipe keeps its cooking history, the nights it is planned on and its name. Its ingredients, prep steps, bulk packs and the rest come from the file. If the file doesn’t say how to cook it, the recipe keeps its own steps. A health rating the recipe already has stays.',
                'A night it is planned on buys the new ingredients: the grocery list for a shop still to come follows.',
                'Or, if this file is a different dish, save it as a new recipe under another name.',
            ]"
        >
            <x-button tone="danger" wire:click="replace">
                Replace it with this file
            </x-button>

            <div class="space-y-2 sm:basis-full">
                <x-form.input
                    field="newName"
                    label="Another name for this one"
                    :value="$newName"
                    autocomplete="off"
                    maxlength="{{ \App\Vault\RecipeRules::NAME_MAX }}"
                />

                <x-button wire:click="saveAsNew">
                    Save as a different recipe
                </x-button>
            </div>

            <x-button wire:click="cancel">Cancel, change nothing</x-button>
        </x-confirm-panel>
    @endif
</x-settings-section>
