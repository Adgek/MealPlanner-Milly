<?php

namespace App\Slack;

use App\Grocery\GroceryList;
use App\Models\Plan;
use App\Models\PlanNight;
use App\Models\ShoppingDayPost;
use App\Planning\MealPlanner;
use App\Planning\ShoppingWindow;
use App\Review\NightCard;
use App\Review\NightCardBuilder;
use App\Settings\HouseholdSettings;
use App\Slack\Exceptions\PlanAlreadyPosted;
use App\Slack\Exceptions\PlanNotPosted;
use App\Slack\Exceptions\PlanPostUnconfirmed;
use App\Slack\Exceptions\SlackNotConfigured;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The shopping-day post: the plan and the list, to the household channel (MM-9).
 *
 * The decisions that live here are in docs/decisions.md ("What MM-9 added"):
 *
 *   - **A post is sent at most once per shop.** `send()` takes the shop's claim
 *     (ShoppingDayPost::claim()) before it plans, composes or calls Slack. A run
 *     that loses the claim is refused with a sentence.
 *   - **A claim is given back only when nothing can have reached Slack**: Slack
 *     refused, the connection was never made, or the plan could not be made. When
 *     the post may be in the channel (no answer, an unreadable answer) the claim is
 *     kept, and only a person re-arms it, with `resend()`, after looking.
 *   - **A list that cannot be made does not stop the dinners**, and a post too long
 *     for one Slack message is cut and points at the plan, so neither one keeps the
 *     household from getting the post.
 */
final class PlanPost
{
    /**
     * How long a claim may be on its way to Slack. Longer than the whole send can take
     * (the Slack call times out at 15 seconds), so a claim older than this is one
     * nobody is still acting on.
     */
    public const IN_FLIGHT_MINUTES = 2;

    public function __construct(
        private readonly ?MealPlanner $planner = null,
    ) {}

    /**
     * The shops whose post is due at this moment, the earliest first. A thin read of
     * the household's settings over PlanPostTiming, which is where the rule is.
     *
     * @return array<int, ShoppingWindow>
     */
    public function dueWindows(DateTimeInterface $now): array
    {
        return PlanPostTiming::due(
            $now,
            HouseholdSettings::shoppingTimes(),
            HouseholdSettings::planPostTime(),
            HouseholdSettings::timeZone(),
        );
    }

    /**
     * The next shop and when its post is due, for a message about why nothing is.
     *
     * @return array{shop: CarbonImmutable, postsAt: CarbonImmutable}
     */
    public function nextPost(DateTimeInterface $now): array
    {
        return PlanPostTiming::nextPost(
            $now,
            HouseholdSettings::shoppingTimes(),
            HouseholdSettings::planPostTime(),
            HouseholdSettings::timeZone(),
        );
    }

    /**
     * The record for this shop, if a run has ever claimed it.
     */
    public function recordFor(ShoppingWindow $window): ?ShoppingDayPost
    {
        return ShoppingDayPost::forShop($window->shoppingDate);
    }

    /**
     * Is this shop's post claimed, never confirmed, and old enough that nobody is still
     * sending it? That is the one state `resend()` re-arms.
     */
    public function isAwaitingResend(ShoppingWindow $window): bool
    {
        $record = $this->recordFor($window);

        return $record !== null
            && ! $record->isPosted()
            && $record->claimed_at !== null
            && ! $this->isInFlight($record);
    }

    /**
     * The command that re-sends this shop's post, as the household types it. Put it
     * mid-sentence, not last: the console adds a full stop to a sentence that has none.
     */
    public function resendCommand(ShoppingWindow $window): string
    {
        return 'docker compose exec app php artisan milly:post-plan --shopping-date='
            .$window->shoppingDate->toDateString().' --resend';
    }

