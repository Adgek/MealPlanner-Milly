<?php

namespace App\Livewire\Concerns;

use App\Models\Ingredient;
use App\Models\KitchenProject;
use App\Models\Recipe;
use App\Vault\RecipeRules;
use Closure;

/**
 * The "what to buy for it" repeater, shared by the recipe editor and the
 * kitchen-project editor (MM-15).
 *
 * `ingredients` is one polymorphic table for both parents, because the grocery
 * list merges the window's meals with the projects that are due and merging them
 * is then one query (MM-3). The two editors share this for the same reason: an
 * amount typed on a project has to end up in exactly the shape an amount typed
 * on a recipe does, or the merge in MM-7 silently stops matching them up.
 */
trait EditsIngredients
{
    /**
     * Amounts are held as strings: a cleared number field arrives as "" and has
     * to stay empty rather than quietly becoming 0.
     *
     * `quantity_guessed` marks an amount a recipe file guessed (MM-29); it is
     * shown, and cleared by saving.
     *
     * `bulk_pack` and the `fridge_life_*` keys are the recipe editor's bulk mark
     * (MM-28, RecipeEditor). A kitchen project has no packs, so they stay off.
     *
     * @var array<int, array{name: string, quantity: string, unit: string, store_section: string, pantry_basic: bool, quantity_guessed?: bool, bulk_pack?: bool, fridge_life_days?: string, fridge_life_was?: string|null, fridge_life_for?: string}>
     */
    public array $ingredients = [];

    public function addIngredient(): void
    {
        $this->ingredients[] = $this->blankIngredient();
    }

    /**
     * Drop an ingredient row. It leaves the recipe or project when the form is
     * saved, so walking away undoes it.
     */
    public function removeIngredient(int $index): void
    {
        unset($this->ingredients[$index]);

        $this->ingredients = array_values($this->ingredients);

        $this->resetValidation();
    }

    /**
     * The sections already in use, for the list under the box (x-form.suggest).
     *
     * Store sections are free text by decision — they depend on the household's
     * store (MM-3) — so the app suggests rather than constrains. Suggesting
     * matters: "Dairy" and "dairy " would be two sections on the grocery list.
     *
     * @return array<int, string>
     */
    public function storeSections(): array
    {
        return Ingredient::query()
            ->whereNotNull('store_section')
            ->where('store_section', '!=', '')
            ->distinct()
            ->orderBy('store_section')
            ->pluck('store_section')
            ->all();
    }

    protected function fillIngredientsFrom(Recipe|KitchenProject $owner): void
    {
        $this->ingredients = $owner->ingredients
            ->map(fn (Ingredient $ingredient): array => [
                'name' => $ingredient->name,
                'quantity' => $ingredient->quantity === null ? '' : $this->tidyAmount($ingredient->quantity),
                'unit' => (string) $ingredient->unit,
                'store_section' => (string) $ingredient->store_section,
                'pantry_basic' => $ingredient->pantry_basic,
                // Shown beside the amount until the recipe is saved (MM-29).
                'quantity_guessed' => $ingredient->quantity_guessed,
            ])
            ->all();
    }

