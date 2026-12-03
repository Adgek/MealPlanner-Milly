<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The record that a shopping day's plan has been posted (MM-9).
 *
 * One row per shop, keyed by its shopping date. "Never post twice for the same
 * window" is made true here rather than by timing: the scheduler, a second run of
 * the command, or a retry all claim this row first, and the claim is one atomic
 * insert or update, so two runs racing cannot both win (ShoppingDayPost::claim()).
 *
 * It is its own table rather than a column on `plans`, so the record survives a plan
 * being deleted and planned again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shopping_day_posts', function (Blueprint $table) {
            $table->id();
            $table->date('shopping_date')->unique();
            // Set when a run takes the post. Cleared again only when Slack is sure it
            // did not post, so the next run may send it.
            $table->timestamp('claimed_at')->nullable();
            // Set once Slack has taken the post. Never cleared.
            $table->timestamp('posted_at')->nullable();
            // Slack's timestamp for the message: its id in the channel.
            $table->string('slack_ts', 32)->nullable();
            // Whether the grocery list was in the post, or the post said it could not be made.
            $table->boolean('list_posted')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shopping_day_posts');
    }
};
