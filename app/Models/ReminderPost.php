<?php

namespace App\Models;

use App\Enums\ReminderKind;
use App\Slack\PostClaim;
use Carbon\CarbonImmutable;
use Database\Factories\ReminderPostFactory;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * The record that a Slack reminder went out (MM-13): one per kind per kitchen day.
 *
 * The same claim as MM-9's shopping-day post (PostClaim): `claim()` is one atomic
 * write, a claim Slack never took is given back with `release()`, and one whose
 * outcome nobody knows is kept until a person re-arms it with `--resend`.
 *
 * @property ReminderKind $kind
 * @property CarbonImmutable $day
 * @property CarbonImmutable|null $claimed_at
 * @property CarbonImmutable|null $posted_at
 * @property string|null $slack_ts
 * @property CarbonImmutable|null $covers_until
 *
 * @method static ReminderPostFactory factory($count = null, $state = [])
 */
class ReminderPost extends Model
{
    /** @use HasFactory<ReminderPostFactory> */
    use HasFactory;

    protected $fillable = [
        'kind',
        'day',
        'claimed_at',
        'posted_at',
        'slack_ts',
        'covers_until',
    ];

    protected function casts(): array
    {
        return [
            'kind' => ReminderKind::class,
            'day' => 'immutable_date',
            'claimed_at' => 'immutable_datetime',
            'posted_at' => 'immutable_datetime',
            'covers_until' => 'immutable_datetime',
        ];
    }

    /**
     * The once-only claim on one reminder.
     */
    public static function claimOn(ReminderKind $kind, DateTimeInterface $day): PostClaim
    {
        return new PostClaim('reminder_posts', ['kind' => $kind->value, 'day' => $day->format('Y-m-d')]);
    }

    public static function for(ReminderKind $kind, DateTimeInterface $day): ?self
    {
        return self::query()
            ->where('kind', $kind->value)
            ->where('day', $day->format('Y-m-d'))
            ->first();
    }

    /**
     * Where the last prep reminder before this day stopped: its `covers_until`, or null
     * when none has gone out. The next one starts there (ReminderTiming::prepCovers()).
     *
     * A reminder still claimed counts, sent or never confirmed, since it may be in the
     * channel; one given back (Slack said no) does not, since nothing of it arrived.
     */
    public static function lastPrepCoverBefore(DateTimeInterface $day): ?CarbonImmutable
    {
        return self::query()
            ->where('kind', ReminderKind::Prep->value)
            ->where('day', '<', $day->format('Y-m-d'))
            ->whereNotNull('claimed_at')
            ->whereNotNull('covers_until')
            ->orderByDesc('day')
            ->first()
            ?->covers_until;
    }

    /**
     * Has Slack taken this reminder?
     */
    public function isPosted(): bool
    {
        return $this->posted_at !== null;
    }
}
