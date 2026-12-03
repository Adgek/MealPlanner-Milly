<?php

use App\Slack\SlackBot;

/*
 * The Slack checks that need no network (MM-9): whether the token and channel look
 * usable, and the escaping Slack needs. The call itself is tested with Http::fake()
 * in tests/Feature/Slack.
 */

it('says the token is not set, in a sentence, when it is missing', function () {
    expect(SlackBot::problemWith(null, '#meal-plan'))
        ->toBe('SLACK_BOT_USER_OAUTH_TOKEN is not set in .env. Paste the Slack bot token there, then run the command again. The README says how to get one.');
});

it('refuses the placeholder from .env.example, by name', function () {
    expect(SlackBot::problemWith('xoxb-replace-with-real-bot-token', '#meal-plan'))
        ->toContain('still the placeholder from .env.example');
});

it('refuses a value that is not a bot token', function () {
    expect(SlackBot::problemWith('xoxp-a-user-token', '#meal-plan'))
        ->toBe('SLACK_BOT_USER_OAUTH_TOKEN in .env does not look like a Slack bot token, which starts with xoxb-.');
});

it('says the channel is not set when the token is fine', function () {
    expect(SlackBot::problemWith('xoxb-123-456-abc', ''))
        ->toBe('SLACK_BOT_USER_DEFAULT_CHANNEL is not set in .env. Name the household channel there, like #meal-plan.');
});

it('accepts a real-looking token and a channel', function () {
    expect(SlackBot::problemWith('xoxb-123-456-abc', '#meal-plan'))->toBeNull();
});

it('escapes the three characters Slack reads as markup', function () {
    expect(SlackBot::escape('Mac & cheese <now> >'))->toBe('Mac &amp; cheese &lt;now&gt; &gt;');
});

it('escapes an ampersand once, not twice', function () {
    expect(SlackBot::escape('a &amp; b'))->toBe('a &amp;amp; b');
});
