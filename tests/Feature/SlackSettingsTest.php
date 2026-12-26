<?php

use App\Livewire\Settings;
use App\Models\Setting;
use App\Settings\HouseholdSettings;
use App\Slack\SlackBot;
use App\Slack\SlackConnection;
use Database\Seeders\HouseholdDefaultsSeeder;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * The Slack section of the Settings page (MM-31), with Slack faked: nothing here
 * reaches a real workspace.
 *
 * The bot token stays in .env, so the page only ever says whether it works and how
 * to fix it, never what it is. The channel moved into Settings, starting from the
 * one in .env.
 */

beforeEach(function () {
    $this->seed(HouseholdDefaultsSeeder::class);
    slackIsSetUp();
});

/**
 * Slack's answers, by method. Anything not named is a stray request and fails the
 * test, so a call nobody expected cannot slip out.
 *
 * @param  array<string, mixed>  $answers  keyed by method: auth.test, users.conversations, chat.postMessage
 */
function slackSays(array $answers): void
{
    Http::swap((new Factory)->preventStrayRequests());

    $fakes = [];

    foreach ($answers as $method => $answer) {
        $fakes['https://slack.com/api/'.$method.'*'] = is_array($answer) ? Http::response($answer) : $answer;
    }

    Http::fake($fakes);
}

function slackCalled(string $method): int
{
    return Http::recorded(
        fn (Request $request) => str_starts_with($request->url(), 'https://slack.com/api/'.$method),
    )->count();
}

const BOT_IS_FINE = ['ok' => true, 'team' => 'Krebs Kitchen', 'user' => 'milly', 'url' => 'https://krebs-kitchen.slack.com/'];

/*
|--------------------------------------------------------------------------
| Is Slack working?
|--------------------------------------------------------------------------
*/

it('says there is no token, the line to add to .env, and asks Slack nothing', function () {
    config(['services.slack.notifications.bot_user_oauth_token' => null]);
    slackSays([]);

    Livewire::test(Settings::class)
        ->assertSet('slackStatus.state', SlackConnection::NOT_SET_UP)
        ->assertSee('Slack is not set up: there is no bot token in .env.')
        ->assertSee('SLACK_BOT_USER_OAUTH_TOKEN=xoxb-…')
        ->assertSee('app.env')
        ->assertSee('docker compose up -d')
        ->call('checkSlack')
        ->assertSet('slackStatus.state', SlackConnection::NOT_SET_UP);

    Http::assertNothingSent();
});

it('says the placeholder from .env.example is not a token', function () {
    config(['services.slack.notifications.bot_user_oauth_token' => 'xoxb-replace-with-real-bot-token']);
    slackSays([]);

    Livewire::test(Settings::class)
        ->assertSee('still the placeholder from .env.example');

    Http::assertNothingSent();
});

it('does not call Slack to draw the page, and checks once the page asks', function () {
    slackSays(['auth.test' => BOT_IS_FINE, 'users.conversations' => ['ok' => true, 'channels' => []]]);

    $page = Livewire::test(Settings::class)
        ->assertSet('slackStatus', null)
        ->assertSeeHtml('wire:init="checkSlack"');

    expect(slackCalled('auth.test'))->toBe(0);

    $page->call('checkSlack');

    expect(slackCalled('auth.test'))->toBe(1);
    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://slack.com/api/auth.test')
        && $request->hasHeader('Authorization', 'Bearer xoxb-test-token'));
});

it('says who the bot is, in which workspace, and that it is in the channel', function () {
    slackSays([
        'auth.test' => BOT_IS_FINE,
        'users.conversations' => ['ok' => true, 'channels' => [
            ['id' => 'C111111111', 'name' => 'general'],
            ['id' => 'C222222222', 'name' => 'meal-plan-test'],
        ]],
    ]);

    Livewire::test(Settings::class)
        ->call('checkSlack')
        ->assertSet('slackStatus.state', SlackConnection::CONNECTED)
        ->assertSet('slackStatus.inChannel', true)
        ->assertSee('Connected as milly to the Krebs Kitchen workspace.')
        ->assertSee('The bot is in #meal-plan-test');
});

