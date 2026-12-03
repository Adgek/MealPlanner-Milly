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
 * Three decisions live here, and each is in docs/decisions.md ("What MM-9 added"):
 *
 *   - **A post is sent at most once per shop.** `send()` takes the shop's claim
 *     (ShoppingDayPost::claim()) before it plans, composes or calls Slack. A run
 *     that loses the claim is refused with a sentence, so the scheduler, a second
 *     run and a retry cannot each post the plan.
 *   - **A claim is given back only when Slack is sure nothing was posted.** A
 *     refusal from Slack, or a planning failure, releases it and the next run may
 *     send. A request with no answer keeps it, because the post may have landed.
 *   - **A list that cannot be made does not stop the dinners.** The plan is saved
 *     first (MM-24), so the post carries the nights and the cooks and says the list
 *     is not in it, pointing at the page, which tries again. The record says whether
 *     the list was in the post.
 *
 * The plan for the shop is made if it does not exist yet, and left alone if it does.
 */
final class PlanPost
{
    public function __construct(
        private readonly ?MealPlanner $planner = null,
    ) {}

    /**
     * The shop whose post is due at this moment, or null when none is. A thin read of
     * the household's settings over PlanPostTiming, which is where the rule is.
     */
    public function dueWindow(DateTimeInterface $now): ?ShoppingWindow
    {
        return PlanPostTiming::dueAt(
            $now,
            $this->planner()->calendar(),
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
            $this->planner()->calendar(),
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
     * The post exactly as it would be sent, planned and composed inside a
     * transaction that is then rolled back, so nothing is saved. The same code as a
     * real send, as MealPlanner::previewWindow() does for the picks.
     *
     * @return array{text: string, listPosted: bool}
     */
    public function preview(ShoppingWindow $window): array
    {
        DB::beginTransaction();

        try {
            return $this->compose($window);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Post this shop's plan to the household channel, once.
     *
     * Returns Slack's timestamp for the message and whether the list was in it.
     *
     * @return array{ts: string, listPosted: bool}
     *
     * @throws SlackNotConfigured before anything is planned or claimed
     * @throws PlanAlreadyPosted when this shop was already posted, or a post for it is under way
     * @throws PlanNotPosted when Slack did not take the post (the claim is given back)
     * @throws PlanPostUnconfirmed when Slack did not answer (the claim is kept)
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
            ShoppingDayPost::release($shop);

            throw $refused;
        }

        ShoppingDayPost::markPosted($shop, $ts, $composed['listPosted']);

        return ['ts' => $ts, 'listPosted' => $composed['listPosted']];
    }

    /**
     * The plan for the window, made if it is not yet, composed as the post's text.
     *
     * @return array{text: string, listPosted: bool}
     */
    private function compose(ShoppingWindow $window): array
    {
        $plan = $this->planner()->planFor($window) ?? $this->planner()->planWindow($window);
        $plan->load(['nights.recipe', 'nights.freezerItem']);

        $cards = $plan->nights
            ->map(fn (PlanNight $night): NightCard => NightCardBuilder::for(
                $night,
                $this->planner()->pickFor($night),
            ))
            ->values()
            ->all();

        $nights = $plan->nights->map(fn (PlanNight $night) => $night->date)->values()->all();

        [$list, $listPosted] = $this->listFor($plan);

        return [
            'text' => PlanPostMessage::compose(
                window: $window,
                nights: $nights,
                dinners: $cards,
                list: $list,
                // Asked after the list is read, because reading it is what can stamp
                // the change (MM-20).
                changedAfterShopping: $plan->groceryListChangedAfterShopping(),
                planUrl: $this->planUrl(),
            ),
            'listPosted' => $listPosted,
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
     * (docs/decisions.md, row 3).
     */
    public function planUrl(): string
    {
        return rtrim((string) config('app.url'), '/').route('plan', absolute: false);
    }

    private function alreadyPosted(ShoppingWindow $window): PlanAlreadyPosted
    {
        $record = $this->recordFor($window);
        $shop = $window->shoppingDate->format('D j M');

        if ($record !== null && $record->isPosted()) {
            return new PlanAlreadyPosted(sprintf(
                'The plan for the shop on %s was already posted at %s, so it was not sent again.',
                $shop,
                $record->posted_at->setTimezone(HouseholdSettings::timeZone())->format('D j M, g:i a'),
            ));
        }

        return new PlanAlreadyPosted(sprintf(
            'A post for the shop on %s is already under way, or an earlier one stopped before Slack confirmed it. '
            .'Check the channel before running the command again, so the plan is not posted twice.',
            $shop,
        ));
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
