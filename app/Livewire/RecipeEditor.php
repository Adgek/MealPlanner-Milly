<?php

namespace App\Livewire;

use App\Enums\CookableBy;
use App\Enums\EffortTier;
use App\Livewire\Concerns\EditsIngredients;
use App\Livewire\Concerns\EditsPhoto;
use App\Models\BulkIngredient;
use App\Models\Recipe;
use App\Review\Refusal;
use App\Settings\HouseholdSettings;
use App\Vault\MealUsage;
use App\Vault\RecipeRules;
use App\Vault\Retirement;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Throwable;

/**
 * One recipe, with every field AppPlan.md's recipe vault lists (MM-15):
 * who can cook it, how much effort it is, which bulk packs it splits, how to
 * adapt it for the kids, what to buy for it, and what has to happen ahead of
 * time.
 *
 * Its own page rather than a row in a list, because it is two repeaters and six
 * fields — on a phone that is a screen, not a line.
 *
 * The form follows MM-4's settings page: validation refuses the whole save, and
 * the writes (the recipe, the bulk tags, the ingredients, the prep steps) go in
 * one transaction, so there is no half-saved recipe to puzzle over later.
 *
 * The photo of the dish (MM-35) is EditsPhoto's: resized or downloaded once the
 * rest of the form is valid, and swapped in with the same transaction.
 *
 * Removing the recipe is here too, at the end of the page (MM-38: it left the
 * vault's rows). Never a plain delete: App\Vault\Retirement retires the recipe
 * and repairs the plan, and App\Vault\MealUsage says, before the household
 * presses anything, exactly what still points at it (docs/decisions.md). A
 * removal that works goes back to the vault and says there what it did; one that
 * is refused stays here and says why.
 */
#[Title('Recipe')]
class RecipeEditor extends Component
{
    use EditsIngredients;
    use EditsPhoto;

    /**
     * Which recipe this is, or null while it is being added.
     */
    public ?int $recipeId = null;

    public string $name = '';

    public string $cookableBy = '';

    public string $effortTier = '';

    public string $kidOffRamp = '';

    /**
     * Where the recipe came from: a web address, "YouTube: …", a cookbook.
     * Filled in by a recipe file (MM-29), and editable like the rest.
     */
    public string $source = '';

    /**
     * What a recipe file left for the household to look at (MM-29): field names,
     * and "amounts" for guessed amounts. Shown, not posted back: saving the
     * recipe here is the check, and clears it.
     *
     * @var array<int, string>
     */
    #[Locked]
    public array $toCheck = [];

    /**
     * The bulk packs this recipe draws on, as ids. Strings on the way in, which
     * is what a checkbox posts.
     *
     * @var array<int, int|string>
     */
    public array $bulkIngredientIds = [];

    /**
     * Upstream prep, in the order it happens.
     *
     * @var array<int, array{description: string, lead_time_hours: string}>
     */
    public array $prepSteps = [];

    /**
     * Whether this recipe is out of the vault, so the page can say so.
     */
    public bool $retired = false;

    /**
     * What brought the household here, when it was something they should read:
     * the recipe-file upload's sentence (MM-29) arrives as a flash.
     */
    public ?string $status = null;

    /**
     * Whether the household is being asked about removing this recipe.
     */
    public bool $removing = false;

    /**
     * The name as it is saved, for the removal question: the field above may hold
     * a new one nobody has saved.
     */
    #[Locked]
    public string $savedName = '';

    /**
     * Why a removal was refused, in a sentence, shown beside the Remove button.
     */
    public ?string $removalNote = null;