it('says the bot is not in the channel, and how to invite it', function () {
    slackSays([
        'auth.test' => BOT_IS_FINE,
        'users.conversations' => ['ok' => true, 'channels' => [['id' => 'C111111111', 'name' => 'general']]],
    ]);

    Livewire::test(Settings::class)
        ->call('checkSlack')
        ->assertSet('slackStatus.inChannel', false)
        ->assertSee('Slack does not list #meal-plan-test among the bot’s channels')
        ->assertSee('/invite @milly');
});

it('looks through every page of the bot’s channels', function () {
    $pages = [
        ['ok' => true, 'channels' => [['id' => 'C111111111', 'name' => 'general']], 'response_metadata' => ['next_cursor' => 'page2']],
        ['ok' => true, 'channels' => [['id' => 'C222222222', 'name' => 'meal-plan-test']], 'response_metadata' => ['next_cursor' => '']],
    ];

    slackSays([
        'auth.test' => BOT_IS_FINE,
        'users.conversations' => function () use (&$pages) {
            return Http::response(array_shift($pages));
        },
    ]);

    Livewire::test(Settings::class)
        ->call('checkSlack')
        ->assertSet('slackStatus.inChannel', true);

    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://slack.com/api/users.conversations')
        && ($request->data()['cursor'] ?? null) === 'page2');
});

it('says when Slack will not tell whether the bot is in the channel, naming the scope Slack names', function (string $needed) {
    slackSays([
        'auth.test' => BOT_IS_FINE,
        'users.conversations' => ['ok' => false, 'error' => 'missing_scope', 'needed' => $needed],
    ]);

    Livewire::test(Settings::class)
        ->call('checkSlack')
        ->assertSet('slackStatus.state', SlackConnection::CONNECTED)
        ->assertSet('slackStatus.inChannel', null)
        ->assertSee('Slack will not say whether the bot is in #meal-plan-test without the '.$needed.' scope');
})->with(['channels:read', 'groups:read']);

it('does not say the bot is missing when Slack had more pages than were read', function () {
    $pages = 0;

    slackSays([
        'auth.test' => BOT_IS_FINE,
        'users.conversations' => function () use (&$pages) {
            $pages++;

            return Http::response(['ok' => true, 'channels' => [['id' => 'C'.$pages.'00000000', 'name' => 'other-'.$pages]], 'response_metadata' => ['next_cursor' => 'more']]);
        },
    ]);

    Livewire::test(Settings::class)
        ->call('checkSlack')
        ->assertSet('slackStatus.inChannel', null)
        ->assertSee('Slack lists more of the bot’s channels than this page reads, and #meal-plan-test was not among the first 1000.')
        ->assertDontSee('does not list');

    expect($pages)->toBe(SlackBot::MOST_CHANNEL_PAGES);
});

it('says Slack did not tell, rather than failing, when the channel list is refused or unreadable', function (Closure $answer, string $says) {
    slackSays(['auth.test' => BOT_IS_FINE, 'users.conversations' => $answer]);

    Livewire::test(Settings::class)
        ->call('checkSlack')
        ->assertSet('slackStatus.state', SlackConnection::CONNECTED)
        ->assertSet('slackStatus.inChannel', null)
        ->assertSee('Slack did not say whether the bot is in #meal-plan-test ('.$says.')');
})->with([
    'rate limited' => [fn () => Http::response(['ok' => false, 'error' => 'ratelimited'], 429, ['Retry-After' => '30']), 'ratelimited'],
    'not JSON' => [fn () => Http::response('<html>Bad gateway</html>', 200), 'an answer that could not be read'],
    'an error that is a list' => [fn () => Http::response(['ok' => false, 'error' => ['nope']]), 'an answer that could not be read'],
    'channels that are not a list' => [fn () => Http::response(['ok' => true, 'channels' => 'general']), 'an answer that could not be read'],
    'paging that is not paging' => [fn () => Http::response(['ok' => true, 'channels' => [], 'response_metadata' => 'more']), 'an answer that could not be read'],
]);