    /**
     * The post exactly as it would be sent, planned and composed inside a
     * transaction that is then rolled back, so nothing is saved. The same code as a
     * real send, as MealPlanner::previewWindow() does for the picks.
     *
     * @return array{text: string, listPosted: bool, note: ?string}
     */
    public function preview(ShoppingWindow $window): array
    {
        DB::beginTransaction();

        try {
            $composed = $this->compose($window);

            return ['text' => $composed['text'], 'listPosted' => $composed['listPosted'], 'note' => $composed['note']];
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Post this shop's plan to the household channel, once.
     *
     * Returns Slack's timestamp for the message, whether the whole list was in it,
     * and a sentence for the person running it when something was left out.
     *
     * @return array{ts: string, listPosted: bool, note: ?string}
     *
     * @throws SlackNotConfigured before anything is planned or claimed
     * @throws PlanAlreadyPosted when this shop was already posted, or a post for it is under way or unconfirmed
     * @throws PlanNotPosted when nothing reached Slack (the claim is given back)
     * @throws PlanPostUnconfirmed when the post may be in the channel (the claim is kept)
     */
    public function send(ShoppingWindow $window): array
    {
        // Before the claim, so a household that has not set Slack up does not get a
        // claimed shop it can never post.
        SlackBot::assertConfigured();

        $shop = $window->shoppingDate;

        if (! ShoppingDayPost::claim($shop)) {
            throw $this->alreadyPosted($window);
        }

        try {
            $composed = $this->compose($window);
        } catch (Throwable $failure) {
            // Nothing reached Slack, so the shop stays open for the next run.
            ShoppingDayPost::release($shop);

            throw $failure;
        }

        try {
            $ts = $this->slack()->post($composed['text']);
        } catch (PlanNotPosted $refused) {
            if ($refused->slackError !== 'msg_too_long') {
                ShoppingDayPost::release($shop);

                throw $refused;
            }

            // Retrying the same text every minute would fail every minute, so send the
            // heading and the way to the plan instead, once.
            $ts = $this->postOnce($window, $composed['short']);
            $composed['listPosted'] = false;
            $composed['note'] = 'The post was too long for one Slack message, so a short one went out that points at the plan.';
        } catch (PlanPostUnconfirmed $unknown) {
            throw $this->withRecovery($unknown, $window);
        }

        ShoppingDayPost::markPosted($shop, $ts, $composed['listPosted']);

        return ['ts' => $ts, 'listPosted' => $composed['listPosted'], 'note' => $composed['note']];
    }

    /**
     * Send again a post Slack never confirmed, once a person has looked in the channel
     * and found it missing (MM-9 review, B2).
     *
     * Never a post Slack confirmed, and never one that is still on its way. Anything
     * else goes through send(), claim and all, so a re-send racing the scheduler still
     * posts the shop once.
     *
     * @return array{ts: string, listPosted: bool, note: ?string}
     */
    public function resend(ShoppingWindow $window): array
    {
        $record = $this->recordFor($window);
        $shop = $window->shoppingDate->format('D j M');

        if ($record !== null && $record->isPosted()) {
            throw new PlanAlreadyPosted(sprintf(
                'The plan for the shop on %s was posted at %s, and Slack confirmed it, so it is not sent again. '
                .'--resend only sends a post Slack never confirmed.',
                $shop,
                $this->kitchenTime($record->posted_at),
            ));
        }

        if ($record !== null && $record->claimed_at !== null) {
            if ($this->isInFlight($record)) {
                throw $this->alreadyPosted($window);
            }

            ShoppingDayPost::releaseStale($window->shoppingDate, $this->inFlightSince());
        }

        return $this->send($window);
    }

    /**
     * The short form, once: given back if Slack refuses it too, kept if Slack goes quiet.
     */
    private function postOnce(ShoppingWindow $window, string $text): string
    {
        try {
            return $this->slack()->post($text);
        } catch (PlanNotPosted $refused) {
            ShoppingDayPost::release($window->shoppingDate);

            throw $refused;
        } catch (PlanPostUnconfirmed $unknown) {
            throw $this->withRecovery($unknown, $window);
        }
    }

    /**
     * The plan for the window, made if it is not yet, composed as the post's text.
     *
     * @return array{text: string, short: string, listPosted: bool, note: ?string}
     */
    private function compose(ShoppingWindow $window): array
    {
        $plan = $this->planner()->planFor($window) ?? $this->planner()->planWindow($window);
        $plan->load(['nights.recipe', 'nights.freezerItem']);

        // The whole window's picks at once, so each night carries its raw-split
        // note (MM-11) without reading the window again per night.
        $picks = [];

        foreach ($this->planner()->picksFor($plan) as $pick) {
            $picks[$pick->night->date->toDateString()] = $pick;
        }

        $cards = $plan->nights
            ->map(fn (PlanNight $night): NightCard => NightCardBuilder::for(
                $night,
                $picks[$night->date->toDateString()] ?? $this->planner()->pickFor($night),
            ))
            ->values()
            ->all();

        $nights = $plan->nights->map(fn (PlanNight $night) => $night->date)->values()->all();

        [$list, $listPosted] = $this->listFor($plan);

        $text = PlanPostMessage::compose(
            window: $window,
            nights: $nights,
            dinners: $cards,
            list: $list,
            // Asked after the list is read, because reading it is what can stamp
            // the change (MM-20).
            changedAfterShopping: $plan->groceryListChangedAfterShopping(),
            planUrl: $this->planUrl(),
        );

        $fitted = PlanPostMessage::fit(
            $text,
            $this->planUrl(),
            SlackBot::TEXT_LIMIT,
            fn (string $part): int => mb_strlen(SlackBot::prepare($part)),
        );

        $notes = [];

        if (! $listPosted) {
            $notes[] = 'The grocery list could not be made just now, so the post says so. The plan page tries again.';
        }

        if ($fitted !== $text) {
            $listPosted = false;
            $notes[] = 'The post was too long for one Slack message, so it was cut and points at the plan for the rest.';
        }

        return [
            'text' => $fitted,
            'short' => PlanPostMessage::short($window, $nights, $this->planUrl()),
            'listPosted' => $listPosted,
            'note' => $notes === [] ? null : implode(' ', $notes),
        ];
    }

    /**
     * The list as it stands, or nothing when it cannot be made.
     *
     * A failure is reported to the log and the post goes on without the list. The
     * stored list is not used instead: it may be older than the plan, and a shopping
     * list that is quietly out of date is the thing the household must not be given.
     *
     * @return array{0: GroceryList|null, 1: bool}
     */
    private function listFor(Plan $plan): array
    {
        try {
            return [$this->planner()->groceries()->currentFor($plan), true];
        } catch (Throwable $failure) {
            report($failure);

            return [null, false];
        }
    }

    /**
     * The plan page's address, from APP_URL, so it is the household's LAN address
     * once it is set there and never a host written into the code.
     *
     * It is a LAN address, so it opens on home wifi and not on mobile data
     * (docs/decisions.md, row 3), or a Tailscale address, so it opens on devices on
     * the household's tailnet (chosen after MM-10).
     */
    public function planUrl(): string
    {
        return rtrim((string) config('app.url'), '/').route('plan', absolute: false);
    }

    /**
     * Why a run that lost the claim was refused, and what to do about it.
     */
    private function alreadyPosted(ShoppingWindow $window): PlanAlreadyPosted
    {
        $record = $this->recordFor($window);
        $shop = $window->shoppingDate->format('D j M');

        if ($record !== null && $record->isPosted()) {
            return new PlanAlreadyPosted(sprintf(
                'The plan for the shop on %s was already posted at %s, so it was not sent again.',
                $shop,
                $this->kitchenTime($record->posted_at),
            ));
        }

        if ($record === null || $record->claimed_at === null || $this->isInFlight($record)) {
            return new PlanAlreadyPosted(sprintf(
                'A post for the shop on %s is already under way%s and may still be on its way to Slack. '
                .'Wait two minutes, then look in the channel.',
                $shop,
                $record?->claimed_at === null ? '' : ': it started at '.$this->kitchenTime($record->claimed_at).',',
            ));
        }

        return new PlanAlreadyPosted(sprintf(
            'A post for the shop on %s was started at %s, and Slack never confirmed it. Look in the channel. '
            .'If the plan is not there, run: %s (it asks before it sends)',
            $shop,
            $this->kitchenTime($record->claimed_at),
            $this->resendCommand($window),
        ));
    }

    /**
     * A post that may be in the channel, with the way to send it again if it is not.
     */
    private function withRecovery(PlanPostUnconfirmed $unknown, ShoppingWindow $window): PlanPostUnconfirmed
    {
        return new PlanPostUnconfirmed(
            // The command is never the end of the sentence: the console adds a full stop
            // there, and "--resend." would not be a flag anybody could paste.
            $unknown->getMessage().' If the plan is not there, run: '.$this->resendCommand($window).' (it asks before it sends)',
            previous: $unknown,
        );
    }

    private function isInFlight(ShoppingDayPost $record): bool
    {
        return $record->claimed_at !== null && $record->claimed_at->greaterThan($this->inFlightSince());
    }

    private function inFlightSince(): CarbonImmutable
    {
        return CarbonImmutable::now()->subMinutes(self::IN_FLIGHT_MINUTES);
    }

    private function kitchenTime(CarbonImmutable $moment): string
    {
        return $moment->setTimezone(HouseholdSettings::timeZone())->format('g:i a \o\n D j M');
    }

    private function slack(): SlackBot
    {
        return new SlackBot;
    }

    private function planner(): MealPlanner
    {
        return $this->planner ?? new MealPlanner;
    }
}
