<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The kitchen's date a night's dinner was last chosen (MM-27 re-review, B2).
 *
 * A raw split that has to be frozen at the shop (or after its first dinner) can
 * only be frozen then if both dinners were on the plan by then. A hand-pick or a
 * lock made later forms a split nobody could have frozen in time, and the plan
 * must say the raw half will not have kept rather than instruct a freeze. Worked
 * out from the day the note is read, every split said the wrong thing on every
 * day after the shop; this records when the split actually came about.
 *
 * Null for nights planned before this column existed: read as "in time", which is
 * what every note before it assumed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_nights', function (Blueprint $table) {
            $table->date('meal_chosen_on')->nullable()->after('freezer_item_id');
        });
    }

    public function down(): void
    {
        Schema::table('plan_nights', function (Blueprint $table) {
            $table->dropColumn('meal_chosen_on');
        });
    }
};
