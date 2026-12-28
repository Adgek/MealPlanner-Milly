<?php

namespace App\Livewire;

use App\Enums\CookableBy;
use App\Models\BulkIngredient;
use App\Models\Recipe;
use App\Settings\HouseholdSettings;
use App\Vault\Retirement;
use App\Vault\VaultFilter;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\View\View;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The recipe vault (MM-15): what is in it, and the way in.
 *
 * Editing a recipe happens on its own page (RecipeEditor), because a recipe is
 * every field in AppPlan.md's list plus two repeaters. This page is the list: one
 * row per recipe, the whole row the way to its card (RecipeCard, MM-41), which has
 * the way into the editor.
 *
 * Removing a recipe is in its editor now, behind the same confirm panel (MM-38):
 * App\Vault\Retirement retires it and repairs the plan, App\Vault\MealUsage says
 * first what still points at it (docs/decisions.md). What stays here is bringing
 * one back from "Out of the vault", which only ever adds to what the picker can
 * choose.
 *
 * The search field and the chips narrow the list on the page (MM-38). The rules
 * are App\Vault\VaultFilter's; they are kept in the address, so the browser's Back
 * from a recipe lands on the same list.
 */
#[Title('Recipes')]
class Recipes extends Component
{
    /** Where the session keeps the filters this list last showed. */
    private const LAST_FILTERS = 'recipes.filters';

    /**
     * What the last action did, in a sentence. Replaced by each action, and
     * seeded from the flash a redirect from the editor leaves behind.
     */
    public ?string $status = null;

    /** Words to find in a recipe's name or its bulk packs. */
    #[Url(as: 'q', except: '')]
    public string $search = '';

    /** A cook's chip, "me" or "partner", or "" for none. */
    #[Url(except: '')]
    public string $cook = '';

    /** The 15 min chip. */
    #[Url(except: false)]
    public bool $quick = false;

    /** The "splits a bulk pack" chip. */
    #[Url(except: false)]
    public bool $splits = false;

    public function mount(): void
    {
        $this->status = session('status');
    }

    /**
     * Choose a cook's chip, or put it down again. One cook at a time.
     */
    public function chooseCook(string $cook): void
    {
        $this->cook = $this->cook === $cook ? '' : $cook;
    }

    public function toggleQuick(): void
    {
        $this->quick = ! $this->quick;
    }

    public function toggleSplits(): void
    {
        $this->splits = ! $this->splits;
    }

    /**
     * The "All" chip: every recipe in the vault again.
     */
    public function showAll(): void
    {
        $this->search = '';
        $this->cook = '';
        $this->quick = false;
        $this->splits = false;
    }

    public function bringBack(int $recipe): void
    {
        $model = Recipe::query()->find($recipe);

        if ($model === null) {
            $this->status = 'That recipe is already gone.';

            return;
        }

        (new Retirement)->bringBack($model);

        $this->status = $model->name.' is back in the vault, and the picker can choose it again.';
    }

    /**
     * Who may cook a recipe, under the household's own names, one label per tag.
     *
     * Through HouseholdSettings, like everything that shows a cook to a person
     * (MM-4), so renaming a cook in Settings renames them on this list too. Read
     * once per render, not once per row: the search re-renders on every pause in
     * the typing (MM-38 review).
     *
     * @return array<string, string>
     */
    private function cookLabels(): array
    {
        return HouseholdSettings::readingOnce(function (): array {
            $labels = [];

            foreach (CookableBy::cases() as $cookableBy) {
                $labels[$cookableBy->value] = HouseholdSettings::cookableByLabel($cookableBy);
            }

            return $labels;
        });
    }

    /**
     * The list as it was last left, for the way back from a recipe (MM-41). The
     * address keeps the filters for the browser's Back; this keeps them for the
     * card's own link, which has to work after an edit too, when Back would only
     * lead into the editor again.
     */
    public static function lastAddress(): string
    {
        return route('recipes', (array) session(self::LAST_FILTERS, []));
    }

    public function render(): View
    {
        session([self::LAST_FILTERS => array_filter([
            'q' => $this->search,
            'cook' => $this->cook,
            'quick' => (int) $this->quick,
            'splits' => (int) $this->splits,
        ])]);

        $vault = $this->recipes(retired: false);
        $waiting = $vault->filter(fn (Recipe $recipe): bool => $recipe->isWaitingToBeChecked())->count();
        $filter = VaultFilter::from($this->search, $this->cook, $this->quick, $this->splits);
        $cookLabels = $this->cookLabels();

        return view('livewire.recipes', [
            'vault' => $vault,
            'shown' => $vault->filter(fn (Recipe $recipe): bool => $filter->matches(
                $recipe->name,
                $recipe->cookable_by,
                $recipe->effort_tier,
                $recipe->bulkIngredients->pluck('name')->all(),
            )),
            'filter' => $filter,
            'cookLabels' => $cookLabels,
            // The cooks' chips, under the household's names.
            'cookChips' => collect(VaultFilter::COOKS)
                ->mapWithKeys(fn (CookableBy $cook): array => [$cook->value => $cookLabels[$cook->value].' can cook'])
                ->all(),
            'retired' => $this->recipes(retired: true),
            'bulkPackCount' => BulkIngredient::query()->count(),
            // A recipe a file left to check is in the vault but not drawn until
            // it is saved in the editor (MM-29), so it is not counted as one the
            // picker can choose.
            'vaultDescription' => sprintf(
                'These are the recipes the picker can choose for a night. %d of them%s.',
                $vault->count() - $waiting,
                $waiting === 0 ? '' : sprintf(', and %d waiting for you to check', $waiting),
            ),
        ]);
    }

    /**
     * The vault, or what has been taken out of it, in reading order.
     *
     * @return Collection<int, Recipe>
     */
    private function recipes(bool $retired): Collection
    {
        return Recipe::query()
            ->when($retired, fn ($query) => $query->retired(), fn ($query) => $query->inTheVault())
            ->with('bulkIngredients')
            ->withCount(['ingredients', 'prepSteps'])
            ->orderBy('name')
            ->get();
    }
}
