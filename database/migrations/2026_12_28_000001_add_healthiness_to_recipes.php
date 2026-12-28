<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How healthy the household says a recipe is (MM-46).
 *
 * App\Enums\Healthiness: healthy, medium or unhealthy. Null means nobody has rated
 * it, which is where every recipe saved before this starts. Nothing fills it in for
 * them: the planner will count null as medium (MM-48) without writing it here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recipes', function (Blueprint $table) {
            $table->string('healthiness')->nullable()->after('effort_tier');
        });
    }

    public function down(): void
    {
        Schema::table('recipes', function (Blueprint $table) {
            $table->dropColumn('healthiness');
        });
    }
};
