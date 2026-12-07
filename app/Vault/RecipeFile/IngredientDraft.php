<?php

namespace App\Vault\RecipeFile;

/**
 * One ingredient row of a recipe file, read and checked, not yet saved.
 */
final readonly class IngredientDraft
{
    public function __construct(
        public string $name,
        public ?float $amount,
        public ?string $unit,
        public ?string $storeSection,
        public bool $pantryBasic,
        public bool $amountGuessed = false,
    ) {}
}
