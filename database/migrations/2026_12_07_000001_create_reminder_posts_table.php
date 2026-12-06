<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The record that a Slack reminder went out (MM-13).
 *
 * One row per reminder, keyed by its kind (App\Enums\ReminderKind: prep, shop,
 * prep_block, dinner) and the kitchen day it is for. "Never the same reminder
 * twice" is made true here, the way MM-9 made it true for the shopping-day post:
 * every run claims the row first, with one atomic write (App\Slack\PostClaim).
 *
 * Its own table, not rows in shopping_day_posts: that one is keyed by the shopping
 * date alone and carries the post's own columns (the list, MM-10's check-in).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reminder_posts', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);
            // The kitchen day the reminder is for: a calendar date, never an instant.
            $table->date('day');
            // Set when a run takes the reminder. Cleared again only when Slack is sure
            // it did not post, so the next run may send it.
            $table->timestamp('claimed_at')->nullable();
            // Set once Slack has taken it. Never cleared.
            $table->timestamp('posted_at')->nullable();
            $table->string('slack_ts', 32)->nullable();
            // A prep reminder only: the moment its list ran to (its prep time the next
            // day, as the setting was then). The next prep reminder starts here, so no
            // start falls between two of them when the time moves or a day is missed
            // (MM-13 review, B1).
            $table->timestamp('covers_until')->nullable();
            $table->timestamps();

            $table->unique(['kind', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reminder_posts');
    }
};
