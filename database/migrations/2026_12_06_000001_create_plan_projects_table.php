<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A kitchen project placed on a plan's prep block (MM-12).
 *
 * Stored, not derived on read, because the plan is the record of what was set for
 * a window (AppPlan.md: "once the meals and any due Kitchen Projects for the window
 * are set, the system outputs the combined ingredients") and because the grocery
 * list is stored too: a placement worked out on read would leave the list the
 * moment the project was marked done — its last_done_on moves — and the household
 * would be told the list had changed after the shop for a batch of soup they had
 * just made. See docs/decisions.md, "What MM-12 added".
 *
 * One row per project per plan. Deleting a plan or a project takes its placements
 * with it; the portions a finished one put in the freezer stay counted on the
 * freezer item.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plan_projects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained()->cascadeOnDelete();
            $table->foreignId('kitchen_project_id')->constrained()->cascadeOnDelete();
            // The prep block it is on: a calendar date inside the plan's window.
            $table->date('prep_date');
            // Why it was due when it was placed (App\Enums\ProjectDueReason).
            $table->string('reason', 20);
            // The kitchen date "done" was tapped. Null until then.
            $table->date('done_on')->nullable();
            $table->timestamps();

            $table->unique(['plan_id', 'kitchen_project_id']);
            $table->index(['kitchen_project_id', 'prep_date']);
            $table->index('prep_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_projects');
    }
};
