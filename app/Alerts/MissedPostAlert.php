<?php

namespace App\Alerts;

use App\Models\ShoppingDayPost;
use App\Planning\ShoppingWindow;
use App\Settings\HouseholdSettings;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Tell the outside missed-post check that a shop's post went out (MM-10).
 *
 * The scheduled `milly:post-plan` calls this after each run with the shops whose post
 * is due. Each one Slack has confirmed and nobody has vouched for yet gets one ping
 * (PostCheckIn::owed()), and the record remembers it. A ping that fails is said and
 * left owed, so the next minute's run tries again; the post itself already went out.
 *
 * What raises the alarm is the silence, on the service's side: no ping by the post
 * time plus its grace period. That covers every way a post can fail to arrive (the
 * machine off, the wifi down, Slack refusing every minute, a post Slack never
 * confirmed) without the house having to notice any of them itself.
 */
final class MissedPostAlert
{
    public function __construct(
        private readonly ?string $url,
    ) {}

    public static function fromConfig(): self
    {
        return new self(config('alerts.missed_post_ping_url'));
    }

    public function isSetUp(): bool
    {
        return CheckIn::isSetUp($this->url);
    }

    /**
     * Ping for each due shop that is owed one. Returns what happened, one sentence a
     * shop, and the problems separately.
     *
     * @param  array<int, ShoppingWindow>  $dueWindows
     * @return array{told: array<int, string>, failed: array<int, string>}
     */
    public function checkIn(array $dueWindows): array
    {
        $told = [];
        $failed = [];

        if (! $this->isSetUp() || $dueWindows === []) {
            return ['told' => $told, 'failed' => $failed];
        }

        $shops = array_map(fn (ShoppingWindow $window): CarbonImmutable => $window->shoppingDate, $dueWindows);

        $records = ShoppingDayPost::query()
            ->whereIn('shopping_date', array_map(fn (CarbonImmutable $shop) => $shop->toDateString(), $shops))
            ->get()
            ->mapWithKeys(fn (ShoppingDayPost $post) => [$post->shopping_date->toDateString() => [
                'posted' => $post->isPosted(),
                'checkedIn' => $post->checked_in_at !== null,
                'postedAt' => $post->posted_at,
            ]])
            ->all();

        foreach (PostCheckIn::owed($shops, $records) as $shop) {
            try {
                (new CheckIn((string) $this->url, 'MISSED_POST_PING_URL'))->ping(sprintf(
                    'The plan for the shop on %s was posted to Slack at %s.',
                    $shop->format('D j M'),
                    $records[$shop->toDateString()]['postedAt']
                        ?->setTimezone(HouseholdSettings::timeZone())
                        ->format('g:i a \o\n D j M'),
                ));
            } catch (Throwable $failure) {
                $failed[] = $failure->getMessage().' The post itself went out; the next run tells the check again.';

                continue;
            }

            ShoppingDayPost::markCheckedIn($shop);
            $told[] = sprintf('Told the missed-post check that the shop on %s was posted.', $shop->format('D j M'));
        }

        return ['told' => $told, 'failed' => $failed];
    }
}
