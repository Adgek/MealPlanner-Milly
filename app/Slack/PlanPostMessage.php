<?php

namespace App\Slack;

use App\Grocery\GroceryList;
use App\Grocery\GroceryListText;
use App\Planning\NightRuns;
use App\Planning\ShoppingWindow;
use App\Review\NightCard;
use Carbon\CarbonImmutable;
use Closure;

/**
 * The text of the shopping-day post: the dinners, the list, and the way to the plan.
 *
 * Plain text, because Slack shows plain text fine and the list is read at the
 * fridge (GroceryListText). It says what `/plan` says about each night, because the
 * cards are the same ones the page builds (NightCardBuilder): the cook under the
 * household's own name, how long they have, the kid off-ramp, the planner's note,
 * and the household's reason for a one-off change.
 *
 * Three things it refuses to do, because each one would be believed:
 *
 *   - a list that could not be made is not replaced by an older one, so the post
 *     says so and points at the page, which tries again;
 *   - the after-the-shop warning is printed under the heading whenever the list
 *     moved after the shop (GroceryListText::CHANGED_AFTER_SHOPPING);
 *   - the link says where it opens: on home wifi for a LAN address, or on a device
 *     signed in to the household's Tailscale for a tailnet one (whereItOpens()).
 *
 * Pure: the cards, the nights and the list are handed in, so the format is
 * unit-tested with no database (AGENTS.md). The Slack escaping of & < > is not
 * here; SlackBot applies it when the message is sent, so the preview shows the
 * text as typed.
 */
final class PlanPostMessage
{
    public const LIST_NOT_MADE = 'The grocery list could not be made just now, so it is not in this post. '
        .'Open the plan and it will try again there.';

    public const HOME_WIFI = '(Opens on home wifi, not on mobile data.)';

    public const TAILNET = '(Opens on a phone or tablet with Tailscale switched on.)';

    public const TOO_LONG = 'The rest of this post did not fit in one Slack message. Everything is on the plan:';

    /**
     * @param  array<int, CarbonImmutable>  $nights  the nights the plan holds, in order
     * @param  array<int, NightCard>  $dinners  one card per night, as the plan page shows them
     * @param  GroceryList|null  $list  null when the list could not be made
     */
    public static function compose(
        ShoppingWindow $window,
        array $nights,
        array $dinners,
        ?GroceryList $list,
        bool $changedAfterShopping,
        string $planUrl,
    ): string {
        $blocks = [self::heading($window, $nights)];

        if ($changedAfterShopping) {
            $blocks[] = GroceryListText::CHANGED_AFTER_SHOPPING;
        }

        if ($dinners !== []) {
            $blocks[] = implode("\n", ['Dinners', ...array_map(
                fn (NightCard $card) => self::dinner($card),
                $dinners,
            )]);
        }

        $blocks[] = $list === null
            ? self::LIST_NOT_MADE
            : GroceryListText::render($list);

        $blocks[] = "Plan and ticks: {$planUrl}\n".self::whereItOpens($planUrl);

        return implode("\n\n", $blocks);
    }

    /**
     * The post cut to fit one Slack message, when it does not.
     *
     * Cut between lines, never through one, and ended with where the rest is, so the
     * household is not shown a list that stops half-way without saying so. $measure is
     * how long Slack will find the text (SlackBot::prepare() makes it longer: an
     * ampersand is five characters once escaped), so the guard counts what is sent.
     *
     * @param  (Closure(string): int)|null  $measure
     */
    public static function fit(string $text, string $planUrl, int $limit, ?Closure $measure = null): string
    {
        $measure ??= fn (string $part): int => mb_strlen($part);

        if ($measure($text) <= $limit) {
            return $text;
        }

        $tail = "\n\n".self::pointer($planUrl);
        $budget = $limit - $measure($tail);
        $kept = [];
        $used = 0;

        foreach (explode("\n", $text) as $line) {
            $cost = $measure($line) + ($kept === [] ? 0 : 1);

            if ($used + $cost > $budget) {
                break;
            }

            $kept[] = $line;
            $used += $cost;
        }

        return ltrim(rtrim(implode("\n", $kept), "\n").$tail, "\n");
    }

    /**
     * The post with nothing but the heading and the way to the plan: what goes out
     * when Slack still finds the post too long, so a retry every minute cannot be the
     * answer (MM-9 review).
     *
     * @param  array<int, CarbonImmutable>  $nights
     */
    public static function short(ShoppingWindow $window, array $nights, string $planUrl): string
    {
        return self::heading($window, $nights)."\n\n".self::pointer($planUrl);
    }

    /**
     * "Groceries for Sun 11 Jan" and the nights the plan holds.
     *
     * @param  array<int, CarbonImmutable>  $nights
     */
    private static function heading(ShoppingWindow $window, array $nights): string
    {
        $nights = $nights === [] ? $window->nights() : $nights;

        return sprintf(
            "Groceries for %s\n%s, %d night%s",
            $window->shoppingDate->format('D j M'),
            NightRuns::label($nights),
            NightRuns::count($nights),
            NightRuns::count($nights) === 1 ? '' : 's',
        );
    }

    /**
     * Where the link opens, said under it. A Tailscale address (100.64.0.0/10) or a
     * MagicDNS name (*.ts.net) opens on any device on the household's tailnet, at home
     * or on mobile data; anything else is the home network and opens on home wifi
     * only. The household chose Tailscale after MM-10 (docs/decisions.md).
     */
    public static function whereItOpens(string $planUrl): string
    {
        $host = strtolower((string) parse_url($planUrl, PHP_URL_HOST));

        return self::isTailnetHost($host) ? self::TAILNET : self::HOME_WIFI;
    }

    public static function isTailnetHost(string $host): bool
    {
        if (str_ends_with($host, '.ts.net')) {
            return true;
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }

        // 100.64.0.0/10, the shared address space Tailscale hands its addresses from.
        return (ip2long($host) & 0xFFC00000) === (ip2long('100.64.0.0') & 0xFFC00000);
    }

    private static function pointer(string $planUrl): string
    {
        return self::TOO_LONG.' '.$planUrl."\n".self::whereItOpens($planUrl);
    }

    /**
     * One night: "Mon 12 Jan: Chili (Adrian, 30-min workhorse)", then its notes
     * indented under it.
     */
    private static function dinner(NightCard $card): string
    {
        $head = $card->date.': '.$card->dinner;

        // The cook and the time belong to a night someone cooks. A night off has
        // neither, and its line already says who is not cooking.
        $who = $card->timeAvailable === null
            ? []
            : [$card->cook, $card->timeAvailable];

        if ($who !== []) {
            $head .= ' ('.implode(', ', $who).')';
        }

        $lines = [$head];

        if ($card->kidOffRamp !== null) {
            $lines[] = '    Kids: '.$card->kidOffRamp;
        }

        if ($card->explanation !== null) {
            $lines[] = '    '.$card->explanation;
        }

        if ($card->householdNote() !== null) {
            $lines[] = '    '.$card->householdNote();
        }

        return implode("\n", $lines);
    }
}
