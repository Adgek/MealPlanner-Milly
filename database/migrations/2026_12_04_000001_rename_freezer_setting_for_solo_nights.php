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
 * The seeder only ever adds a missing setting, so without this a household's stored
 * `false` would be lost: the new key would be written with the default `true`. So
 * the stored value moves to the new key. If the new key is already there (a row
 * written by the new code before this ran), the new key's value wins and the old
 * row is only removed.
 *
 * Nothing to undo: the old key is gone for good, and putting it back would be
 * putting the misleading name back.
 */
return new class extends Migration
{
    private const OLD = 'freezer_meals_on_chaos_nights_only';

    private const NEW = 'freezer_meals_on_solo_or_chaos_nights_only';

    public function up(): void
    {
        $old = DB::table('settings')->where('key', self::OLD)->first();

        if ($old === null) {
            return;
        }

        $newExists = DB::table('settings')->where('key', self::NEW)->exists();

        if ($newExists) {
            DB::table('settings')->where('key', self::OLD)->delete();

            return;
        }

        DB::table('settings')->where('key', self::OLD)->update(['key' => self::NEW]);
    }

    public function down(): void
    {
        //
    }
};
