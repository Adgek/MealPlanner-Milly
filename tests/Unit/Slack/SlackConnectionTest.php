<?php

use App\Slack\SlackConnection;

/*
 * What the Settings page says about the Slack hookup (MM-31), from the token alone
 * or from Slack's answer to auth.test. Plain values: the call itself is faked in
 * tests/Feature/SlackSettingsTest.php.
 */

it('says there is no token, which line to add, and where', function (?string $token) {
    $status = SlackConnection::notSetUp($token);

    expect($status->state)->toBe(SlackConnection::NOT_SET_UP)
        ->and($status->headline)->toBe('Slack is not set up: there is no bot token in .env.')
        ->and($status->envLine)->toBe('SLACK_BOT_USER_OAUTH_TOKEN=xoxb-…')
        ->and($status->fix)->toContain('.env');
})->with([null, '', '   ']);

it('says the token is still the placeholder from .env.example', function () {
    $status = SlackConnection::notSetUp('xoxb-replace-with-real-bot-token');

    expect($status->state)->toBe(SlackConnection::NOT_SET_UP)
        ->and($status->headline)->toContain('still the placeholder from .env.example')
        ->and($status->envLine)->toBe('SLACK_BOT_USER_OAUTH_TOKEN=xoxb-…');
});

it('says a token that is not a bot token is the wrong kind', function () {
    $status = SlackConnection::notSetUp('xoxp-a-user-token');

    expect($status->state)->toBe(SlackConnection::NOT_SET_UP)
        ->and($status->headline)->toContain('does not look like a Slack bot token')
        ->and($status->fix)->toContain('Bot User OAuth Token');
});

it('has nothing to say about a token that looks right until Slack has seen it', function () {
    expect(SlackConnection::notSetUp('xoxb-123-456-abc'))->toBeNull();
});

it('says who the bot is and which workspace it is in when Slack accepts the token', function () {
    $status = SlackConnection::fromAuthTest(200, [
        'ok' => true,
        'team' => 'Krebs Kitchen',
        'user' => 'milly',
        'url' => 'https://krebs-kitchen.slack.com/',
    ]);

    expect($status->state)->toBe(SlackConnection::CONNECTED)
        ->and($status->connected())->toBeTrue()
        ->and($status->headline)->toBe('Connected as milly to the Krebs Kitchen workspace.')
        ->and($status->fix)->toBeNull();
});

it('says the token was rejected, in plain words, with what to do', function (string $code, string $fix) {
    $status = SlackConnection::fromAuthTest(200, ['ok' => false, 'error' => $code]);

    expect($status->state)->toBe(SlackConnection::REJECTED)
        ->and($status->connected())->toBeFalse()
        ->and($status->headline)->toBe('Token rejected: Slack did not accept the bot token in .env ('.$code.').')
        ->and($status->fix)->toContain($fix);
})->with([
    ['invalid_auth', 'paste it into SLACK_BOT_USER_OAUTH_TOKEN'],
    ['not_authed', 'paste it into SLACK_BOT_USER_OAUTH_TOKEN'],
    ['token_expired', 'paste it into SLACK_BOT_USER_OAUTH_TOKEN'],
    ['token_revoked', 'Reinstall the app'],
    ['account_inactive', 'Reinstall the app'],
]);

it('says Slack had trouble, not that the token is wrong, when it answers with an error page', function () {
    $status = SlackConnection::fromAuthTest(503, null);

    expect($status->state)->toBe(SlackConnection::TROUBLE)
        ->and($status->headline)->toBe('Slack answered HTTP 503, so the connection could not be checked.');
});

it('says an answer it cannot read is not Slack’s', function () {
    expect(SlackConnection::fromAuthTest(200, null)->headline)
        ->toBe('Slack’s answer could not be read, so the connection could not be checked.');
});

it('says Slack had trouble when its answer has the right keys and the wrong shapes', function (array $body) {
    $status = SlackConnection::fromAuthTest(200, $body);

    expect($status->state)->toBe(SlackConnection::TROUBLE)
        ->and($status->headline)->toBe('Slack’s answer could not be read, so the connection could not be checked.');
})->with([
    'an error that is a list' => [['ok' => false, 'error' => ['invalid_auth']]],
    'a bot name that is a list' => [['ok' => true, 'team' => 'Krebs Kitchen', 'user' => ['milly']]],
    'a workspace that is a number' => [['ok' => true, 'team' => 42, 'user' => 'milly']],
    'an ok that is not a yes or a no' => [['ok' => 'yes', 'user' => 'milly']],
]);

it('passes on an error it does not know, by its code', function () {
    expect(SlackConnection::fromAuthTest(200, ['ok' => false, 'error' => 'ratelimited'])->headline)
        ->toBe('Slack would not check the token (ratelimited).');
});

it('says Slack is unreachable when nothing came back', function () {
    $status = SlackConnection::unreachable();

    expect($status->state)->toBe(SlackConnection::UNREACHABLE)
        ->and($status->headline)->toBe('Slack unreachable: this machine could not connect to slack.com.')
        ->and($status->fix)->toContain('internet connection');
});

it('comes back the same from the page as it went in', function () {
    $status = SlackConnection::fromAuthTest(200, ['ok' => true, 'team' => 'Krebs Kitchen', 'user' => 'milly'])
        ->withChannel(false, 'The bot is not in #meal-plan.');

    expect(SlackConnection::fromArray($status->toArray()))->toEqual($status);
});
