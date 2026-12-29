<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How to cook a recipe (MM-50): a list of steps, or one line as a reminder.
 *
 * Null means nobody has written any, which is where every recipe saved before this
 * starts. Apart from `recipe_prep_steps` on purpose: those drive the reminders, and
 * these never do.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recipes', function (Blueprint $table) {
            $table->json('cook_steps')->nullable()->after('kid_off_ramp');
        });
    }

    public function down(): void
    {
        Schema::table('recipes', function (Blueprint $table) {
            $table->dropColumn('cook_steps');
        });
    }
};
