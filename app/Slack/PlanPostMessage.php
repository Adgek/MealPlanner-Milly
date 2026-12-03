<?php

namespace App\Slack;

use App\Grocery\GroceryList;
use App\Grocery\GroceryListText;
use App\Planning\NightRuns;
use App\Planning\ShoppingWindow;
use App\Review\NightCard;
use Carbon\CarbonImmutable;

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
 *   - the link says it only opens on home wifi, because it points at the LAN.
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
        $nights = $nights === [] ? $window->nights() : $nights;

        $blocks = [sprintf(
            "Groceries for %s\n%s, %d night%s",
            $window->shoppingDate->format('D j M'),
            NightRuns::label($nights),
            NightRuns::count($nights),
            NightRuns::count($nights) === 1 ? '' : 's',
        )];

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

        $blocks[] = "Plan and ticks: {$planUrl}\n".self::HOME_WIFI;

        return implode("\n\n", $blocks);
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
