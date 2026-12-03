<?php

namespace App\Planning;

use App\Models\FreezerItem;
use App\Models\Recipe;

/**
 * One meal the household could put on a night by hand, asked before it is offered
 * (MM-19, `MealPlanner::handPickChoicesFor()`).
 *
 * The page leaves out a choice with a refusal, and marks a choice that is already
 * on another night of the window. Neither is the planner refusing a tap: the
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
        return ($this->isFreezer() ? 'freezer:' : 'recipe:').$this->meal->getKey();
    }
}