    /**
     * Fill the form from the recipe, or offer an empty one.
     *
     * The starting values for a new recipe are the middle of each scale — anyone
     * can cook it, half an hour — so the common case is already right.
     */
    public function mount(?Recipe $recipe = null): void
    {
        $this->status = session('status');

        if ($recipe === null || ! $recipe->exists) {
            $this->cookableBy = CookableBy::Both->value;
            $this->effortTier = EffortTier::Workhorse30->value;
            $this->ingredients = [$this->blankIngredient()];

            return;
        }

        $recipe->load(['ingredients', 'prepSteps', 'bulkIngredients']);

        $this->recipeId = (int) $recipe->getKey();
        $this->name = $recipe->name;
        $this->savedName = $recipe->name;
        $this->cookableBy = $recipe->cookable_by->value;
        $this->effortTier = $recipe->effort_tier->value;
        $this->kidOffRamp = (string) $recipe->kid_off_ramp;
        $this->source = (string) $recipe->source;
        $this->toCheck = $recipe->to_check ?? [];
        $this->retired = $recipe->isRetired();
        $this->bulkIngredientIds = $recipe->bulkIngredients->modelKeys();
        $this->fillPhotoFrom($recipe);

        $this->fillIngredientsFrom($recipe);

        $this->prepSteps = $recipe->prepSteps
            ->map(fn ($step): array => [
                'description' => $step->description,
                'lead_time_hours' => (string) $step->lead_time_hours,
            ])
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        return [
            // Unique, because the import in MM-5 keys on the name and two
            // "Chili"s on the plan page would be unreadable anyway.
            'name' => ['required', 'string', 'max:'.RecipeRules::NAME_MAX, Rule::unique('recipes', 'name')->ignore($this->recipeId)],

            'cookableBy' => ['required', Rule::in(array_column(CookableBy::cases(), 'value'))],
            'effortTier' => ['required', Rule::in(array_column(EffortTier::cases(), 'value'))],
            'kidOffRamp' => ['nullable', 'string', 'max:'.RecipeRules::KID_OFF_RAMP_MAX],
            'source' => ['nullable', 'string', 'max:'.RecipeRules::SOURCE_MAX],

            'bulkIngredientIds' => ['array'],
            'bulkIngredientIds.*' => [Rule::exists('bulk_ingredients', 'id')],

            ...$this->photoRules(),

            ...$this->ingredientRules(),

            // At least one, by the household's decision (MM-5): a recipe with
            // nothing to buy or check for would plan a dinner that leaves no
            // trace on the grocery list. A dinner made from what is in the cupboard
            // still lists it, ticked as something we probably already have, so it
            // lands under "Check you have" rather than on the shopping run.
            // Kitchen projects keep an empty list allowed: soaking beans needs
            // nothing bought.
            'ingredients' => ['required', ...$this->ingredientRules()['ingredients']],

            'prepSteps' => ['array', 'max:'.RecipeRules::PREP_STEPS_MAX],
            'prepSteps.*.description' => ['required', 'string', 'max:'.RecipeRules::PREP_STEP_MAX],
            'prepSteps.*.lead_time_hours' => ['required', 'integer', 'min:0', 'max:'.RecipeRules::LEAD_TIME_HOURS_MAX],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'name.required' => 'Give the recipe a name.',
            'name.unique' => 'There is already a recipe with that name. Open that one instead, or rename this.',
            'name.max' => 'Keep the name to 120 characters or fewer.',

            'cookableBy.*' => 'Say who is willing to cook it.',
            'effortTier.*' => 'Say how much cooking it is.',
            'kidOffRamp.max' => 'Keep the kid off-ramp to 1000 characters or fewer.',
            'source.max' => 'Keep where it is from to '.RecipeRules::SOURCE_MAX.' characters or fewer.',

            'bulkIngredientIds.*.exists' => 'One of those bulk ingredients no longer exists. Untick it and save again.',

            ...$this->photoMessages(),

            ...$this->ingredientMessages(),
            'ingredients.required' => 'Add at least one ingredient. Something you already have counts: tick '
                .'“Something we probably already have” and it goes under “Check you have” instead of on the shopping list.',

            'prepSteps.max' => 'That is more prep steps than one recipe needs.',
            'prepSteps.*.description.required' => 'Say what the prep step is, or remove the row.',
            'prepSteps.*.description.max' => 'Keep a prep step to 255 characters or fewer.',
            'prepSteps.*.lead_time_hours.required' => 'Say how many hours before dinner it happens. Use 0 for the night of.',
            'prepSteps.*.lead_time_hours.integer' => 'Give the lead time as a whole number of hours.',
            'prepSteps.*.lead_time_hours.min' => 'A lead time cannot be negative.',
            'prepSteps.*.lead_time_hours.max' => 'A week ahead is as far as a prep reminder goes. Use 168 hours or fewer.',
        ];
    }

