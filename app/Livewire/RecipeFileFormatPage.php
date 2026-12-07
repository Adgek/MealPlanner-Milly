<?php

namespace App\Livewire;

use App\Http\Controllers\RecipeFileDownloads;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The recipe file format, readable from the app (MM-29).
 *
 * docs/recipe-file-format.md is the spec the household's recipe agent is built
 * from; this shows that same file, so the household can copy the agent's
 * instructions from a phone without a copy of the repository. The schema and
 * the example files are downloadable beside it (RecipeFileDownloads).
 */
#[Title('Recipe file format')]
class RecipeFileFormatPage extends Component
{
    public function render(): View
    {
        $markdown = (string) file_get_contents(base_path('docs/recipe-file-format.md'));

        // The doc links its files relative to docs/, which is right in the
        // repository and nowhere in the app: point them at the downloads.
        foreach (RecipeFileDownloads::FILES as $file => $path) {
            $markdown = str_replace(
                '('.substr($path, strlen('docs/')).')',
                '('.route('recipes.file-format.download', $file).')',
                $markdown,
            );
        }

        return view('livewire.recipe-file-format-page', [
            // The doc is ours, committed with the code, not household input.
            'html' => Str::markdown($markdown, ['html_input' => 'strip', 'allow_unsafe_links' => false]),
        ]);
    }
}
