<?php

use App\Enums\CookableBy;
use App\Enums\EffortTier;
use App\Models\Plan;
use App\Models\Recipe;
use App\Models\ShoppingDayPost;
use App\Planning\MealPlanner;
use App\Settings\HouseholdSettings;
use App\Slack\Exceptions\PlanAlreadyPosted;
use App\Slack\PlanPost;
use App\Slack\PlanPostMessage;
use App\Slack\SlackBot;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

/*
 * The shopping-day post end to end (MM-9), with Slack faked: nothing goes to a real
 * channel. Time is frozen in Toronto. Sunday 11 January's shop covers Mon 12 to Wed
 * 14, and its plan goes out on Saturday evening (the evening before the shop).
 *
 * The household's own shops, cooks and times come from Settings, as every other test
 * here does (theWeekIs()).
 */

const POST_CHANNEL = '#meal-plan-test';
const POST_LINK = 'http://192.168.1.50:8000/plan';

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-01-11 08:00:00', 'America/Toronto'));
    theWeekIs();

    config([
        'services.slack.notifications.bot_user_oauth_token' => 'xoxb-test-token',
        'services.slack.notifications.channel' => POST_CHANNEL,
        'app.url' => 'http://192.168.1.50:8000',
    ]);

    postPlanSlackAnswers(['ok' => true, 'ts' => '1768147200.000100']);
});

afterEach(fn () => Carbon::setTestNow());

/**
 * Slack's answer to every post in the test.
 */
function postPlanSlackAnswers(array $body, int $status = 200): void
{
    // Fakes stack, and the first one that matches wins, so start from a clean factory.
    Http::swap(new Factory);

    Http::fake([
        SlackBot::ENDPOINT => Http::response($body, $status),
    ]);
}

/**
 * Five recipes with a shopping line each, so the plan and the list both have something
 * to say.
 */
function postPlanVault(): void
{
    Recipe::factory()->count(5)->create([
        'cookable_by' => CookableBy::Both,
        'effort_tier' => EffortTier::Workhorse30,
    ])->each(fn (Recipe $recipe) => $recipe->ingredients()->create([
        'name' => 'Ground beef',
        'quantity' => 1,
        'unit' => 'lb',
        'store_section' => 'Meat',
    ]));
}

/**
 * @return array{0: int, 1: string} the exit code and everything it printed
 */
function postPlanRun(string $arguments = ''): array
{
    $status = Artisan::call(trim('milly:post-plan '.$arguments));

    return [$status, Artisan::output()];
}

function postPlanSentCount(): int
{
    return Http::recorded(fn (Request $request) => $request->url() === SlackBot::ENDPOINT)->count();
}

function postPlanLastText(): string
{
    return Http::recorded(fn (Request $request) => $request->url() === SlackBot::ENDPOINT)
        ->last()[0]
        ->data()['text'];
}

it('posts the plan and the list once, with each night and its kid off-ramp', function () {
    postPlanVault();

    [$status, $output] = postPlanRun('--now');

    expect($status)->toBe(0)
        ->and($output)->toContain('Posted the plan for the shop on Sun 11 Jan to #meal-plan-test');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->url() === SlackBot::ENDPOINT
        && $request->hasHeader('Authorization', 'Bearer xoxb-test-token')
        && $request['channel'] === POST_CHANNEL);

    $text = postPlanLastText();
    $plan = Plan::query()->where('shopping_date', '2026-01-11')->firstOrFail()->load('nights.recipe');

    expect($text)->toStartWith("Groceries for Sun 11 Jan\nMon 12 Jan to Wed 14 Jan, 3 nights")
        ->and($text)->toContain('Ground beef — 3 lb')
        ->and($text)->toContain('Plan and ticks: '.POST_LINK."\n(Opens on home wifi, not on mobile data.)");

    // Each planned night is named, with its cook and its kid off-ramp, as /plan shows it.
    expect($plan->nights)->toHaveCount(3);

    foreach ($plan->nights as $night) {
        expect($text)->toContain($night->recipe->name)
            ->and($text)->toContain('    Kids: '.$night->recipe->kid_off_ramp);
    }

    $record = ShoppingDayPost::forShop(CarbonImmutable::parse('2026-01-11'));

    expect($record->isPosted())->toBeTrue()
        ->and($record->slack_ts)->toBe('1768147200.000100')
        ->and($record->list_posted)->toBeTrue();
});

it('sends the same plan once when the send-now command runs twice', function () {
    postPlanVault();

    postPlanRun('--now');
    [$status, $output] = postPlanRun('--now');

    expect($status)->toBe(1)
        ->and($output)->toContain('The plan for the shop on Sun 11 Jan was already posted')
        ->and($output)->toContain('so it was not sent again');

    expect(postPlanSentCount())->toBe(1);
});

