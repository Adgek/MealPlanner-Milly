<?php

namespace App\Vault\RecipeFile;

/**
 * One ingredient row of a recipe file, read and checked, not yet saved.
 *
 * `bulkPack` is the row's `"bulk_pack": true` (MM-28): a bulk pack named like
 * the row, as the editor's mark means.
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
        public bool $bulkPack = false,
    ) {}
}
