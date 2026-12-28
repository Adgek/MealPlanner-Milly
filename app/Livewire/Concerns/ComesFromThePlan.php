<?php

namespace App\Livewire\Concerns;

use App\Models\Recipe;
use Livewire\Attributes\Locked;

/**
 * A recipe's page that knows it was opened from the plan (MM-42), so its card leads back
 * there and not to the vault's list.
 *
 * It is in the address (`?plan=2026-12-30`, the shop the dish was planned for), not in the
 * session: a plan in another tab, or one the browser's Back brought up without asking the
 * app, would leave the session saying the wrong thing. The card, its Edit button and the
 * editor's way out all hand it on.
 */
trait ComesFromThePlan
{
    /** The shopping date of the plan this was opened from, or null when it was the vault's list. */
    #[Locked]
    public ?string $fromPlan = null;

    public function mountComesFromThePlan(): void
    {
        $date = request()->query('plan');

        // Only ever handed back to /plan, which ignores a date it doesn't offer.
        $this->fromPlan = is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) === 1 ? $date : null;
    }

    /**
     * One of the recipe's own pages, still knowing where it was opened from.
     */
    protected function recipeAddress(string $route, Recipe|int $recipe): string
    {
        return route($route, array_filter(['recipe' => $recipe, 'plan' => $this->fromPlan]));
    }
}
