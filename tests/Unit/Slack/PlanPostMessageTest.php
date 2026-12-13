<?php

use App\Grocery\GroceryLine;
use App\Grocery\GroceryList;
use App\Grocery\GroceryListText;
use App\Planning\ShoppingWindow;
use App\Review\NightCard;
use App\Slack\PlanPostMessage;
use Carbon\CarbonImmutable;

/*
 * The shopping-day post's text (MM-9): what the household reads in the channel.
 *
 * Plain values only (AGENTS.md): the cards and the list are built here, so the
 * format is pinned without a database or a Slack call. The window is Sunday 11
 * January's shop, covering Mon 12 to Wed 14.
 */

const POST_URL = 'http://192.168.1.50:8000/plan';

function postWindow(): ShoppingWindow
{
    return new ShoppingWindow(
        CarbonImmutable::parse('2026-01-11'),
        CarbonImmutable::parse('2026-01-12'),
        CarbonImmutable::parse('2026-01-14'),
    );
}

function postNights(): array
{
    return [
        CarbonImmutable::parse('2026-01-12'),
        CarbonImmutable::parse('2026-01-13'),
        CarbonImmutable::parse('2026-01-14'),
    ];
}

/**
 * A night as the plan page builds it, with only the fields the post reads.
 */
function postCard(
    string $date,
    string $dinner,
    ?string $cook = 'Adrian',
    ?string $time = '30-min workhorse',
    ?string $kidOffRamp = null,
    ?string $explanation = null,
    ?string $overrideNote = null,
    bool $isNightOff = false,
): NightCard {
    return new NightCard(
        id: 1,
        date: $date,
        cook: $cook ?? 'Nobody',
        timeAvailable: $time,
        dinner: $dinner,
        explanation: $explanation,
        kidOffRamp: $kidOffRamp,
        overrideNote: $overrideNote,
        isNightOff: $isNightOff,
    );
}

function postLine(string $name, ?float $quantity, ?string $unit, string $section = 'Meat', array $meals = []): GroceryLine
{
    return new GroceryLine(
        name: $name,
        quantity: $quantity,
        unit: $unit,
        section: $section,
        pantryBasic: false,
        meals: $meals,
        id: 1,
        checked: false,
        checkedAt: null,
    );
}

/**
 * The post's blocks, split on the blank lines between them.
 *
 * @return array<int, string>
 */
function blocksOf(string $text): array
{
    return explode("\n\n", $text);
}

it('heads the post with the shop, and the nights the plan holds', function () {
    $text = PlanPostMessage::compose(postWindow(), postNights(), [], GroceryList::empty(), false, POST_URL);

    expect(blocksOf($text)[0])->toBe("Groceries for Sun 11 Jan\nMon 12 Jan to Wed 14 Jan, 3 nights");
});

it('names the nights the plan holds, not the whole span, when a night is missing', function () {
    // A plan that gave up Tuesday to a newer plan holds Monday and Wednesday only:
    // the post must not promise a Tuesday it is not buying for (MM-20).
    $nights = [CarbonImmutable::parse('2026-01-12'), CarbonImmutable::parse('2026-01-14')];

    $text = PlanPostMessage::compose(postWindow(), $nights, [], GroceryList::empty(), false, POST_URL);

    expect(blocksOf($text)[0])->toContain('Mon 12 Jan and Wed 14 Jan, 2 nights');
});

it('lists each night with its meal, the cook under the household’s name and the time', function () {
    $text = PlanPostMessage::compose(
        postWindow(),
        postNights(),
        [postCard('Mon 12 Jan', 'Chili')],
        GroceryList::empty(),
        false,
        POST_URL,
    );

    expect($text)->toContain("Dinners\nMon 12 Jan: Chili (Adrian, 30-min workhorse)");
});

