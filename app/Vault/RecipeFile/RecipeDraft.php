<?php

namespace App\Vault\RecipeFile;

use App\Enums\CookableBy;
use App\Enums\EffortTier;

/**
 * A recipe as a recipe file describes it: read, checked against the editor's
 * rules, and not yet saved (MM-29).
 *
 * Plain values, so what the file says can be tested without a database, and
 * RecipeFileImport is the only thing that turns it into rows.
 *
 * cookableBy and effortTier are null only when the file left them to the
 * household (waitingOnHousehold); a value given for a waiting field is the
 * agent's suggestion, kept and flagged.
 */
final readonly class RecipeDraft
{
    /**
     * @param  array<int, string>  $waitingOnHousehold  RecipeFileFormat::WAITABLE, in that order
     * @param  array<int, string>  $bulkPacks
     * @param  array<int, IngredientDraft>  $ingredients
     * @param  array<int, PrepStepDraft>  $prepSteps
     */
    public function __construct(
        public string $name,
        public ?CookableBy $cookableBy,
        public ?EffortTier $effortTier,
        public ?string $kidOffRamp,
        public ?string $source,
        public array $waitingOnHousehold,
        public array $bulkPacks,
        public array $ingredients,
        public array $prepSteps,
    ) {}

    /**
     * What the household has to look at before the recipe is planned: the
     * fields left to them, then "amounts" when any amount was guessed. Empty
     * when the file is complete.
     *
     * @return array<int, string>
     */
    public function toCheck(): array
    {
        $toCheck = $this->waitingOnHousehold;

        foreach ($this->ingredients as $ingredient) {
            if ($ingredient->amountGuessed) {
                $toCheck[] = RecipeFileFormat::GUESSED_AMOUNTS;
                break;
            }
        }

        return $toCheck;
    }

    /**
     * The same recipe under another name, for "save it as a different recipe".
     */
    public function named(string $name): self
    {
        return new self(
            $name,
            $this->cookableBy,
            $this->effortTier,
            $this->kidOffRamp,
            $this->source,
            $this->waitingOnHousehold,
            $this->bulkPacks,
            $this->ingredients,
            $this->prepSteps,
        );
    }
}
