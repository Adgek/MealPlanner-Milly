<?php

namespace App\Livewire;

use App\Vault\RecipeFile\RecipeDraft;
use App\Vault\RecipeFile\RecipeFileFormat;
use App\Vault\RecipeFile\RecipeFileImport;
use App\Vault\RecipeFile\RecipeFileReader;
use App\Vault\RecipeFile\RecipeFileRefused;
use App\Vault\RecipeFile\RecipeFileSaved;
use App\Vault\RecipeFile\RecipeNameTaken;
use App\Vault\RecipeRules;
use Closure;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * "Upload recipe" on /recipes (MM-29): one recipe file in, one recipe saved.
 *
 * The household's recipe agent (MM-32) writes the file; this reads it with
 * RecipeFileReader and saves it with RecipeFileImport, which is where the rules
 * are. The page only says what happened:
 *
 *   - **a good file** is saved and the household goes back to the list, or,
 *     when the file left something to them, straight to the recipe in the
 *     editor with it marked;
 *   - **a broken file** writes nothing, and every problem is listed under the
 *     button, each naming its field as the file spells it;
 *   - **a name already in the vault** writes nothing yet, and asks: replace that
 *     recipe, or save this one under another name (the household's call).
 *
 * While it asks, the file's text is kept on the component rather than the
 * upload, which Livewire clears away; it is read again on the answer, so what
 * is saved is checked at the moment it is saved.
 */
class RecipeUpload extends Component
{
    use WithFileUploads;

    /** @var TemporaryUploadedFile|null */
    public $file = null;

    /*
     * The question about a duplicate name, held between requests. Locked, so
     * the browser cannot change which recipe a "Replace" replaces, or what it is
     * replaced with (MM-29 review); only this class sets them.
     */

    /** The file's text, kept while the household is asked about a duplicate name. */
    #[Locked]
    public ?string $pending = null;

    /** The recipe the file's name matched, while asking. */
    #[Locked]
    public ?int $duplicateId = null;

    #[Locked]
    public string $duplicateName = '';

    /** The other name, for "save it as a different recipe". */
    public string $newName = '';

    /** Why the last file was refused: a headline and the list. */
    public ?string $headline = null;

    /** @var array<int, string> */
    public array $problems = [];

    /**
     * Not `upload()`: in the browser `wire:submit="upload"` reaches Livewire's own
     * `$wire.upload()` file helper rather than this method, and the button did
     * nothing but throw in the console (found walking it in Chrome; a Livewire
     * test calls the method directly and cannot see it).
     */
    public function uploadRecipe(): void
    {
        $this->validate(
            // Laravel's max is in KB of 1024 bytes, the reader's limit exactly.
            ['file' => ['required', 'file', 'max:'.intdiv(RecipeFileFormat::MAX_BYTES, 1024)]],
            [
                'file.required' => 'Choose a recipe file first.',
                'file.file' => 'That did not arrive as a file. Choose it again.',
                'file.max' => 'That file is bigger than one recipe needs. Is it the right file?',
            ],
        );

        $text = (string) $this->file->get();

        // Read once and kept as text; the temporary upload has done its job.
        $this->file->delete();

        $this->forget();
        $this->file = null;

        $this->attempt($text, fn (RecipeDraft $draft) => (new RecipeFileImport)->create($draft));
    }

    /**
     * The household's answer: the file replaces the recipe with its name.
     */
    public function replace(): void
    {
        if ($this->pending === null || $this->duplicateId === null) {
            return;
        }

        $recipeId = $this->duplicateId;

        $this->attempt($this->pending, fn (RecipeDraft $draft) => (new RecipeFileImport)->replace($draft, $recipeId));
    }

    /**
     * The household's answer: it is a different dish, under another name.
     */
    public function saveAsNew(): void
    {
        if ($this->pending === null) {
            return;
        }

        $this->newName = trim($this->newName);

        $this->validate(
            ['newName' => ['required', 'string', 'max:'.RecipeRules::NAME_MAX, Rule::unique('recipes', 'name')]],
            [
                'newName.required' => 'Give it a name of its own.',
                'newName.max' => 'Keep the name to '.RecipeRules::NAME_MAX.' characters or fewer.',
                'newName.unique' => 'That name is in the vault too. Pick another.',
            ],
        );

        $name = $this->newName;

        $this->attempt($this->pending, fn (RecipeDraft $draft) => (new RecipeFileImport)->create($draft->named($name)));
    }

    public function cancel(): void
    {
        $this->forget();
    }

    public function render(): View
    {
        return view('livewire.recipe-upload');
    }

    /**
     * Read the file and save it one way or another, saying what happened.
     *
     * @param  Closure(RecipeDraft): RecipeFileSaved  $save
     */
    private function attempt(string $text, Closure $save): void
    {
        try {
            $draft = (new RecipeFileReader)->read($text);
            $saved = $save($draft);
        } catch (RecipeNameTaken $taken) {
            $this->forget();
            $this->pending = $text;
            $this->duplicateId = (int) $taken->recipe->getKey();
            $this->duplicateName = $taken->recipe->name;

            return;
        } catch (RecipeFileRefused $refused) {
            $this->forget();
            $this->headline = $refused->headline();
            $this->problems = $refused->problems;

            return;
        }

        session()->flash('status', $saved->describe());

        // Something left to the household goes straight to them: they fill it in
        // as the recipe comes in (MM-29).
        $this->redirect(
            $saved->recipe->isWaitingToBeChecked() ? route('recipes.edit', $saved->recipe) : route('recipes'),
            navigate: true,
        );
    }

    private function forget(): void
    {
        $this->pending = null;
        $this->duplicateId = null;
        $this->duplicateName = '';
        $this->newName = '';
        $this->headline = null;
        $this->problems = [];
        $this->resetValidation();
    }
}