    /**
     * Save the recipe, its tags, its ingredients and its prep steps, or none of
     * them.
     */
    public function save(): void
    {
        $this->tidyInput();
        $this->validate();

        $photo = $this->preparePhoto();
        $replaced = null;
        $saved = false;

        try {
            $recipe = $this->writeRecipe($photo, $replaced);
            $saved = true;
        } finally {
            $this->settlePhoto($photo, $saved, $replaced);
        }

        session()->flash('status', $recipe->name.' is saved'.match (true) {
            $photo === null => '.',
            $photo['photo'] === null => ', without a photo.',
            default => ', with its photo.',
        });

        $this->redirect(route('recipes'), navigate: true);
    }

    /**
     * The recipe, its tags, its ingredients, its prep steps and its photo, in one
     * transaction.
     *
     * @param  array{photo: string|null, photo_link: string|null}|null  $photo
     * @param  string|null  $replaced  set to the photo key the database held before
     */
    private function writeRecipe(?array $photo, ?string &$replaced): Recipe
    {
        return DB::transaction(function () use ($photo, &$replaced): Recipe {
            // Locked, so two phones saving a photo at once cannot both read the
            // same old key and leave one of the new photos unreferenced.
            $recipe = Recipe::query()->lockForUpdate()->findOrNew($this->recipeId);

            $recipe->fill([
                'name' => $this->name,
                'cookable_by' => $this->cookableBy,
                'effort_tier' => $this->effortTier,
                'kid_off_ramp' => $this->kidOffRamp === '' ? null : $this->kidOffRamp,
                'source' => $this->source === '' ? null : $this->source,
                // Saving here is the household's check of anything a recipe
                // file left to them (MM-29), so the picker may now choose it.
                // The rows' guessed marks go with the rewrite below.
                'to_check' => null,
            ]);

            if ($photo !== null) {
                // The key as the database has it, which another phone may have
                // changed since this page opened: that is the file to delete.
                $replaced = $recipe->photo;
                $recipe->fill($photo);
            }

            $recipe->save();

            $recipe->bulkIngredients()->sync(array_map('intval', $this->bulkIngredientIds));

            $this->saveIngredientsFor($recipe);
            $this->savePrepSteps($recipe);

            return $recipe;
        });
    }

    /**
     * Open the question: what removing this recipe would touch.
     */
    public function confirmRemove(): void
    {
        $this->removing = $this->recipeId !== null;
        $this->removalNote = null;
        unset($this->usage);
    }

    public function cancelRemove(): void
    {
        $this->removing = false;
    }

    /**
     * Take it out of the vault, and tell the household on the vault what that did
     * to the plan.
     */
    public function retire(): void
    {
        $model = $this->recipeId === null ? null : Recipe::query()->find($this->recipeId);

        if ($model === null) {
            $this->backToTheVault('That recipe is already gone.');

            return;
        }

        try {
            $removal = (new Retirement)->retire($model);
        } catch (Throwable $failure) {
            // Nothing was removed (the change is rolled back), so the recipe stays
            // in the vault and the page says why (MM-24 review).
            $this->refused(Refusal::of($failure) ?? throw $failure);

            return;
        }

        $this->backToTheVault($removal->describe());
    }