it('posts the due shop the evening before, at the post time, and not before', function () {
    postPlanVault();

    Carbon::setTestNow(Carbon::parse('2026-01-10 18:59:00', 'America/Toronto'));
    [$early] = postPlanRun();

    expect($early)->toBe(0)
        ->and(postPlanSentCount())->toBe(0);

    Carbon::setTestNow(Carbon::parse('2026-01-10 19:00:00', 'America/Toronto'));
    [$status] = postPlanRun();

    expect($status)->toBe(0)
        ->and(postPlanSentCount())->toBe(1)
        ->and(postPlanLastText())->toStartWith("Groceries for Sun 11 Jan\nMon 12 Jan to Wed 14 Jan");
});

it('posts exactly once when the scheduler runs twice in the evening', function () {
    postPlanVault();

    Carbon::setTestNow(Carbon::parse('2026-01-10 19:00:00', 'America/Toronto'));
    postPlanRun();

    Carbon::setTestNow(Carbon::parse('2026-01-10 19:01:00', 'America/Toronto'));
    [$status, $output] = postPlanRun();

    // The second run finds the shop already posted, and says nothing about it when it
    // is not asked to.
    expect($status)->toBe(0)
        ->and($output)->not->toContain('Posted the plan')
        ->and(postPlanSentCount())->toBe(1);
});

it('still posts a shop whose evening the scheduler missed, until the shop begins', function () {
    postPlanVault();

    // The machine was off at 7:00 pm and is back at 11:30 pm, before the shop opens.
    Carbon::setTestNow(Carbon::parse('2026-01-10 23:30:00', 'America/Toronto'));
    postPlanRun();

    expect(postPlanSentCount())->toBe(1);
});

it('does not post a shop once it has begun', function () {
    postPlanVault();

    Carbon::setTestNow(Carbon::parse('2026-01-11 00:00:00', 'America/Toronto'));
    postPlanRun();

    expect(postPlanSentCount())->toBe(0);
});

it('reads the post time from Settings, so a change needs no restart', function () {
    postPlanVault();
    HouseholdSettings::set(HouseholdSettings::KEY_PLAN_POST_TIME, '18:30');

    Carbon::setTestNow(Carbon::parse('2026-01-10 18:29:00', 'America/Toronto'));
    postPlanRun();
    expect(postPlanSentCount())->toBe(0);

    Carbon::setTestNow(Carbon::parse('2026-01-10 18:30:00', 'America/Toronto'));
    postPlanRun();
    expect(postPlanSentCount())->toBe(1);
});

it('refuses with a sentence, and plans nothing, while the token is still the placeholder', function () {
    postPlanVault();
    config(['services.slack.notifications.bot_user_oauth_token' => 'xoxb-replace-with-real-bot-token']);

    [$status, $output] = postPlanRun('--now');

    expect($status)->toBe(1)
        ->and($output)->toContain('SLACK_BOT_USER_OAUTH_TOKEN in .env is still the placeholder')
        ->and($output)->not->toContain('Exception')
        ->and($output)->not->toContain('#0');

    Http::assertNothingSent();
    expect(Plan::count())->toBe(0)
        ->and(ShoppingDayPost::count())->toBe(0);
});

it('says so when the token is missing altogether', function () {
    config(['services.slack.notifications.bot_user_oauth_token' => null]);

    [$status, $output] = postPlanRun('--now');

    expect($status)->toBe(1)
        ->and($output)->toContain('SLACK_BOT_USER_OAUTH_TOKEN is not set in .env');
});

it('gives the claim back when Slack refuses, so the shop can be sent again', function () {
    postPlanVault();
    postPlanSlackAnswers(['ok' => false, 'error' => 'not_in_channel']);

    [$status, $output] = postPlanRun('--now');

    expect($status)->toBe(1)
        ->and($output)->toContain('The bot is not in that channel');

    $record = ShoppingDayPost::forShop(CarbonImmutable::parse('2026-01-11'));

    expect($record->isPosted())->toBeFalse()
        ->and($record->claimed_at)->toBeNull();

    // Fixed in Slack: the next run sends it.
    postPlanSlackAnswers(['ok' => true, 'ts' => '1768147300.000200']);
    [$retry] = postPlanRun('--now');

    expect($retry)->toBe(0)
        ->and(ShoppingDayPost::forShop(CarbonImmutable::parse('2026-01-11'))->isPosted())->toBeTrue();
});