it('gives the whole check about eight seconds, so a slow Slack cannot hold the page up', function () {
    Carbon::setTestNow(Carbon::parse('2026-01-11 12:00:00'));
    $pages = 0;

    // Each answer takes four seconds.
    slackSays([
        'auth.test' => function () {
            Carbon::setTestNow(Carbon::now()->addSeconds(4));

            return Http::response(BOT_IS_FINE);
        },
        'users.conversations' => function () use (&$pages) {
            $pages++;
            Carbon::setTestNow(Carbon::now()->addSeconds(4));

            return Http::response(['ok' => true, 'channels' => [], 'response_metadata' => ['next_cursor' => 'more']]);
        },
    ]);

    Livewire::test(Settings::class)
        ->call('checkSlack')
        ->assertSet('slackStatus.state', SlackConnection::CONNECTED)
        ->assertSet('slackStatus.inChannel', null)
        ->assertSee('Slack did not say in time whether the bot is in #meal-plan-test');

    // Auth at 4 s, the first page at 8 s, and then no more asking.
    expect($pages)->toBe(1);

    Carbon::setTestNow();
});

it('says the token was rejected and how to fix it, and never shows the token', function () {
    config(['services.slack.notifications.bot_user_oauth_token' => 'xoxb-1234-not-a-real-secret']);
    slackSays(['auth.test' => ['ok' => false, 'error' => 'invalid_auth']]);

    $page = Livewire::test(Settings::class)
        ->call('checkSlack')
        ->assertSet('slackStatus.state', SlackConnection::REJECTED)
        ->assertSee('Token rejected: Slack did not accept the bot token in .env (invalid_auth).')
        ->assertSee('paste it into SLACK_BOT_USER_OAUTH_TOKEN')
        ->assertDontSee('xoxb-1234-not-a-real-secret');

    // Nor anywhere Livewire keeps the page's state.
    expect(json_encode($page->snapshot))->not->toContain('xoxb-1234');
    expect(slackCalled('users.conversations'))->toBe(0);
});

it('says Slack is unreachable when the connection cannot be made', function () {
    slackSays(['auth.test' => fn () => Http::failedConnection('cURL error 6: Could not resolve host: slack.com')]);

    Livewire::test(Settings::class)
        ->call('checkSlack')
        ->assertSet('slackStatus.state', SlackConnection::UNREACHABLE)
        ->assertSee('Slack unreachable: this machine could not connect to slack.com.');
});

it('never puts the token in the page', function () {
    config(['services.slack.notifications.bot_user_oauth_token' => 'xoxb-1234-not-a-real-secret']);
    slackSays([]);

    $this->get('/settings')
        ->assertOk()
        ->assertSee('Slack')
        ->assertDontSee('xoxb-1234-not-a-real-secret');
});

it('still saves the rest of the settings with no token, or a bad one', function (?string $token) {
    config(['services.slack.notifications.bot_user_oauth_token' => $token]);
    slackSays(['auth.test' => ['ok' => false, 'error' => 'invalid_auth']]);

    Livewire::test(Settings::class)
        ->call('checkSlack')
        ->set('dinnerTime', '17:45')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('saved', true);

    expect(HouseholdSettings::dinnerTime())->toBe('17:45');
})->with([null, 'xoxb-1234-not-a-real-secret']);

/*
|--------------------------------------------------------------------------
| The channel
|--------------------------------------------------------------------------
*/

it('starts from the channel in .env, shown and not copied', function () {
    slackSays([]);

    expect(HouseholdSettings::slackChannel())->toBe(POST_CHANNEL);

    Livewire::test(Settings::class)
        ->assertSet('slackChannel', '')
        ->assertSeeHtml('placeholder="'.POST_CHANNEL.'"')
        ->assertSee('SLACK_BOT_USER_DEFAULT_CHANNEL in .env, which is '.POST_CHANNEL)
        // Saving something else does not copy the .env channel into Settings.
        ->set('dinnerTime', '17:45')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('slackChannel', '');

    expect(Setting::read(HouseholdSettings::KEY_SLACK_CHANNEL))->toBe('');

    config(['services.slack.notifications.channel' => '#moved-in-env']);

    expect(HouseholdSettings::slackChannel())->toBe('#moved-in-env');
});

