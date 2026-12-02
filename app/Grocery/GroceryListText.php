<?php

namespace App\Grocery;

use App\Enums\CookAssignment;
use App\Planning\NightRuns;
use App\Planning\Pick;
use App\Planning\ShoppingWindow;
use Closure;

/**
 * The grocery list as plain text: what MM-9 posts in the household chat, and what
 * `milly:groceries --text` prints.
 *
 * Checkboxes rather than bullets, because the list is read standing at the fridge
 * crossing things off (AppPlan.md, section 3) — and a line already ticked on a
 * phone comes out ticked here, so the two agree.
 *
 * No markup: Slack renders plain text fine and a text message cannot render
 * anything else.
 */
final class GroceryListText
{
    /**
     * The list itself: each section, then the pantry basics.
     */
    public static function render(GroceryList $list): string
    {
        if ($list->isEmpty()) {
            return 'Nothing to buy.';
        }

        $blocks = [];

        foreach ($list->allSections() as $section) {
            $lines = [$section->name];

            foreach ($section->lines as $line) {
                $lines[] = self::line($line);
            }

            $blocks[] = implode("\n", $lines);
        }

        return implode("\n\n", $blocks);
    }

    /**
     * The warning a list carries when it has changed since the shop: the same
     * words the terminal prints, and what the plan page says at more length.
     */
    public const CHANGED_AFTER_SHOPPING = 'The plan changed after the shop. Anything unticked may still need buying.';

    /**
     * The whole post: the shop, the dinners it covers, and the list.
     *
     * The nights line names the nights the dinners are on, when there are
     * dinners, rather than the window's span: a plan's stored first and last
     * night bracket the nights it holds without promising every night between
     * (MM-20), and a post saying "3 nights" over a plan buying for two would be
     * believed.
     *
     * $changedAfterShopping puts the after-the-shop warning straight under the
     * heading, where a chat preview still shows it (MM-20). This is what MM-9
     * posts, and a list that moved after the shop, posted without saying so,
     * reads as the list that was bought. Pass
     * `Plan::groceryListChangedAfterShopping()`, asked after the list is read —
     * GroceryListBuilder::textFor() does.
     *
     * The cook's name is the household's own, so the labeller is an argument
     * (Pick::explain() takes one for the same reason: the enum's label reads fine
     * right up until somebody types their name in Settings). Left out, the dinners
     * are listed without naming anybody rather than with a name that might be
     * wrong.
     *
     * @param  array<int, Pick>  $picks
     * @param  (Closure(CookAssignment): string)|null  $cookLabel  pass HouseholdSettings::cookLabel(...)
     */
    public static function post(
        GroceryList $list,
        ShoppingWindow $window,
        array $picks = [],
        ?Closure $cookLabel = null,
        bool $changedAfterShopping = false,
    ): string {
        $nights = $picks === []
            ? $window->nights()
            : array_map(fn (Pick $pick) => $pick->night->date, $picks);

        $blocks = [sprintf(
            "Groceries for %s\n%s, %d night%s",
            $window->shoppingDate->format('D j M'),
            NightRuns::label($nights),
            NightRuns::count($nights),
            NightRuns::count($nights) === 1 ? '' : 's',
        )];

        if ($changedAfterShopping) {
            $blocks[] = self::CHANGED_AFTER_SHOPPING;
        }

        if ($picks !== []) {
            $blocks[] = implode("\n", ['Dinners', ...array_map(
                fn (Pick $pick) => self::dinner($pick, $cookLabel),
                $picks,
            )]);
        }

        $blocks[] = self::render($list);

        return implode("\n\n", $blocks);
    }

    /**
     * One line of the list: "[ ] Ground beef — 2 lb (Beef Bulgogi, Chili)".
     */
    private static function line(GroceryLine $line): string
    {
        $meals = $line->mealsLabel();

        return sprintf(
            '%s %s%s',
            $line->checked ? '[x]' : '[ ]',
            $line->describe(),
            $meals === null ? '' : ' ('.$meals.')',
        );
    }

    /**
     * One night of the window: "Mon 12 Jan: Chili (Adrian)".
     *
     * @param  (Closure(CookAssignment): string)|null  $cookLabel
     */
    private static function dinner(Pick $pick, ?Closure $cookLabel): string
    {
        $cook = $cookLabel === null ? null : $cookLabel($pick->night->cook);

        return sprintf(
            '%s: %s%s',
            $pick->night->label(),
            $pick->describe(),
            // A night off already says nobody is cooking; naming the cook of one
            // would read as "Nobody cooking (Nobody)".
            $cook === null || ! $pick->hasMeal() ? '' : ' ('.$cook.')',
        );
    }
}
