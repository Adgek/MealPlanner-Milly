<?php

namespace App\Slack;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The right to send one Slack post, held as a row (MM-9, generalised in MM-13).
 *
 * The once-only rule for every post the app sends: the shopping-day post
 * (`shopping_day_posts`, keyed by the shopping date) and each reminder
 * (`reminder_posts`, keyed by kind and kitchen day). One implementation, so the
 * reminders get exactly MM-9's guarantees:
 *
 *   - `take()` is one `INSERT … IGNORE` on the unique key, falling back to one
 *     `UPDATE … WHERE claimed_at IS NULL` for a claim that was given back. MySQL
 *     arbitrates a race, so two runs cannot both be told yes;
 *   - `release()` gives a claim back only while nothing was confirmed;
 *   - `releaseStale()` re-arms a claim Slack never confirmed, taken before a cut-off
 *     (`--resend`), in one statement;
 *   - `markPosted()` records Slack's yes, which is never undone.
 */
final class PostClaim
{
    /**
     * @param  array<string, string>  $key  the columns that name this post, and their values
     */
    public function __construct(
        private readonly string $table,
        private readonly array $key,
    ) {}

    /**
     * Take the right to post. True for exactly one caller.
     */
    public function take(): bool
    {
        $now = CarbonImmutable::now();

        $inserted = DB::table($this->table)->insertOrIgnore([
            ...$this->key,
            'claimed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($inserted === 1) {
            return true;
        }

        return $this->row()
            ->whereNull('claimed_at')
            ->update(['claimed_at' => $now, 'updated_at' => $now]) === 1;
    }

    /**
     * Give the claim back, for a post Slack did not take. Never clears a post that
     * went out.
     */
    public function release(): void
    {
        $this->row()
            ->whereNull('posted_at')
            ->update(['claimed_at' => null, 'updated_at' => CarbonImmutable::now()]);
    }

    /**
     * Give back a claim nobody can still be acting on: one Slack never confirmed,
     * taken before $claimedBefore. True when it was given back.
     */
    public function releaseStale(CarbonImmutable $claimedBefore): bool
    {
        return $this->row()
            ->whereNull('posted_at')
            ->whereNotNull('claimed_at')
            ->where('claimed_at', '<=', $claimedBefore->utc())
            ->update(['claimed_at' => null, 'updated_at' => CarbonImmutable::now()]) === 1;
    }

    /**
     * Write more of the record while the claim is held: what a reminder covers, say.
     *
     * @param  array<string, mixed>  $columns
     */
    public function note(array $columns): void
    {
        $this->row()->update([...$columns, 'updated_at' => CarbonImmutable::now()]);
    }

    /**
     * Record that Slack took the post, with anything else the record keeps.
     *
     * @param  array<string, mixed>  $also
     */
    public function markPosted(string $slackTs, array $also = []): void
    {
        $this->row()->update([
            'posted_at' => CarbonImmutable::now(),
            'slack_ts' => $slackTs === '' ? null : $slackTs,
            ...$also,
            'updated_at' => CarbonImmutable::now(),
        ]);
    }

    private function row(): Builder
    {
        return DB::table($this->table)->where($this->key);
    }
}
