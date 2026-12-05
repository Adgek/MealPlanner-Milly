<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the outside missed-post check was told this shop's post went out (MM-10).
 *
 * Kept on the post's own record, so each shop is vouched for once, and a ping that
 * failed (the wifi dropped just after Slack answered) is tried again on the next
 * run rather than lost.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shopping_day_posts', function (Blueprint $table) {
            $table->timestamp('checked_in_at')->nullable()->after('list_posted');
        });
    }

    public function down(): void
    {
        Schema::table('shopping_day_posts', function (Blueprint $table) {
            $table->dropColumn('checked_in_at');
        });
    }
};
