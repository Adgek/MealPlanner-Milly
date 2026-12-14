<?php

namespace App\Vault;

use App\Models\BulkIngredient;
use Closure;

/**
 * Finds the household's bulk pack by name, or makes it (MM-28, MM-29).
 *
 * The one place a recipe's door makes a pack: the recipe editor's marked rows
 * and a recipe file's packs both come through here, so "ground beef" from either
 * is the "Ground beef" pack already kept, and two recipes that both mark it share
 * one pack.
 *
 * Call it inside the save's transaction. The lookup goes through the column's
 * own comparison (`utf8mb4_unicode_ci`: case and accents ignored) with the row
 * locked, and the unique index on the name refuses a second one if two saves
 * race past each other; the callers retry that (RecipeFileImport::attempt(),
 * RecipeEditor::save()).
 */
final class BulkPackShelf
{
    /**
     * The pack called this, made with no fridge life of its own if there is
     * none (the Settings default applies), and whether it was made just now.
     *
     * A new pack past the most the household keeps (RecipeRules::BULK_PACKS_MAX,
     * what the bulk ingredients page allows) calls `$full`, which throws the
     * caller's own refusal. Counted under a lock on every pack row, so two saves
     * cannot both take the last place.
     *
     * @param  Closure(): never  $full
     * @return array{0: BulkIngredient, 1: bool}
     */
    public static function findOrMake(string $name, Closure $full): array
    {
        $pack = self::find($name, lock: true);

        if ($pack !== null) {
            return [$pack, false];
        }

        if (BulkIngredient::query()->lockForUpdate()->count() >= RecipeRules::BULK_PACKS_MAX) {
            $full();
        }

        return [BulkIngredient::query()->create(['name' => $name, 'fridge_life_days' => null]), true];
    }

    /**
     * The pack called this, compared as the column compares names.
     */
    public static function find(string $name, bool $lock = false): ?BulkIngredient
    {
        $query = BulkIngredient::query()->where('name', $name);

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }
}