it('keeps following .env after the field is cleared, however often Settings is saved', function () {
    HouseholdSettings::set(HouseholdSettings::KEY_SLACK_CHANNEL, '#dinner-crew');
    slackSays([]);

    Livewire::test(Settings::class)
        ->set('slackChannel', '')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('slackChannel', '');

    // Later, a save about something else entirely, from a fresh page.
    Livewire::test(Settings::class)
        ->assertSet('slackChannel', '')
        ->set('dinnerTime', '17:45')
        ->call('save')
        ->assertHasNoErrors();

    config(['services.slack.notifications.channel' => '#moved-in-env']);

    expect(HouseholdSettings::slackChannel())->toBe('#moved-in-env');
});

it('saves the channel, tidied, and posts there from then on', function () {
    slackSays([]);

    Livewire::test(Settings::class)
        ->set('slackChannel', '  Dinner-Crew ')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('slackChannel', '#dinner-crew');

    expect(Setting::read(HouseholdSettings::KEY_SLACK_CHANNEL))->toBe('#dinner-crew')
        ->and(HouseholdSettings::slackChannel())->toBe('#dinner-crew');

    // A later change to .env does not move it: Settings wins.
    config(['services.slack.notifications.channel' => '#somewhere-else']);

    expect(HouseholdSettings::slackChannel())->toBe('#dinner-crew');
});

it('goes back to the channel in .env when the field is emptied', function () {
    HouseholdSettings::set(HouseholdSettings::KEY_SLACK_CHANNEL, '#dinner-crew');
    slackSays([]);

    Livewire::test(Settings::class)
        ->assertSet('slackChannel', '#dinner-crew')
        ->set('slackChannel', '')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('slackChannel', '');

    expect(HouseholdSettings::slackChannel())->toBe(POST_CHANNEL);
});

it('refuses what cannot be a channel, and saves nothing', function () {
    slackSays([]);

    Livewire::test(Settings::class)
        ->set('dinnerTime', '17:45')
        ->set('slackChannel', '#meal plan')
        ->call('save')
        ->assertHasErrors(['slackChannel'])
        ->assertSee('A channel is one word, like #meal-plan');

    expect(HouseholdSettings::dinnerTime())->toBe('18:00')
        ->and(HouseholdSettings::slackChannel())->toBe(POST_CHANNEL);
});

it('stores a channel id typed with a # as the id', function () {
    slackSays([]);

    Livewire::test(Settings::class)
        ->set('slackChannel', '#C024BE91L')
        ->call('save')
        ->assertHasNoErrors();

    expect(HouseholdSettings::slackChannel())->toBe('C024BE91L');
});

it('says, once a new channel is saved, that the bot has not been looked for there yet', function () {
    slackSays([
        'auth.test' => BOT_IS_FINE,
        'users.conversations' => ['ok' => true, 'channels' => [['id' => 'C222222222', 'name' => 'meal-plan-test']]],
    ]);

    Livewire::test(Settings::class)
        ->call('checkSlack')
        ->assertSet('slackStatus.inChannel', true)
        ->set('slackChannel', '#dinner-crew')
        ->call('save')
        ->assertSet('slackStatus.state', SlackConnection::CONNECTED)
        ->assertSet('slackStatus.inChannel', null)
        ->assertSee('The channel is now #dinner-crew. Press Check connection to see whether the bot is in it.')
        ->assertDontSee('The bot is in #meal-plan-test');
});

it('does not let the page be told Slack is connected', function (string $property, mixed $value) {
    slackSays([]);

    Livewire::test(Settings::class)->set($property, $value);
})->with([
    ['slackStatus', ['state' => 'connected', 'headline' => 'Connected as nobody.']],
    ['slackTestPost', ['ok' => true, 'message' => 'Sent.']],
])->throws(CannotUpdateLockedPropertyException::class);

