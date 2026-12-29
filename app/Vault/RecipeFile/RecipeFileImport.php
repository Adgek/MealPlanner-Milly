<?php

namespace App\Vault\RecipeFile;

use App\Enums\CookableBy;
use App\Enums\EffortTier;
use App\Models\Ingredient;
use App\Models\Recipe;
use App\Support\DatabaseErrors;
use App\Support\ListedOnce;
use App\Vault\BulkPackShelf;
use App\Vault\RecipeRules;
use Closure;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Saves a recipe read from a recipe file (MM-29). The one door from a
 * RecipeDraft to the database, the way the editor's save is the door from the
 * form.
 *
 * Everything is one transaction — the recipe, its bulk-pack tags (and any new
 * pack), its ingredients, its prep steps — so a file is saved whole or not at
 * all, as the editor saves (MM-15).
 *
 * The household's rules for a file (asked in MM-29, MM-5):
 *
 *   - **A name already in the vault is never a second recipe.** create() refuses
 *     with RecipeNameTaken, and the page asks: replace that recipe, or save this
 *     one under another name. Names compare as the column does (case and
 *     accents ignored), retired recipes included.
 *   - **Replacing keeps the recipe.** Same row, so its cooking history, the
 *     nights it is planned on and whether it is retired stay as they were. Its
 *     fields, ingredients, prep steps and pack tags are rewritten from the file,
 *     as an editor save rewrites them. Nothing else is deleted (MM-5).
 *   - **A field the file leaves to the household is saved and flagged**, and the
 *     recipe is not planned until it is saved in the editor (`to_check`). When
 *     replacing, a field the household already answered keeps their answer and
 *     is not asked again: the agent cannot know better than they do.
 *   - **A file that doesn't say how to cook it doesn't wipe the steps the recipe
 *     has** (MM-50). A file that does replaces them, like its other fields.
 *   - **A health rating the recipe already has stays** (MM-47), whatever the file
 *     says. One nobody has rated takes the file's, and a file with no rating leaves
 *     it not rated. A rating is never something to check.
 *   - **Bulk packs and store sections match what the household already has**,
 *     whether a pack is listed in `bulk_packs` or marked on its row (MM-28),
 *     ignoring case and accents (ListedOnce, the columns' own comparison). A pack
 *     is created only when new, with no fridge life of its own (the Settings
 *     default applies); a section takes the spelling already in use, so
 *     "produce" joins "Produce" on the grocery list rather than heading a second
 *     aisle.
 */
final class RecipeFileImport
{
    /** How many times one save is tried when another save gets in its way. */
    private const ATTEMPTS = 3;

    /**
     * The recipe already called this, retired or not, if there is one.
     */
    public function recipeNamed(string $name): ?Recipe
    {
        // The column is utf8mb4_unicode_ci, so this is the unique index's own
        // comparison: "chili" finds "Chili".
        return Recipe::query()->where('name', $name)->first();
    }

    /**
     * Save the file as a new recipe.
     *
     * @throws RecipeNameTaken when the name is already in the vault
     * @throws RecipeFileRefused when the vault cannot take it (too many packs), or
     *                           something else kept being saved at the same moment
     */
    public function create(RecipeDraft $draft): RecipeFileSaved
    {
        return $this->attempt($draft, function () use ($draft): RecipeFileSaved {
            $taken = Recipe::query()->where('name', $draft->name)->lockForUpdate()->first();

            if ($taken !== null) {
                throw new RecipeNameTaken($taken);
            }

            return $this->write(new Recipe, $draft, replacing: false);
        });
    }

    /**
     * Rewrite an existing recipe from the file, keeping the recipe itself.
     *
     * The recipe must still be the one the household was asked about: still
     * there, and still called what the file calls it (compared as the column
     * compares names). A rename in the editor between the question and the
     * answer means the household said yes about a different recipe.
     *
     * @throws RecipeFileRefused when the recipe has gone or been renamed, or the
     *                           vault cannot take it
     */
    public function replace(RecipeDraft $draft, int $recipeId): RecipeFileSaved
    {
        return $this->attempt($draft, function () use ($draft, $recipeId): RecipeFileSaved {
            $recipe = Recipe::query()->lockForUpdate()->find($recipeId);

            if ($recipe === null) {
                throw new RecipeFileRefused(
                    ['The recipe it was going to replace has been deleted since. Upload the file again to add it.'],
                    $draft->name,
                );
            }

            if (! Recipe::query()->whereKey($recipeId)->where('name', $draft->name)->exists()) {
                throw new RecipeFileRefused([sprintf(
                    '%s is not called %s any more, so it was not replaced. Upload the file again to be asked afresh.',
                    $recipe->name,
                    $draft->name,
                )], $draft->name);
            }

            return $this->write($recipe, $draft, replacing: true);
        });
    }

    /**
     * Run one save in a transaction, trying again when another save got in the
     * way (MM-29 review).
     *
     * Two phones uploading the same new name both take gap locks on the missing
     * row (and on a missing pack), and MySQL breaks the deadlock by rolling one
     * back. The next attempt reads what the other committed, so it asks about the
     * duplicate or reuses the pack instead of failing. A unique-index clash is
     * the same race seen one statement later, and gets the same retry. When it
     * still does not clear, the household is told to upload again, in a
     * sentence rather than a database error. Nothing from the file was written.
     *
     * @param  Closure(): RecipeFileSaved  $save
     */
    private function attempt(RecipeDraft $draft, Closure $save): RecipeFileSaved
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction($save);
            } catch (UniqueConstraintViolationException $clash) {
                if ($attempt < self::ATTEMPTS) {
                    continue;
                }

                throw $this->clash($draft, $clash);
            } catch (QueryException|DeadlockException $failure) {
                if (! DatabaseErrors::isLockConflict($failure)) {
                    throw $failure;
                }

                if ($attempt < self::ATTEMPTS) {
                    continue;
                }

                throw new RecipeFileRefused(
                    ['Something else was being saved at the same moment, so nothing from this file was. Upload it again.'],
                    $draft->name,
                );
            }
        }
    }

    private function write(Recipe $recipe, RecipeDraft $draft, bool $replacing): RecipeFileSaved
    {
        $toCheck = [];
        $kept = [];

        // A field left to the household: on a recipe they have already answered,
        // their answer stands. Otherwise the file's suggestion, or the editor's
        // own starting value, goes in and is flagged.
        $cookableBy = $draft->cookableBy;
        $effortTier = $draft->effortTier;
        $kidOffRamp = $draft->kidOffRamp;

        // Answered means the household has seen it: the recipe was saved in the
        // editor since a file left the field open. A value still on the
        // recipe's own to_check is a placeholder or a suggestion the household
        // never looked at, and is asked again (MM-29 review: a replace used to
        // take the placeholder "both" for their answer).
        $stillOpen = $replacing ? ($recipe->to_check ?? []) : [];

        foreach ($draft->waitingOnHousehold as $field) {
            $answered = $replacing && ! in_array($field, $stillOpen, true) && match ($field) {
                'cookable_by', 'effort_tier' => true,
                'kid_off_ramp' => filled($recipe->kid_off_ramp),
                default => false,
            };

            if ($answered) {
                $kept[] = $field;

                continue;
            }

            $toCheck[] = $field;
        }

        if (in_array('cookable_by', $kept, true)) {
            $cookableBy = $recipe->cookable_by;
        }

        if (in_array('effort_tier', $kept, true)) {
            $effortTier = $recipe->effort_tier;
        }

        if (in_array('kid_off_ramp', $kept, true)) {
            $kidOffRamp = $recipe->kid_off_ramp;
        }

        if (in_array(RecipeFileFormat::GUESSED_AMOUNTS, $draft->toCheck(), true)) {
            $toCheck[] = RecipeFileFormat::GUESSED_AMOUNTS;
        }

        $cookSteps = $draft->cookSteps;

        if ($replacing && $cookSteps === [] && filled($recipe->cook_steps)) {
            $cookSteps = $recipe->cook_steps;
            $kept[] = 'cook_steps';
        }

        // Null on a new recipe too, so one line covers both.
        $healthiness = $recipe->healthiness ?? $draft->healthiness;

        if ($draft->healthiness !== null && $healthiness !== $draft->healthiness) {
            $kept[] = 'healthiness';
        }

        $recipe->fill([
            // Replacing keeps the household's spelling: "chili" in a file
            // replaces "Chili" and it is still "Chili" on the plan.
            'name' => $replacing ? $recipe->name : $draft->name,
            // The editor's starting values, as a new recipe opens with (MM-15):
            // flagged, and not planned until the household has saved it.
            'cookable_by' => $cookableBy ?? CookableBy::Both,
            'effort_tier' => $effortTier ?? EffortTier::Workhorse30,
            'healthiness' => $healthiness,
            'kid_off_ramp' => $kidOffRamp,
            'cook_steps' => $cookSteps === [] ? null : $cookSteps,
            // A file with no source does not wipe the one the recipe has.
            'source' => $draft->source ?? ($replacing ? $recipe->source : null),
            'to_check' => $toCheck === [] ? null : $toCheck,
        ])->save();

        [$packIds, $newPacks] = $this->packs($draft);
        $recipe->bulkIngredients()->sync($packIds);

        $this->writeIngredients($recipe, $draft);
        $this->writePrepSteps($recipe, $draft);

        return new RecipeFileSaved($recipe, $replacing, $newPacks, $kept);
    }

    /**
     * The ids of the packs the file names, making the ones that are new: its
     * `bulk_packs` and its rows marked `"bulk_pack": true`, each pack once
     * (RecipeDraft::packs(), MM-28). Found or made as the editor's marked rows
     * are (BulkPackShelf), so a file and a typed recipe share one pack.
     *
     * @return array{0: array<int, int>, 1: array<int, string>}
     */
    private function packs(RecipeDraft $draft): array
    {
        $ids = [];
        $new = [];

        foreach ($draft->packs() as $where => $name) {
            [$pack, $made] = BulkPackShelf::findOrMake($name, function () use ($draft, $where, $name): never {
                throw new RecipeFileRefused([sprintf(
                    '%s: "%s" would be a new pack, and the household already keeps %d, the most there can be. '
                        .'Remove one on the Bulk ingredients page, or name a pack you already have.',
                    $where,
                    $name,
                    RecipeRules::BULK_PACKS_MAX,
                )], $draft->name);
            });

            if ($made) {
                $new[] = $name;
            }

            $ids[] = (int) $pack->getKey();
        }

        return [$ids, $new];
    }

    /**
     * Rewrite the rows, as the editor does (MM-15): nothing points at an
     * ingredient row by id.
     */
    private function writeIngredients(Recipe $recipe, RecipeDraft $draft): void
    {
        $sections = [];

        foreach (Ingredient::query()->whereNotNull('store_section')->distinct()->orderBy('store_section')->pluck('store_section') as $section) {
            $sections[ListedOnce::key($section)] ??= $section;
        }

        $recipe->ingredients()->delete();

        foreach ($draft->ingredients as $ingredient) {
            $section = $ingredient->storeSection;

            if ($section !== null) {
                $section = $sections[ListedOnce::key($section)] ??= $section;
            }

            $recipe->ingredients()->create([
                'name' => $ingredient->name,
                'quantity' => $ingredient->amount,
                'quantity_guessed' => $ingredient->amountGuessed,
                'unit' => $ingredient->unit,
                'store_section' => $section,
                'pantry_basic' => $ingredient->pantryBasic,
            ]);
        }
    }

    private function writePrepSteps(Recipe $recipe, RecipeDraft $draft): void
    {
        $recipe->prepSteps()->delete();

        foreach ($draft->prepSteps as $position => $step) {
            $recipe->prepSteps()->create([
                'description' => $step->description,
                'lead_time_hours' => $step->hoursAhead,
                'position' => $position,
            ]);
        }
    }

    /**
     * Something else saved the same name, or the same new pack, in the moment
     * between the check and the write. The transaction is rolled back.
     */
    private function clash(RecipeDraft $draft, UniqueConstraintViolationException $clash): RecipeNameTaken|RecipeFileRefused
    {
        $taken = $this->recipeNamed($draft->name);

        if ($taken !== null && str_contains($clash->getMessage(), 'recipes_name_unique')) {
            return new RecipeNameTaken($taken);
        }

        return new RecipeFileRefused(
            ['Something else was saved at the same moment, so nothing from this file was. Upload it again.'],
            $draft->name,
        );
    }
}
