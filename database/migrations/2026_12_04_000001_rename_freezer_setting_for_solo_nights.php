<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Rename `freezer_meals_on_chaos_nights_only` to `freezer_meals_on_solo_or_chaos_nights_only` (MM-18).
 *
 * The stash is for my partner's solo nights as well as chaos nights (AppPlan.md),
 * and the old name could not say so. The Settings page (MM-22) will show whatever
 * key it is given, so the rename has to happen before it does.
 *
 * The old row's value is the household's choice, and it always wins. The seeder only
 * ever adds a missing key and writes the default `true` under the new one, so a seed
 * that runs before this migration leaves the new key saying "on" beside the old one
 * saying "off". So whenever the old row exists, its value is written to the new key
 * (creating it if need be) and the old row is removed. Running it again finds no old
 * row and changes nothing.
 *
 * down() reverses the rename: the new key's value goes back under the old key, so a
 * rolled-back copy of the code, which reads the old key, keeps the household's choice.
 */
return new class extends Migration
{
    private const OLD = 'freezer_meals_on_chaos_nights_only';

    private const NEW = 'freezer_meals_on_solo_or_chaos_nights_only';

    public function up(): void
    {
        DB::transaction(function () {
            $old = DB::table('settings')->where('key', self::OLD)->first();

            if ($old === null) {
                return;
            }

            // The stored JSON text is copied as it is: the household's value, whatever it is.
            DB::table('settings')->updateOrInsert(['key' => self::NEW], ['value' => $old->value]);
            DB::table('settings')->where('key', self::OLD)->delete();
        });
    }

    public function down(): void
    {
        DB::transaction(function () {
            $new = DB::table('settings')->where('key', self::NEW)->first();

            if ($new === null) {
                return;
            }

            DB::table('settings')->updateOrInsert(['key' => self::OLD], ['value' => $new->value]);
            DB::table('settings')->where('key', self::NEW)->delete();
        });
    }
};
