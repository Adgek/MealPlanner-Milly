<?php

namespace App\Livewire;

use App\Grocery\GrocerySectionOrder;
use App\Livewire\Concerns\ComesFromThePlan;
use App\Models\BulkIngredient;
use App\Models\Recipe;
use App\Models\RecipePrepStep;
use App\Settings\HouseholdSettings;
use App\Vault\IngredientCard;
use App\Vault\RecipeGlance;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One recipe to read (MM-41): what tapping a recipe opens, on the vault's list and on
 * the plan. Nothing here changes anything; the editor is behind Edit.
 *
 * It says what the dish asks of the household, in the order it happens: what to start
 * ahead, the cooking (with its steps, MM-50), what to keep back for the kids. Then
 * what to buy, apart from what to check for. The rules are App\Vault\RecipeGlance's and
 * App\Vault\IngredientCard's; the look is docs/design.md, "The recipe card".
 */
class RecipeCard extends Component
{
    use ComesFromThePlan;

    #[Locked]
    public Recipe $recipe;

    /**
     * What a save just did, from the editor's flash.
     */
    public ?string $status = null;

    public function mount(Recipe $recipe): void
    {
        $this->recipe = $recipe;
        $this->status = session('status');
    }

    public function render(): View
    {
        $recipe = $this->recipe->loadMissing(['ingredients', 'prepSteps', 'bulkIngredients']);
        $toCheck = $recipe->to_check ?? [];
        $steps = $recipe->prepSteps;

        [$packs, $order] = HouseholdSettings::readingOnce(fn (): array => [
            $recipe->bulkIngredients->mapWithKeys(fn (BulkIngredient $pack): array => [$pack->name => $pack->fridgeLifeDays()])->all(),
            GrocerySectionOrder::fromSettings(),
        ]);

        return view('livewire.recipe-card', [
            'toCheck' => $toCheck,
            // What a recipe file couldn't know holds a stand-in until somebody
            // checks it (MM-29), so the card doesn't state it as a fact.
            'cook' => in_array('cookable_by', $toCheck, true) ? null : HouseholdSettings::cookableByLabel($recipe->cookable_by),
            'effort' => in_array('effort_tier', $toCheck, true) ? null : $recipe->effort_tier,
            // Longest lead first; steps that start together keep the order they were typed in.
            'ahead' => $steps->filter(fn (RecipePrepStep $step): bool => $step->lead_time_hours > 0)->sortByDesc('lead_time_hours'),
            'whileCooking' => $steps->filter(fn (RecipePrepStep $step): bool => $step->lead_time_hours <= 0),
            // Two or more are steps, one is a reminder, none is nothing (MM-50).
            'cookSteps' => $recipe->cook_steps ?? [],
            'cards' => IngredientCard::pair(
                $recipe->ingredients->map->only(['name', 'quantity', 'unit', 'store_section', 'pantry_basic', 'quantity_guessed'])->all(),
                $packs,
                $order,
            ),
            'otherPacks' => IngredientCard::otherPacks($recipe->ingredients->pluck('name')->all(), $packs),
            'site' => RecipeGlance::site($recipe->source),
            'photo' => $recipe->photoUrl('large'),
            'edit' => $this->recipeAddress('recipes.edit', $recipe),
            // Back to where it was opened from: the plan, on the same shop (MM-42), or the
            // vault's list with its search and filters.
            'back' => $this->fromPlan === null ? Recipes::lastAddress() : route('plan', ['shop' => $this->fromPlan]),
        ])->title($recipe->name);
    }
}