it('keeps the claim when Slack never answers, so nothing is sent twice on a guess', function () {
    postPlanVault();

    $attempts = 0;
    Http::swap(new Factory);
    Http::fake([
        SlackBot::ENDPOINT => function () use (&$attempts) {
            $attempts++;

            throw new ConnectionException('Operation timed out');
        },
    ]);

    [$status, $output] = postPlanRun('--now');

    expect($status)->toBe(1)
        ->and($output)->toContain('Slack did not answer, so the plan may or may not have been posted');

    $record = ShoppingDayPost::forShop(CarbonImmutable::parse('2026-01-11'));

    expect($record->claimed_at)->not->toBeNull()
        ->and($record->isPosted())->toBeFalse();

    // A second run is refused, and does not call Slack again.
    [$again, $againOutput] = postPlanRun('--now');

    expect($again)->toBe(1)
        ->and($againOutput)->toContain('already under way')
        ->and($attempts)->toBe(1);
});

it('refuses a second run that starts while the first is still waiting on Slack', function () {
    postPlanVault();

    $refused = null;

    // The first run is inside Slack's call — the claim is already written — when the
    // second one starts. It must be refused, and it must not post.
    Http::fake(function (Request $request) use (&$refused) {
        try {
            app(PlanPost::class)->send(
                app(MealPlanner::class)->windowFor(CarbonImmutable::parse('2026-01-11')),
            );
        } catch (PlanAlreadyPosted $exception) {
            $refused = $exception->getMessage();
        }

        return Http::response(['ok' => true, 'ts' => '1768147200.000100']);
    });

    [$status] = postPlanRun('--now');

    expect($status)->toBe(0)
        ->and($refused)->toContain('already under way')
        ->and(postPlanSentCount())->toBe(1);
});

it('says the list could not be made, and still posts the dinners', function () {
    postPlanVault();
    app()->instance(MealPlanner::class, new MealPlanner(groceries: aListThatCannotBeMade()));

    [$status, $output] = postPlanRun('--now');

    expect($status)->toBe(0)
        ->and($output)->toContain('The grocery list could not be made just now');

    $text = postPlanLastText();

    expect($text)->toContain(PlanPostMessage::LIST_NOT_MADE)
        ->and($text)->toContain('Dinners')
        ->and($text)->not->toContain('Ground beef');

    expect(ShoppingDayPost::forShop(CarbonImmutable::parse('2026-01-11'))->list_posted)->toBeFalse();
});

it('previews the post without saving, sending or needing a token', function () {
    postPlanVault();
    Carbon::setTestNow(Carbon::parse('2026-01-10 19:00:00', 'America/Toronto'));
    config(['services.slack.notifications.bot_user_oauth_token' => null]);

    [$status, $output] = postPlanRun('--dry-run');

    expect($status)->toBe(0)
        ->and($output)->toContain('Nothing was saved and nothing was sent.')
        ->and($output)->toContain("Groceries for Sun 11 Jan\nMon 12 Jan to Wed 14 Jan, 3 nights")
        ->and($output)->toContain('Plan and ticks: '.POST_LINK);

    Http::assertNothingSent();
    expect(Plan::count())->toBe(0)
        ->and(ShoppingDayPost::count())->toBe(0);
});

it('says a real send would be refused, when the shop is already posted', function () {
    postPlanVault();
    postPlanRun('--now');

    [$status, $output] = postPlanRun('--now --dry-run');

    expect($status)->toBe(0)
        ->and($output)->toContain('This shop is already posted, so a real send would be refused.');
});

it('posts the shop named by --shopping-date, not the next one', function () {
    postPlanVault();

    [$status, $output] = postPlanRun('--shopping-date=2026-01-14');

    expect($status)->toBe(0)
        ->and($output)->toContain('Posted the plan for the shop on Wed 14 Jan')
        ->and(postPlanLastText())->toStartWith('Groceries for Wed 14 Jan');
});

it('refuses a --shopping-date that is not written YYYY-MM-DD', function () {
    [$status, $output] = postPlanRun('--shopping-date=tomorrow');

    expect($status)->toBe(1)
        ->and($output)->toContain('--shopping-date takes a date written YYYY-MM-DD');

    Http::assertNothingSent();
});

it('is scheduled every minute, so the post time is read live', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains((string) $event->command, 'milly:post-plan'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('* * * * *');

    Artisan::call('schedule:list');

    expect(Artisan::output())->toContain('milly:post-plan');
});

it('says when nothing is due, and when the next plan goes out, in verbose mode', function () {
    postPlanVault();

    Carbon::setTestNow(Carbon::parse('2026-01-12 10:00:00', 'America/Toronto'));
    [$status, $output] = Artisan::call('milly:post-plan', ['-v' => true]) === 0
        ? [0, Artisan::output()]
        : [1, Artisan::output()];

    expect($status)->toBe(0)
        ->and($output)->toContain('Nothing is due. The next plan goes out for the shop on Wed 14 Jan, at 19:00 on Tue 13 Jan.');
});
