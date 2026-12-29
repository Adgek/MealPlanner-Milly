<?php

namespace App\Vault\RecipeFile;

use App\Enums\CookableBy;
use App\Enums\EffortTier;
use App\Enums\Healthiness;
use App\Vault\BulkMarks;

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
 *
 * healthiness (MM-47) is null when the file doesn't rate the dish. It is never
 * waited for and never in toCheck(): the household changes it when they want to.
 */
final readonly class RecipeDraft
{
    /**
     * @param  array<int, string>  $waitingOnHousehold  RecipeFileFormat::WAITABLE, in that order
     * @param  array<int, string>  $bulkPacks
     * @param  array<int, IngredientDraft>  $ingredients
     * @param  array<int, PrepStepDraft>  $prepSteps
     * @param  array<int, string>  $cookSteps  how to cook it (MM-50); empty when the file doesn't say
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
        public array $cookSteps = [],
        public ?Healthiness $healthiness = null,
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
     * The bulk packs the recipe splits (MM-28): `bulk_packs`, then the rows
     * marked `"bulk_pack": true` under their own names, each pack once, as the
     * editor's marks and ticks make one list (BulkMarks::union()). Keyed by
     * where the file names it, so a refusal can point there.
     *
     * @return array<string, string>
     */
    public function packs(): array
    {
        $listed = [];

        foreach ($this->bulkPacks as $index => $name) {
            $listed["bulk_packs[{$index}]"] = $name;
        }

        $marked = [];

        foreach ($this->ingredients as $index => $ingredient) {
            if ($ingredient->bulkPack) {
                $marked["ingredients[{$index}].bulk_pack ({$ingredient->name})"] = $ingredient->name;
            }
        }

        /** @var array<string, string> */
        return BulkMarks::union($listed, $marked);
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
            $this->cookSteps,
            $this->healthiness,
        );
    }
}