it('says, with no channel anywhere, where to name one', function () {
    config(['services.slack.notifications.channel' => '']);
    slackSays([]);

    Livewire::test(Settings::class)
        ->assertSet('slackChannel', '')
        ->call('sendSlackTestPost')
        ->assertSet('slackTestPost.ok', false)
        ->assertSee('No Slack channel is set. Name the household channel on the Settings page, under Slack, like #meal-plan.');

    Http::assertNothingSent();
});

/*
|--------------------------------------------------------------------------
| The test post
|--------------------------------------------------------------------------
*/

it('sends a test post to the channel through the bot, and says it landed', function () {
    HouseholdSettings::set(HouseholdSettings::KEY_SLACK_CHANNEL, '#dinner-crew');
    slackSays(['chat.postMessage' => ['ok' => true, 'ts' => '1768147200.000100']]);

    Livewire::test(Settings::class)
        ->call('sendSlackTestPost')
        ->assertSet('slackTestPost.ok', true)
        ->assertSee('Sent. Look in #dinner-crew for the test post');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->url() === SlackBot::ENDPOINT
        && $request['channel'] === '#dinner-crew'
        && str_contains($request['text'], 'test post from MealPlanner Milly'));
});

it('says why a test post did not land, and what to do', function () {
    slackSays(['chat.postMessage' => ['ok' => false, 'error' => 'not_in_channel']]);

    Livewire::test(Settings::class)
        ->call('sendSlackTestPost')
        ->assertSet('slackTestPost.ok', false)
        ->assertSee('The bot is not in that channel. Invite it with /invite @');
});

it('says an answer from Slack it cannot read is not a crash', function () {
    slackSays(['chat.postMessage' => ['ok' => false, 'error' => ['channel_not_found']]]);

    Livewire::test(Settings::class)
        ->call('sendSlackTestPost')
        ->assertSet('slackTestPost.ok', false)
        ->assertSee('Slack did not post the test post (unknown_error).');
});

it('says a test post could not reach Slack, without promising a next run', function () {
    slackSays(['chat.postMessage' => fn () => Http::failedConnection('cURL error 6: Could not resolve host: slack.com')]);

    Livewire::test(Settings::class)
        ->call('sendSlackTestPost')
        ->assertSet('slackTestPost.ok', false)
        ->assertSee('Could not reach Slack, so the test post was not posted.')
        ->assertDontSee('The next run tries again');
});

it('says a channel Slack cannot find is the one on this page', function () {
    slackSays(['chat.postMessage' => ['ok' => false, 'error' => 'channel_not_found']]);

    Livewire::test(Settings::class)
        ->call('sendSlackTestPost')
        ->assertSee('Slack cannot find that channel. Check the channel on the Settings page, under Slack.');
});

it('sends no test post without a token', function () {
    config(['services.slack.notifications.bot_user_oauth_token' => null]);
    slackSays([]);

    Livewire::test(Settings::class)
        ->call('sendSlackTestPost')
        ->assertSet('slackTestPost.ok', false)
        ->assertSee('No test post was sent. Slack is not set up: there is no bot token in .env.');

    Http::assertNothingSent();
});

it('sends the test post where the plan goes, so an unsaved channel waits for Save', function () {
    slackSays(['chat.postMessage' => ['ok' => true, 'ts' => '1768147200.000100']]);

    Livewire::test(Settings::class)
        ->set('slackChannel', '#dinner-crew')
        ->call('sendSlackTestPost')
        ->assertSet('slackTestPost.ok', false)
        ->assertSee('Save the settings first');

    Http::assertNothingSent();
});

/*
|--------------------------------------------------------------------------
| When Slack hears from the app
|--------------------------------------------------------------------------
*/

it('points at the times Slack posts, from the form, without a second copy of them', function () {
    slackSays([]);

    Livewire::test(Settings::class)
        ->set('planPostTime', '20:15')
        ->assertSee('8:15 pm the evening before each shop')
        ->assertSee('8:00 am')
        ->assertSee('3:00 pm')
        ->assertSeeHtml('href="#when-things-happen"')
        ->assertSeeHtml('id="when-things-happen"');
});
