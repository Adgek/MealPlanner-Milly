<?php

namespace App\Models;

use App\Slack\PostClaim;
use Carbon\CarbonImmutable;
use Database\Factories\ShoppingDayPostFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The record that a shopping day's plan went to Slack (MM-9).
 *
 * The one place that says "this shop has been posted". `claim()` is how a run gets
 * the right to post: it is a single atomic write, so two runs racing on the same
 * shop cannot both be told yes. A claim that Slack never took is given back with
 * `release()`; one whose outcome nobody knows is kept, so a person checks the channel
 * before anything is sent again.
 *
 * @property CarbonImmutable $shopping_date
 * @property CarbonImmutable|null $claimed_at
 * @property CarbonImmutable|null $posted_at
 * @property string|null $slack_ts
 * @property bool $list_posted
 * @property CarbonImmutable|null $checked_in_at
 *
 * @method static ShoppingDayPostFactory factory($count = null, $state = [])
 */
class ShoppingDayPost extends Model
{
    /** @use HasFactory<ShoppingDayPostFactory> */
    use HasFactory;

    protected $fillable = [
        'shopping_date',
        'claimed_at',
        'posted_at',
        'slack_ts',
        'list_posted',
        'checked_in_at',
    ];

    protected function casts(): array
    {
        return [
            'shopping_date' => 'immutable_date',
            'claimed_at' => 'immutable_datetime',
            'posted_at' => 'immutable_datetime',
            'list_posted' => 'boolean',
            'checked_in_at' => 'immutable_datetime',
        ];
    }

    /**
     * Take the right to post this shop's plan. True for exactly one caller.
     *
     * One atomic write on the unique shopping date (PostClaim, which the reminders
     * share since MM-13), so two runs racing on the same shop cannot both be told yes.
     */
    public static function claim(CarbonImmutable $shoppingDate): bool
    {
        return self::claimOn($shoppingDate)->take();
    }

    /**
     * Give the claim back, for a post Slack did not take. Never clears a post that
     * went out.
     */
    public static function release(CarbonImmutable $shoppingDate): void
    {
        self::claimOn($shoppingDate)->release();
    }

    /**
     * Give back a claim nobody can still be acting on: one Slack never confirmed,
     * taken before $claimedBefore. True when it was given back.
     *
     * The deliberate re-arm (`milly:post-plan --resend`, MM-9 review). One statement,
     * so a post that is confirmed, or a claim that is still on its way, is left alone
     * however the two race.
     */
    public static function releaseStale(CarbonImmutable $shoppingDate, CarbonImmutable $claimedBefore): bool
    {
        return self::claimOn($shoppingDate)->releaseStale($claimedBefore);
    }

    /**
     * Record that Slack took the post.
     */
    public static function markPosted(CarbonImmutable $shoppingDate, string $slackTs, bool $listPosted): void
    {
        self::claimOn($shoppingDate)->markPosted($slackTs, ['list_posted' => $listPosted]);
    }

    private static function claimOn(CarbonImmutable $shoppingDate): PostClaim
    {
        return new PostClaim('shopping_day_posts', ['shopping_date' => $shoppingDate->toDateString()]);
    }

    /**
     * Record that the outside missed-post check has been told this shop was posted
     * (MM-10). Only ever for a post Slack confirmed.
     */
    public static function markCheckedIn(CarbonImmutable $shoppingDate): void
    {
        DB::table('shopping_day_posts')
            ->where('shopping_date', $shoppingDate->toDateString())
            ->whereNotNull('posted_at')
            ->update(['checked_in_at' => CarbonImmutable::now(), 'updated_at' => CarbonImmutable::now()]);
    }

    public static function forShop(CarbonImmutable $shoppingDate): ?self
    {
        return self::query()->where('shopping_date', $shoppingDate->toDateString())->first();
    }

    /**
     * Has Slack taken this shop's plan?
     */
    public function isPosted(): bool
    {
        return $this->posted_at !== null;
    }
}
