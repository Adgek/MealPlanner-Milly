<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Take the household's reason back out of the planner's note on nights off
 * (MM-20).
 *
 * Until MM-20 the picker handed a night off the household's own reason as its
 * note, so `pick_note` and `override_note` both read "Out for dinner" — although
 * `pick_note` was added as "the picker talking" and "deliberately not
 * override_note". The plan page printed the reason twice, and MM-9's post would
 * have. The code no longer copies it; this clears the copies already stored.
 *
 * Every night-off row is cleared, not just the ones whose two notes still match:
 * the planner has never had anything of its own to say about a night off — the
 * only other note it writes is "Kept …: nothing else fits.", which needs a
 * dinner — so a night off's `pick_note` can only ever have been a copy, if an
 * older one. `override_note`, the household's words, is not touched.
 *
 * Nothing to undo: putting the copies back would be putting the bug back.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('plan_nights')
            // The stored value, not NightSelection::NightOff->value: a migration
            // describes the data as it was on this date, and must not change
            // meaning if the enum ever does.
            ->where('selection', 'night_off')
            ->whereNotNull('pick_note')
            ->update(['pick_note' => null]);
    }

    public function down(): void
    {
        //
    }
};
