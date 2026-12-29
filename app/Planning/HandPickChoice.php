<?php

namespace App\Planning;

use App\Models\FreezerItem;
use App\Models\Recipe;

/**
 * One meal the household could put on a night by hand, asked before it is offered
 * (MM-19, `MealPlanner::handPickChoicesFor()`).
 *
 * The page leaves out a choice with a refusal, and marks a choice that is already
 * on another night of the window or would put unhealthy dinners in a row. Neither is the planner refusing a tap: the
 * planner asks first, so the list never offers what chooseMeal() would refuse.
 */
final readonly class HandPickChoice
{
    public function __construct(
        public Recipe|FreezerItem $meal,
        /** Why this cannot go on the night, in the household's words; null when it can. */
        public ?string $refusal = null,
        /** HandPick::alreadyOn() for the other nights holding this meal; null when none do. */
        public ?string $alreadyOn = null,
        /**
         * For a freezer meal: the portions this night could take, counting the one it
         * already holds (HandPick::portionsAvailable()). Null for a recipe.
         */
        public ?int $portionsAvailable = null,
        /**
         * UnhealthyRow::mark() for an unhealthy recipe that would go over the household's
         * limit on this night (MM-49); null for every other meal. It can still be chosen.
         */
        public ?string $unhealthyRow = null,
    ) {}

    public function choosable(): bool
    {
        return $this->refusal === null;
    }

    public function isFreezer(): bool
    {
        return $this->meal instanceof FreezerItem;
    }

    /**
     * The key the page's choice is stored under: "recipe:7" or "freezer:3".
     */
    public function key(): string
    {
        return self::keyFor($this->meal);
    }

    /**
     * The same key, for a meal before it is wrapped in a choice. The planner groups
     * the other nights by it, so the two must come from one place.
     */
    public static function keyFor(Recipe|FreezerItem $meal): string
    {
        return ($meal instanceof FreezerItem ? 'freezer:' : 'recipe:').$meal->getKey();
    }
}
