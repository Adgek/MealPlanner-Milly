<?php

namespace App\Vault\RecipeFile;

/**
 * One prep step of a recipe file, read and checked, not yet saved.
 */
final readonly class PrepStepDraft
{
    public function __construct(
        public string $description,
        public int $hoursAhead,
    ) {}
}
