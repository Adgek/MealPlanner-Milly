<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a recipe file brings that a typed recipe never needed (MM-29).
 *
 *   - **`recipes.source`**: where the recipe came from, a web address or
 *     "YouTube: …". The vault had nowhere for it. Optional, and editable.
 *   - **`recipes.to_check`**: what the household still has to look at, as a
 *     JSON list — the fields the file left to them (`cookable_by`, `effort_tier`,
 *     `kid_off_ramp`) and `amounts` when an amount was guessed. Null means
 *     nothing to check. A recipe with something to check is in the vault but
 *     not drawn by the picker (MealPool::fromVault()), and saving it in the
 *     editor is the check, which sets it back to null. The household's call.
 *   - **`ingredients.quantity_guessed`**: this row's amount is the agent's guess,
 *     so the editor can point at it. Cleared with the rest when the recipe is
 *     saved in the editor. Kitchen projects share the table and never set it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recipes', function (Blueprint $table) {
            $table->string('source', 500)->nullable()->after('kid_off_ramp');
            $table->json('to_check')->nullable()->after('source');
        });

        Schema::table('ingredients', function (Blueprint $table) {
            $table->boolean('quantity_guessed')->default(false)->after('quantity');
        });
    }

    public function down(): void
    {
        Schema::table('ingredients', function (Blueprint $table) {
            $table->dropColumn('quantity_guessed');
        });

        Schema::table('recipes', function (Blueprint $table) {
            $table->dropColumn(['source', 'to_check']);
        });
    }
};