    /**
     * Delete the row itself, which is only possible while nothing points at it.
     *
     * Checked here as well as in the panel: a page left open while the plan moved
     * on would otherwise offer a button that quietly destroys history.
     */
    public function deleteForGood(): void
    {
        $model = $this->recipeId === null ? null : Recipe::query()->find($this->recipeId);

        if ($model === null) {
            $this->backToTheVault('That recipe is already gone.');

            return;
        }

        $name = $model->name;
        $why = MealUsage::of($model)->whyItCannotBeDeleted();

        if (! (new Retirement)->deleteForGood($model)) {
            // Nothing is written: the household asked for the destructive one,
            // and quietly doing the safe one instead would be a different answer
            // to the question they asked.
            $this->refused(sprintf(
                '%s was kept. %s Take it out of the vault instead.',
                $name,
                (string) $why,
            ));

            return;
        }

        $this->backToTheVault($name.' is deleted.');
    }

    /**
     * What still points at this recipe, while the question is open.
     *
     * Computed, so the panel can ask it more than once in a render without
     * repeating the queries.
     */
    #[Computed]
    public function usage(): ?MealUsage
    {
        $recipe = ! $this->removing || $this->recipeId === null ? null : Recipe::query()->find($this->recipeId);

        return $recipe === null ? null : MealUsage::of($recipe);
    }

    private function backToTheVault(string $status): void
    {
        $this->removing = false;
        session()->flash('status', $status);

        $this->redirect(route('recipes'), navigate: true);
    }

    private function refused(string $why): void
    {
        $this->removing = false;
        $this->removalNote = $why;
        unset($this->usage);
    }

    /**
     * Whether a recipe file left this field for the household (MM-29).
     */
    public function waitsForYou(string $field): bool
    {
        return in_array($field, $this->toCheck, true);
    }

    public function addPrepStep(): void
    {
        $this->prepSteps[] = ['description' => '', 'lead_time_hours' => '0'];
    }

    public function removePrepStep(int $index): void
    {
        unset($this->prepSteps[$index]);

        $this->prepSteps = array_values($this->prepSteps);

        $this->resetValidation();
    }

    /**
     * Who may be tagged, under the household's own names.
     *
     * Through HouseholdSettings, like everything that shows a cook to a person
     * (MM-4): rename a cook in Settings and this select renames with it.
     *
     * @return array<string, string>
     */
    public function cookableByOptions(): array
    {
        $options = [];

        foreach (CookableBy::cases() as $case) {
            $options[$case->value] = HouseholdSettings::cookableByLabel($case);
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    public function effortTierOptions(): array
    {
        $options = [];

        foreach (EffortTier::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }

    public function render(): View
    {
        return view('livewire.recipe-editor', [
            'bulkIngredients' => BulkIngredient::query()->orderBy('name')->get(),
        ]);
    }

    /**
     * Rewrite the prep steps, numbering them by the order they are shown in.
     *
     * Prep is a sequence ("soak the beans", then "dice the onions"), and the
     * order on screen is the only order the household has expressed.
     */
    private function savePrepSteps(Recipe $recipe): void
    {
        $recipe->prepSteps()->delete();

        foreach (array_values($this->prepSteps) as $position => $step) {
            $recipe->prepSteps()->create([
                'description' => $step['description'],
                'lead_time_hours' => (int) $step['lead_time_hours'],
                'position' => $position,
            ]);
        }
    }

    /**
     * Trim everything, and drop the rows nobody typed in.
     *
     * A row where every box is empty is not a validation error, it is a row the
     * household added and then thought better of — including the blank one a new
     * recipe starts with.
     */
    private function tidyInput(): void
    {
        // Invisible space too, so a name of one no-break space is refused as
        // empty rather than saved unreadable (MM-29 review).
        $this->name = RecipeRules::tidyText($this->name);
        $this->kidOffRamp = trim($this->kidOffRamp);
        $this->source = trim($this->source);

        $this->tidyIngredients();

        $this->prepSteps = array_values(array_filter(
            array_map(fn (array $row): array => [
                'description' => trim((string) ($row['description'] ?? '')),
                'lead_time_hours' => trim((string) ($row['lead_time_hours'] ?? '')),
            ], $this->prepSteps),
            fn (array $row): bool => $row['description'] !== '' || ! in_array($row['lead_time_hours'], ['', '0'], true),
        ));
    }
}
