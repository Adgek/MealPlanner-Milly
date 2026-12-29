<?php

namespace App\Livewire;

use App\Enums\CookableBy;
use App\Enums\EffortTier;
use App\Enums\Healthiness;
use App\Livewire\Concerns\ComesFromThePlan;
use App\Livewire\Concerns\EditsIngredients;
use App\Livewire\Concerns\EditsPhoto;
use App\Models\BulkIngredient;
use App\Models\Recipe;
use App\Planning\BulkPack;
use App\Review\Refusal;
use App\Settings\HouseholdSettings;
use App\Support\DatabaseErrors;
use App\Support\ListedOnce;
use App\Vault\BulkMarks;
use App\Vault\BulkPackShelf;
use App\Vault\CookingSteps;
use App\Vault\MealUsage;
use App\Vault\RecipeRules;
use App\Vault\Retirement;
use Closure;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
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
 * the writes (the recipe, the bulk tags and any new pack, the ingredients, the
 * prep steps) go in one transaction, so there is no half-saved recipe to puzzle
 * over later.
 *
 * **Bulk packs are marked on the ingredient rows (MM-28).** A marked row is "a
 * bulk pack named like this row": saving tags the recipe with the pack of that
 * name, made if it is new. The mark is read back from the tags, so the row and
 * the recipe's packs cannot disagree. A pack no row is named like ("Lean ground
 * beef" drawing on "Ground beef") is a checkbox under "Other bulk packs", and a
 * pack is only ever in one of the two places (BulkMarks::reconcile()).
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
    use ComesFromThePlan;
    use EditsIngredients;
    use EditsPhoto;

    /**
     * Which recipe this is, or null while it is being added.
     */
    public ?int $recipeId = null;

    public string $name = '';

    public string $cookableBy = '';

    public string $effortTier = '';

    /**
     * How healthy the household says it is (MM-46), or "" when nobody has rated it.
     */
    public string $healthiness = '';

    public string $kidOffRamp = '';

    /**
     * How to cook it, one line per step (MM-50). One line on its own is a reminder.
     * Apart from the prep steps below, which are what the reminders read.
     */
    public string $cookSteps = '';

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
     * The other bulk packs this recipe draws on, as ids: the ones no ingredient
     * row is named like (MM-28). A pack named like a row is marked on the row.
     * Strings on the way in, which is what a checkbox posts.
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
        $this->healthiness = (string) $recipe->healthiness?->value;
        $this->kidOffRamp = (string) $recipe->kid_off_ramp;
        $this->cookSteps = CookingSteps::toText($recipe->cook_steps);
        $this->source = (string) $recipe->source;
        $this->toCheck = $recipe->to_check ?? [];
        $this->retired = $recipe->isRetired();
        $this->fillPhotoFrom($recipe);

        $this->fillIngredientsFrom($recipe);

        // A row is marked when the recipe splits a pack named like it; the
        // packs no row is named like are the ticks (MM-28).
        [$marks, $this->bulkIngredientIds] = BulkMarks::open(
            array_column($this->ingredients, 'name'),
            $recipe->bulkIngredients->pluck('name', 'id')->all(),
        );

        foreach ($marks as $row => $marked) {
            $this->ingredients[$row]['bulk_pack'] = $marked;
        }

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
            'healthiness' => ['nullable', Rule::in(array_column(Healthiness::cases(), 'value'))],
            'kidOffRamp' => ['nullable', 'string', 'max:'.RecipeRules::KID_OFF_RAMP_MAX],
            'cookSteps' => ['nullable', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                $problem = CookingSteps::problem(CookingSteps::fromText((string) $value));

                if ($problem !== null) {
                    $fail($problem);
                }
            }],
            'source' => ['nullable', 'string', 'max:'.RecipeRules::SOURCE_MAX],

            'bulkIngredientIds' => ['array'],
            'bulkIngredientIds.*' => [Rule::exists('bulk_ingredients', 'id')],

            ...$this->photoRules(),

            ...$this->ingredientRules(),

            // The bulk mark (MM-28). The pack takes the row's name, so the name
            // rules above are the pack's too (120 either way); the fridge life is
            // the bulk ingredients page's own rule.
            'ingredients.*.bulk_pack' => ['boolean', $this->roomForNewPacks()],
            'ingredients.*.fridge_life_days' => [
                'nullable',
                'integer',
                'min:'.BulkPack::SHORTEST_FRIDGE_LIFE_DAYS,
                'max:'.BulkPack::LONGEST_FRIDGE_LIFE_DAYS,
            ],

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
            'healthiness.*' => 'Choose healthy, medium, unhealthy, or not rated yet.',
            'kidOffRamp.max' => 'Keep the kid off-ramp to 1000 characters or fewer.',
            'source.max' => 'Keep where it is from to '.RecipeRules::SOURCE_MAX.' characters or fewer.',

            'bulkIngredientIds.*.exists' => 'One of those bulk ingredients no longer exists. Untick it and save again.',

            ...$this->photoMessages(),

            // Before the general ones: the first message whose key matches wins,
            // and a row's own beats the wildcard.
            ...$this->bulkMarkMessages(),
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
     * Save the recipe, its tags (making any new pack a marked row names), its
     * ingredients and its prep steps, or none of them.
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
            $saved = $recipe !== null;
        } finally {
            $this->settlePhoto($photo, $saved, $replaced);
        }

        // Another save kept getting in the way; the page says so (inOneGo()).
        if ($recipe === null) {
            return;
        }

        session()->flash('status', $recipe->name.' is saved'.match (true) {
            $photo === null => '.',
            $photo['photo'] === null => ', without a photo.',
            default => ', with its photo.',
        });

        // An edit goes back to the recipe it changed (MM-41); a new one to the vault.
        $this->redirect($this->recipeId === null ? route('recipes') : $this->recipeAddress('recipes.show', $recipe), navigate: true);
    }

    /**
     * The recipe, its tags (and any new pack), its ingredients, its prep steps and
     * its photo, in one transaction, tried again when another save got in the way
     * (inOneGo(), MM-28). Null when it kept being in the way.
     *
     * @param  array{photo: string|null, photo_link: string|null}|null  $photo
     * @param  string|null  $replaced  set to the photo key the database held before
     */
    private function writeRecipe(?array $photo, ?string &$replaced): ?Recipe
    {
        $cookSteps = CookingSteps::fromText($this->cookSteps);

        return $this->inOneGo(function () use ($photo, $cookSteps, &$replaced): Recipe {
            // Locked, so two phones saving a photo at once cannot both read the
            // same old key and leave one of the new photos unreferenced.
            $recipe = Recipe::query()->lockForUpdate()->findOrNew($this->recipeId);

            $recipe->fill([
                'name' => $this->name,
                'cookable_by' => $this->cookableBy,
                'effort_tier' => $this->effortTier,
                'healthiness' => $this->healthiness === '' ? null : $this->healthiness,
                'kid_off_ramp' => $this->kidOffRamp === '' ? null : $this->kidOffRamp,
                'cook_steps' => $cookSteps === [] ? null : $cookSteps,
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

            $recipe->bulkIngredients()->sync(array_values(array_unique([
                ...$this->packsFromMarkedRows(),
                ...array_map('intval', $this->bulkIngredientIds),
            ])));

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
     * Keep the rows' marks and the other packs' ticks apart after every change,
     * and fill each marked row's fridge life from its pack (MM-28).
     *
     * A mark changed by hand changes every row of that name with it: one name is
     * one pack (BulkMarks::set()).
     */
    public function updated(string $property): void
    {
        if (preg_match('/^ingredients\.(\d+)\.bulk_pack$/', $property, $match) === 1) {
            $row = (int) $match[1];
            $marks = BulkMarks::set(
                array_column($this->ingredients, 'name'),
                array_map(fn (array $ingredient): bool => (bool) ($ingredient['bulk_pack'] ?? false), $this->ingredients),
                $row,
                (bool) ($this->ingredients[$row]['bulk_pack'] ?? false),
            );

            foreach ($marks as $index => $marked) {
                $this->ingredients[$index]['bulk_pack'] = $marked;
            }
        }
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

    /**
     * The ratings, after "Not rated yet": where a recipe starts, and a way back to it.
     *
     * @return array<string, string>
     */
    public function healthinessOptions(): array
    {
        $options = ['' => Healthiness::labelFor(null)];

        foreach (Healthiness::cases() as $case) {
            $options[$case->value] = Healthiness::labelFor($case);
        }

        return $options;
    }

    /*
     * What each shut card says is inside it (MM-50, x-folding-section's `peek`).
     */

    public function photoPeek(): string
    {
        return match ($this->photoChange()) {
            'upload', 'link' => 'New photo, kept when you save',
            'remove' => 'Comes off when you save',
            default => $this->photo === null ? 'No photo yet' : 'Has a photo',
        };
    }

    public function ingredientsPeek(): string
    {
        $names = $this->filledIn($this->ingredients, 'name');

        return $names === [] ? 'None yet' : count($names).': '.implode(', ', $names);
    }

    public function prepPeek(): string
    {
        return implode(', ', $this->filledIn($this->prepSteps, 'description')) ?: 'Nothing to do ahead';
    }

    /**
     * @param  Collection<int, BulkIngredient>  $packs
     */
    public function otherPacksPeek(Collection $packs): string
    {
        return $packs->whereIn('id', array_map('intval', $this->bulkIngredientIds))->pluck('name')->implode(', ') ?: 'None';
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, string>
     */
    private function filledIn(array $rows, string $field): array
    {
        return array_values(array_filter(array_map(fn (array $row): string => trim((string) ($row[$field] ?? '')), $rows), filled(...)));
    }

    public function render(): View
    {
        $packs = $this->packs();
        $this->reconcileBulkMarks($packs);

        $rowKeys = array_map(fn (array $row): string => ListedOnce::key($row['name'] ?? ''), $this->ingredients);

        return view('livewire.recipe-editor', [
            // The checkboxes are the packs no row is named like: a pack named
            // like a row is marked on the row, so each pack has one control.
            'bulkIngredients' => $packs->reject(fn (BulkIngredient $pack): bool => in_array(ListedOnce::key($pack->name), $rowKeys, true)),
            'anyPacks' => $packs->isNotEmpty(),
            'bulkNotes' => $this->bulkNotes($packs),
            'defaultFridgeLife' => HouseholdSettings::rawSplitFridgeLifeDays(),
        ]);
    }

    /**
     * Every pack the household keeps, in reading order.
     *
     * @return Collection<int, BulkIngredient>
     */
    private function packs(): Collection
    {
        return BulkIngredient::query()->orderBy('name')->get();
    }

    /**
     * BulkMarks::reconcile() on the form, then each marked row's fridge life.
     *
     * The box belongs to the first marked row of each pack (its lead). It is
     * filled from the pack the row is named like when that changes (the row was
     * just marked, or renamed), and remembers what it was filled with, so the
     * save writes it only when the household changed it. A pack still to be
     * made keeps whatever was typed. Every other row's box is empty.
     *
     * @param  Collection<int, BulkIngredient>  $packs
     */
    private function reconcileBulkMarks(Collection $packs): void
    {
        $names = array_map(fn (array $row): string => (string) ($row['name'] ?? ''), $this->ingredients);

        [$marks, $this->bulkIngredientIds] = BulkMarks::reconcile(
            $names,
            array_map(fn (array $row): bool => (bool) ($row['bulk_pack'] ?? false), $this->ingredients),
            $this->bulkIngredientIds,
            $packs->pluck('name', 'id')->all(),
        );

        $leads = BulkMarks::leads($names, $marks);
        $byKey = $packs->keyBy(fn (BulkIngredient $pack): string => ListedOnce::key($pack->name));

        foreach ($this->ingredients as $row => $ingredient) {
            $this->ingredients[$row]['bulk_pack'] = $marks[$row];
            $key = ListedOnce::key($names[$row]);

            if (($leads[$row] ?? null) !== $row) {
                $this->ingredients[$row]['fridge_life_days'] = '';
                $this->ingredients[$row]['fridge_life_was'] = null;
                $this->ingredients[$row]['fridge_life_for'] = '';

                continue;
            }

            if (($ingredient['fridge_life_for'] ?? '') === $key) {
                continue;
            }

            $pack = $byKey->get($key);
            $wasFilled = ($ingredient['fridge_life_was'] ?? null) !== null;

            if ($pack !== null) {
                $this->ingredients[$row]['fridge_life_days'] = (string) $pack->fridge_life_days;
                $this->ingredients[$row]['fridge_life_was'] = (string) $pack->fridge_life_days;
            } else {
                // Typed for a new pack: kept. Filled from another pack: cleared.
                $this->ingredients[$row]['fridge_life_days'] = $wasFilled ? '' : (string) ($ingredient['fridge_life_days'] ?? '');
                $this->ingredients[$row]['fridge_life_was'] = null;
            }

            $this->ingredients[$row]['fridge_life_for'] = $key;
        }
    }

    /**
     * What each marked row's mark will do, said under it: which pack it is, or
     * that a new one will be made.
     *
     * @param  Collection<int, BulkIngredient>  $packs
     * @return array<int, string>
     */
    private function bulkNotes(Collection $packs): array
    {
        $names = array_column($this->ingredients, 'name');
        $leads = BulkMarks::leads($names, array_map(fn (array $row): bool => (bool) ($row['bulk_pack'] ?? false), $this->ingredients));
        $byKey = $packs->keyBy(fn (BulkIngredient $pack): string => ListedOnce::key($pack->name));
        $notes = [];

        foreach ($leads as $row => $lead) {
            $name = (string) ($names[$row] ?? '');

            if ($name === '') {
                $notes[$row] = 'The pack takes the ingredient\'s name.';
            } elseif ($lead !== $row) {
                $notes[$row] = 'The same pack as ingredient '.($lead + 1).'.';
            } elseif (($pack = $byKey->get(ListedOnce::key($name))) !== null) {
                $notes[$row] = 'The '.$pack->name.' pack. Its fridge life is shared by every recipe that splits it.';
            } else {
                $notes[$row] = 'Makes a new bulk pack, '.$name.', when you save.';
            }
        }

        return $notes;
    }

    /**
     * The ids of the packs the marked rows name, making the new ones. Inside
     * the save's transaction.
     *
     * The pack takes the lead row's name as typed. A kept pack's fridge life
     * is written only when the household changed the box
     * (BulkMarks::writesFridgeLife()).
     *
     * @return array<int, int>
     */
    private function packsFromMarkedRows(): array
    {
        $names = array_column($this->ingredients, 'name');
        $ids = [];

        foreach (array_unique(BulkMarks::leads($names, array_column($this->ingredients, 'bulk_pack'))) as $row) {
            $ingredient = $this->ingredients[$row];
            [$pack, $made] = BulkPackShelf::findOrMake($ingredient['name'], function () use ($row): never {
                throw ValidationException::withMessages(["ingredients.{$row}.bulk_pack" => $this->tooManyPacks()]);
            });

            $typed = (string) $ingredient['fridge_life_days'];

            if (BulkMarks::writesFridgeLife($typed, $ingredient['fridge_life_was'], packExists: ! $made)) {
                $pack->update(['fridge_life_days' => $typed === '' ? null : (int) $typed]);
            }

            $ids[] = (int) $pack->getKey();
        }

        return $ids;
    }

    /**
     * Run the save's transaction, and try again when another save got in its
     * way: two phones marking the same new pack at once take gap locks on the
     * missing row, or meet on its unique index. The retry finds the pack the
     * other made and shares it (MM-28, as RecipeFileImport does for files).
     *
     * @template T
     *
     * @param  Closure(): T  $save
     * @return T|null null when it kept being in the way, and the household is told
     */
    private function inOneGo(Closure $save): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction($save);
            } catch (UniqueConstraintViolationException $clash) {
                if (! str_contains($clash->getMessage(), 'bulk_ingredients_name_unique')) {
                    throw $clash;
                }
            } catch (QueryException|DeadlockException $failure) {
                if (! DatabaseErrors::isLockConflict($failure)) {
                    throw $failure;
                }
            }

            if ($attempt >= 3) {
                $this->addError('ingredients', 'Something else was being saved at the same moment, so this was not. Save again.');

                return null;
            }
        }
    }

    /**
     * A marked row whose pack would be new, past the most the household keeps.
     */
    private function roomForNewPacks(): Closure
    {
        // Worked out once per save, not once per row.
        $newRows = null;
        $kept = null;

        return function (string $attribute, mixed $value, Closure $fail) use (&$newRows, &$kept): void {
            $row = (int) explode('.', $attribute)[1];
            $newRows ??= $this->newPackRows();

            if (! $value || ! in_array($row, $newRows, true)) {
                return;
            }

            $kept ??= BulkIngredient::query()->count();
            $position = (int) array_search($row, $newRows, true);

            if ($kept + $position + 1 > RecipeRules::BULK_PACKS_MAX) {
                $fail($this->tooManyPacks());
            }
        };
    }

    /**
     * The lead rows whose pack is not kept yet, in order.
     *
     * @return array<int, int>
     */
    private function newPackRows(): array
    {
        $names = array_column($this->ingredients, 'name');
        $rows = [];

        foreach (array_unique(BulkMarks::leads($names, array_column($this->ingredients, 'bulk_pack'))) as $row) {
            if (($names[$row] ?? '') !== '' && BulkPackShelf::find($names[$row]) === null) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    private function tooManyPacks(): string
    {
        return sprintf(
            'That would be a new bulk pack, and the household already keeps %d bulk packs, the most there can be. '
                .'Remove one on the bulk ingredients page, or mark a row named like a pack you have.',
            RecipeRules::BULK_PACKS_MAX,
        );
    }

    /**
     * @return array<string, string>
     */
    private function bulkMarkMessages(): array
    {
        $messages = [
            'ingredients.*.fridge_life_days.integer' => 'Give the fridge life as a whole number of days, or leave it empty.',
            'ingredients.*.fridge_life_days.min' => 'A raw split has to keep for at least a day.',
            'ingredients.*.fridge_life_days.max' => 'Two weeks in the fridge is not a raw split. Use '.BulkPack::LONGEST_FRIDGE_LIFE_DAYS.' days or fewer.',
        ];

        foreach ($this->ingredients as $row => $ingredient) {
            if ($ingredient['bulk_pack'] ?? false) {
                $messages["ingredients.{$row}.name.required"] = 'Name the ingredient: a bulk pack is named after its row.';
            }
        }

        return $messages;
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
        // As it will be stored, so "Step 3" in a refusal is the third line in the box.
        $this->cookSteps = CookingSteps::toText(CookingSteps::fromText($this->cookSteps));
        $this->source = trim($this->source);

        $this->tidyIngredients();
        $this->reconcileBulkMarks($this->packs());

        $this->prepSteps = array_values(array_filter(
            array_map(fn (array $row): array => [
                'description' => trim((string) ($row['description'] ?? '')),
                'lead_time_hours' => trim((string) ($row['lead_time_hours'] ?? '')),
            ], $this->prepSteps),
            fn (array $row): bool => $row['description'] !== '' || ! in_array($row['lead_time_hours'], ['', '0'], true),
        ));
    }
}
