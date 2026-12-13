{{--
    The recipe file format (MM-29): docs/recipe-file-format.md, as a page, with
    the files the recipe agent needs to download beside it.
--}}
<div class="space-y-6">
    <x-page-heading
        title="Recipe file format"
        description="What a recipe file holds, and the instructions to give your recipe agent. The same text as docs/recipe-file-format.md."
    />

    <div class="flex flex-col gap-2 sm:flex-row sm:flex-wrap">
        <x-button as="a" href="{{ route('recipes.file-format.download', 'recipe-file.schema.json') }}">
            Download the schema
        </x-button>

        <x-button as="a" href="{{ route('recipes.file-format.download', 'recipe.json') }}">
            Download the example
        </x-button>

        <x-button as="a" href="{{ route('recipes.file-format.download', 'recipe-from-a-video.json') }}">
            Download the video example
        </x-button>

        <x-button as="a" href="{{ route('recipes') }}" wire:navigate>
            Back to the recipes
        </x-button>
    </div>

    <article class="recipe-format space-y-4 rounded-tile border border-line dark:border-night-line bg-card dark:bg-night-card p-4 text-sm leading-6 text-ink dark:text-night-ink sm:p-6
        [&_h1]:text-xl [&_h1]:font-semibold [&_h2]:mt-6 [&_h2]:text-lg [&_h2]:font-semibold [&_h3]:mt-4 [&_h3]:font-semibold
        [&_ul]:list-disc [&_ul]:pl-5 [&_ol]:list-decimal [&_ol]:pl-5 [&_a]:font-semibold [&_a]:text-primary-deep [&_a]:underline dark:[&_a]:text-night-primary
        [&_code]:rounded [&_code]:bg-ink/5 [&_code]:dark:bg-night-ink/10 [&_code]:px-1 [&_code]:text-xs
        [&_pre]:overflow-x-auto [&_pre]:rounded-md [&_pre]:bg-ink/5 [&_pre]:dark:bg-night-ink/10 [&_pre]:p-3 [&_pre_code]:bg-transparent [&_pre_code]:p-0
        [&_table]:block [&_table]:overflow-x-auto [&_table]:text-xs [&_th]:border [&_th]:border-line [&_th]:dark:border-night-line [&_th]:px-2 [&_th]:py-1 [&_th]:text-left
        [&_td]:border [&_td]:border-line [&_td]:dark:border-night-line [&_td]:px-2 [&_td]:py-1 [&_td]:align-top">
        {!! $html !!}
    </article>
</div>