it('gives a night nobody cooks no cook and no time, and says why in its own words', function () {
    $text = PlanPostMessage::compose(
        postWindow(),
        postNights(),
        [postCard('Wed 14 Jan', 'Nobody cooking — Eating out', cook: 'Nobody', time: null, isNightOff: true)],
        GroceryList::empty(),
        false,
        POST_URL,
    );

    expect($text)->toContain('Wed 14 Jan: Nobody cooking — Eating out')
        ->and($text)->not->toContain('(Nobody')
        ->and($text)->not->toContain('Wed 14 Jan: Nobody cooking — Eating out (');
});

it('puts the kid off-ramp under its night, so the cook can read it at the table', function () {
    $text = PlanPostMessage::compose(
        postWindow(),
        postNights(),
        [postCard('Mon 12 Jan', 'Chili', kidOffRamp: 'Plain rice and cheese, set aside before the spice')],
        GroceryList::empty(),
        false,
        POST_URL,
    );

    expect($text)->toContain("Mon 12 Jan: Chili (Adrian, 30-min workhorse)\n    Kids: Plain rice and cheese, set aside before the spice");
});

it('carries the planner’s note and the household’s reason for a one-off change, as the page does', function () {
    $text = PlanPostMessage::compose(
        postWindow(),
        postNights(),
        [postCard(
            'Mon 12 Jan',
            'Chili',
            explanation: 'Kept Chili: nothing else fits.',
            overrideNote: 'Milly is working late',
        )],
        GroceryList::empty(),
        false,
        POST_URL,
    );

    expect($text)->toContain("    Kept Chili: nothing else fits.\n    Just this date: Milly is working late");
});

it('does not repeat the household’s reason on a night off, where the dinner line already says it', function () {
    $text = PlanPostMessage::compose(
        postWindow(),
        postNights(),
        [postCard('Wed 14 Jan', 'Nobody cooking — Eating out', cook: 'Nobody', time: null, overrideNote: 'Eating out', isNightOff: true)],
        GroceryList::empty(),
        false,
        POST_URL,
    );

    expect(substr_count($text, 'Eating out'))->toBe(1)
        ->and($text)->not->toContain('Just this date');
});

it('prints the list after the dinners, under its own heading', function () {
    $list = GroceryList::of([postLine('Ground beef', 2, 'lb', 'Meat', ['Chili'])]);

    $text = PlanPostMessage::compose(postWindow(), postNights(), [postCard('Mon 12 Jan', 'Chili')], $list, false, POST_URL);

    expect($text)->toContain("Meat\n[ ] Ground beef — 2 lb (Chili)")
        ->and(strpos($text, 'Dinners'))->toBeLessThan(strpos($text, 'Meat'));
});

it('carries the after-the-shop warning straight under the heading', function () {
    $text = PlanPostMessage::compose(postWindow(), postNights(), [], GroceryList::empty(), true, POST_URL);

    expect(blocksOf($text)[1])->toBe(GroceryListText::CHANGED_AFTER_SHOPPING)
        ->and($text)->toContain('The plan changed after the shop. Anything unticked may still need buying.');
});

it('leaves the warning out when the list has not moved since the shop', function () {
    $text = PlanPostMessage::compose(postWindow(), postNights(), [], GroceryList::empty(), false, POST_URL);

    expect($text)->not->toContain('The plan changed after the shop');
});

it('says the list could not be made, rather than posting an older one, and keeps the dinners', function () {
    $text = PlanPostMessage::compose(
        postWindow(),
        postNights(),
        [postCard('Mon 12 Jan', 'Chili')],
        null,
        false,
        POST_URL,
    );

    expect($text)->toContain(PlanPostMessage::LIST_NOT_MADE)
        ->and($text)->toContain('Mon 12 Jan: Chili (Adrian, 30-min workhorse)')
        ->and($text)->not->toContain('[ ]');
});

it('ends with the way to the plan, and says it only opens on home wifi', function () {
    $text = PlanPostMessage::compose(postWindow(), postNights(), [], GroceryList::empty(), false, POST_URL);

    expect(blocksOf($text)[array_key_last(blocksOf($text))])
        ->toBe("Plan and ticks: http://192.168.1.50:8000/plan\n(Opens on home wifi, not on mobile data.)");
});