    /**
     * Rewrite the rows.
     *
     * Deleted and written again rather than matched up one by one: nothing points
     * at an ingredient row by id — MM-7 copies the amounts into
     * `plan_grocery_items` when it builds the list — so there is no identity to
     * preserve, and a rewrite cannot leave a list half updated.
     */
    protected function saveIngredientsFor(Recipe|KitchenProject $owner): void
    {
        $owner->ingredients()->delete();

        foreach ($this->ingredients as $ingredient) {
            $owner->ingredients()->create([
                'name' => $ingredient['name'],
                'quantity' => $ingredient['quantity'] === '' ? null : (float) $ingredient['quantity'],
                'unit' => $ingredient['unit'] === '' ? null : $ingredient['unit'],
                'store_section' => $ingredient['store_section'] === '' ? null : $ingredient['store_section'],
                'pantry_basic' => (bool) $ingredient['pantry_basic'],
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function ingredientRules(): array
    {
        return [
            'ingredients' => ['array', 'max:'.RecipeRules::INGREDIENT_ROWS_MAX],
            'ingredients.*.name' => ['required', 'string', 'max:'.RecipeRules::INGREDIENT_NAME_MAX, $this->notAlreadyOnThisList()],
            // Two decimal places, because that is what the column stores: a third
            // would be rounded away without anybody being told. More than zero,
            // because 0.01 is the smallest amount there is and a zero would put a
            // line on the grocery list telling the household to buy none of it.
            'ingredients.*.quantity' => ['nullable', 'numeric', 'min:'.RecipeRules::AMOUNT_MIN, 'max:'.RecipeRules::AMOUNT_MAX, 'decimal:0,'.RecipeRules::AMOUNT_DECIMALS],
            'ingredients.*.unit' => ['nullable', 'string', 'max:'.RecipeRules::UNIT_MAX],
            'ingredients.*.store_section' => ['nullable', 'string', 'max:'.RecipeRules::STORE_SECTION_MAX],
            'ingredients.*.pantry_basic' => ['boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function ingredientMessages(): array
    {
        return [
            'ingredients.max' => 'That is more ingredients than one list needs.',
            'ingredients.*.name.required' => 'Name the ingredient, or remove the row.',
            'ingredients.*.name.max' => 'Keep an ingredient name to 120 characters or fewer.',
            'ingredients.*.quantity.numeric' => 'Give the amount as a number, like 1 or 0.5. The unit goes in its own box.',
            'ingredients.*.quantity.decimal' => 'Amounts are stored to two decimal places. Round it first.',
            'ingredients.*.quantity.min' => 'An amount has to be more than zero. Leave it empty for '
                .'something you do not measure.',
            'ingredients.*.quantity.max' => 'That is a bigger amount than the list can hold.',
            'ingredients.*.unit.max' => 'Keep the unit short, like lb, g or can.',
            'ingredients.*.store_section.max' => 'Keep the store section to 60 characters or fewer.',
        ];
    }

    /**
     * Trim every box, and drop the rows nobody typed in.
     *
     * A row where every box is empty is not a validation error, it is a row that
     * was added and thought better of — including the blank one a new recipe
     * starts with.
     */
    protected function tidyIngredients(): void
    {
        $this->ingredients = array_values(array_filter(
            array_map(fn (array $row): array => [
                'name' => RecipeRules::tidyText((string) ($row['name'] ?? '')),
                'quantity' => trim((string) ($row['quantity'] ?? '')),
                'unit' => RecipeRules::tidyText((string) ($row['unit'] ?? '')),
                'store_section' => RecipeRules::tidyText((string) ($row['store_section'] ?? '')),
                'pantry_basic' => (bool) ($row['pantry_basic'] ?? false),
                // Kept through a refused save so the mark stays on screen; never
                // written back, since saving is the check (MM-29).
                'quantity_guessed' => (bool) ($row['quantity_guessed'] ?? false),
                // The bulk mark (MM-28). Only the recipe editor shows or saves it.
                'bulk_pack' => (bool) ($row['bulk_pack'] ?? false),
                'fridge_life_days' => trim((string) ($row['fridge_life_days'] ?? '')),
                'fridge_life_was' => isset($row['fridge_life_was']) ? (string) $row['fridge_life_was'] : null,
                'fridge_life_for' => (string) ($row['fridge_life_for'] ?? ''),
            ], $this->ingredients),
            // A row marked as a bulk pack is something the household did, even
            // with no name yet: kept, so the save can ask for the name.
            fn (array $row): bool => $row['name'] !== ''
                || $row['quantity'] !== ''
                || $row['unit'] !== ''
                || $row['store_section'] !== ''
                || $row['bulk_pack'],
        ));
    }

    /**
     * The same thing in the same unit, listed twice.
     *
     * The grocery list merges by name and unit (MM-7), so two identical rows
     * become one line of double the amount with nothing on the recipe saying
     * why. Two different units are a different matter and are left alone: "2
     * clove" and "1 tbsp" of garlic are two things to buy.
     *
     * Only the later row is refused, so the household is pointed at the one they
     * added rather than at both.
     */
    private function notAlreadyOnThisList(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $index = (int) explode('.', $attribute)[1];
            $mine = $this->ingredientKey($this->ingredients[$index] ?? []);

            foreach ($this->ingredients as $other => $row) {
                if ($other < $index && $this->ingredientKey($row) === $mine) {
                    $fail('That ingredient is on this recipe twice. Put the whole amount on one row.');

                    return;
                }
            }
        };
    }

    /**
     * What the grocery list would merge this row on.
     *
     * @param  array<string, mixed>  $row
     */
    private function ingredientKey(array $row): string
    {
        return RecipeRules::ingredientKey($row['name'] ?? '', $row['unit'] ?? '');
    }

    /**
     * @return array{name: string, quantity: string, unit: string, store_section: string, pantry_basic: bool}
     */
    protected function blankIngredient(): array
    {
        return [
            'name' => '',
            'quantity' => '',
            'unit' => '',
            'store_section' => '',
            'pantry_basic' => false,
        ];
    }

    /**
     * "1.00" reads as "1" in a form, and "0.50" as "0.5".
     */
    protected function tidyAmount(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
