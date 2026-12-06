<?php

use App\Slack\SlackChannel;

/*
 * The household's Slack channel as typed on the Settings page (MM-31): tidied into
 * the one spelling Slack and the page agree on, refused in words when it cannot be
 * a channel, and found in the list of the bot's channels Slack hands back.
 */

it('tidies a channel name into the spelling Slack shows', function (string $typed, string $tidy) {
    expect(SlackChannel::tidy($typed))->toBe($tidy);
})->with([
    'as Slack writes it' => ['#meal-plan', '#meal-plan'],
    'without the #' => ['meal-plan', '#meal-plan'],
    'with spaces round it' => ['  #meal-plan  ', '#meal-plan'],
    'in capitals' => ['#Meal-Plan', '#meal-plan'],
    'with two #' => ['##meal-plan', '#meal-plan'],
]);

it('keeps a channel id as Slack wrote it', function () {
    expect(SlackChannel::tidy(' C024BE91L '))->toBe('C024BE91L')
        ->and(SlackChannel::tidy('G0ABCDEFGH'))->toBe('G0ABCDEFGH')
        // Typed with a # in front, it is still the id, not a name in lowercase.
        ->and(SlackChannel::tidy('#C024BE91L'))->toBe('C024BE91L');
});

it('leaves an empty channel empty, which means the one in .env', function (?string $typed) {
    expect(SlackChannel::tidy($typed))->toBe('');
})->with([null, '', '   ', '#', ' # ']);

it('accepts a channel name or a channel id', function (string $channel) {
    expect(SlackChannel::problemWith($channel))->toBeNull();
})->with(['#meal-plan', '#family_dinner', '#kitchen2', '#cuisine-été', 'C024BE91L', '']);

it('refuses what cannot be a Slack channel, in words', function (string $channel, string $says) {
    expect(SlackChannel::problemWith(SlackChannel::tidy($channel)))->toContain($says);
})->with([
    'a space' => ['#meal plan', 'one word'],
    'a comma' => ['#meal,plan', 'one word'],
    'a person' => ['@milly', 'one word'],
    'a link' => ['https://example.slack.com/archives/C024BE91L', 'one word'],
    'too long' => ['#'.str_repeat('a', 81), '80 characters'],
]);

it('finds the channel among the bot’s channels by name or by id', function () {
    $channels = [
        ['id' => 'C111111111', 'name' => 'general'],
        ['id' => 'C024BE91L', 'name' => 'meal-plan'],
    ];

    expect(SlackChannel::isAmong('#meal-plan', $channels))->toBeTrue()
        ->and(SlackChannel::isAmong('C024BE91L', $channels))->toBeTrue()
        ->and(SlackChannel::isAmong('#random', $channels))->toBeFalse()
        ->and(SlackChannel::isAmong('C999999999', $channels))->toBeFalse()
        ->and(SlackChannel::isAmong('', $channels))->toBeFalse();
});