it('reads the nights off the window when the plan holds none to read', function () {
    $text = PlanPostMessage::compose(postWindow(), [], [], GroceryList::empty(), false, POST_URL);

    expect(blocksOf($text)[0])->toBe("Groceries for Sun 11 Jan\nMon 12 Jan to Wed 14 Jan, 3 nights");
});

/*
 * One Slack message holds about 40,000 characters (MM-9 review). A post longer than
 * that is cut at a line, and says where the rest is.
 */

it('leaves a post that fits exactly as it is', function () {
    $text = "Groceries for Sun 11 Jan\n\nDinners\nMon 12 Jan: Chili";

    expect(PlanPostMessage::fit($text, POST_URL, 1000))->toBe($text);
});

it('cuts a post that does not fit at a line, and points at the plan for the rest', function () {
    $lines = array_map(fn (int $n) => sprintf('[ ] Ingredient number %03d — 1 packet', $n), range(1, 200));
    $text = "Groceries for Sun 11 Jan\n\nProduce\n".implode("\n", $lines)."\n\nPlan and ticks: ".POST_URL."\n".PlanPostMessage::HOME_WIFI;

    $fitted = PlanPostMessage::fit($text, POST_URL, 1000);

    expect(mb_strlen($fitted))->toBeLessThanOrEqual(1000)
        ->and($fitted)->toStartWith("Groceries for Sun 11 Jan\n\nProduce\n[ ] Ingredient number 001")
        ->and($fitted)->toEndWith(PlanPostMessage::TOO_LONG.' '.POST_URL."\n".PlanPostMessage::HOME_WIFI)
        // Cut between lines, never through one.
        ->and($fitted)->toMatch('/— 1 packet\n\n'.preg_quote(PlanPostMessage::TOO_LONG, '/').'/u');
});

it('measures the post as Slack will be sent it, not as it was typed', function () {
    // Escaping makes an ampersand five characters, so a post that looks short enough can
    // still be too long once it is prepared.
    $text = "Groceries for Sun 11 Jan\n".str_repeat("Mac & cheese & peas\n", 40);
    $asSent = fn (string $t) => mb_strlen(str_replace('&', '&amp;', $t));

    $fitted = PlanPostMessage::fit($text, POST_URL, 1000, $asSent);

    expect(mb_strlen($text))->toBeLessThan(1000)
        ->and($asSent($fitted))->toBeLessThanOrEqual(1000)
        ->and($fitted)->toContain(PlanPostMessage::TOO_LONG);
});

it('has a short form that is only the heading and the way to the plan', function () {
    $text = PlanPostMessage::short(postWindow(), postNights(), POST_URL);

    expect($text)->toBe(
        "Groceries for Sun 11 Jan\nMon 12 Jan to Wed 14 Jan, 3 nights\n\n"
        .PlanPostMessage::TOO_LONG.' '.POST_URL."\n".PlanPostMessage::HOME_WIFI
    );
});

it('says the link opens with Tailscale switched on when the plan is on the tailnet', function () {
    expect(PlanPostMessage::whereItOpens('http://100.70.28.100:8011/plan'))->toBe(PlanPostMessage::TAILNET)
        ->and(PlanPostMessage::whereItOpens('http://adgehouse.tail1234.ts.net:8011/plan'))->toBe(PlanPostMessage::TAILNET)
        ->and(PlanPostMessage::whereItOpens('http://192.168.1.50:8000/plan'))->toBe(PlanPostMessage::HOME_WIFI)
        // Just outside 100.64.0.0/10 is not Tailscale's.
        ->and(PlanPostMessage::whereItOpens('http://100.128.0.1:8000/plan'))->toBe(PlanPostMessage::HOME_WIFI)
        ->and(PlanPostMessage::whereItOpens('http://100.63.255.255:8000/plan'))->toBe(PlanPostMessage::HOME_WIFI);
});
