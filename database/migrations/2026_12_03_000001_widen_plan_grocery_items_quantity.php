<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A list line can be bigger than the ingredient it sums (MM-24).
 *
 * `ingredients.quantity` is decimal(8,2), so the editors refuse anything past
 * 999,999.99. A list line is the sum of every need for one thing across the
 * window, and two dinners at that maximum add to 1,999,999.98, which decimal(8,2)
 * cannot hold: the list's write failed with SQLSTATE 22003 and took the dinner
 * change with it.
 *
 * This widens only the list's own column, to decimal(12,2). AmountLimits::worstLine()
 * is the arithmetic that says it is enough for any line the app can make from what
 * it accepts; the ingredient column stays as it is, because that is where a
 * person types an amount and the editors already refuse what it cannot hold.
 *
 * Every existing value fits the wider column, so nothing is rewritten. Going
 * back would only fail on a line bigger than eight digits, so down() says so.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_grocery_items', function (Blueprint $table) {
            $table->decimal('quantity', 12, 2)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Fails, as it should, if a line bigger than 999,999.99 is stored.
        Schema::table('plan_grocery_items', function (Blueprint $table) {
            $table->decimal('quantity', 8, 2)->nullable()->change();
        });
    }
};
