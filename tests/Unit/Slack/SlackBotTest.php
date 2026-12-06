<?php

use App\Slack\SlackBot;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Http\Client\ConnectionException;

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
        ->toBe('No Slack channel is set. Name the household channel on the Settings page, under Slack, like #meal-plan.');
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

/*
 * Did anything of the post leave the house? (MM-9 review, B1)
 *
 * A failure before the connection is made means nothing reached Slack, and the shop
 * can be given back. Anything later means the post may be in the channel. cURL's own
 * number decides first, because older Guzzle releases raised ConnectException for an
 * operation timeout too; the class decides only when there is no number.
 */

function aGuzzleFailure(string $class, string $message): Throwable
{
    return new $class($message, new Request('POST', SlackBot::ENDPOINT));
}

it('knows nothing was sent when the connection was never made', function (Throwable $failure) {
    expect(SlackBot::nothingWasSent($failure))->toBeTrue();
})->with([
    'DNS (cURL 6)' => fn () => aGuzzleFailure(ConnectException::class, 'cURL error 6: Could not resolve host: slack.com'),
    'refused (cURL 7)' => fn () => aGuzzleFailure(ConnectException::class, "cURL error 7: Failed to connect to slack.com port 443 after 2 ms: Couldn't connect to server"),
    'TLS handshake (cURL 35)' => fn () => aGuzzleFailure(ConnectException::class, 'cURL error 35: OpenSSL SSL_connect: Connection reset by peer'),
    'connect timeout' => fn () => aGuzzleFailure(ConnectTimeoutException::class, 'cURL error 28: Connection timed out after 10002 milliseconds'),
    'refused, with no cURL number' => fn () => aGuzzleFailure(ConnectException::class, 'Connection refused'),
    'wrapped by Laravel' => fn () => new ConnectionException(
        'cURL error 6: Could not resolve host: slack.com',
        0,
        aGuzzleFailure(ConnectException::class, 'cURL error 6: Could not resolve host: slack.com'),
    ),
]);

it('does not know, when the failure came after the request left', function (Throwable $failure) {
    expect(SlackBot::nothingWasSent($failure))->toBeFalse();
})->with([
    'operation timeout' => fn () => aGuzzleFailure(NetworkTimeoutException::class, 'cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received'),
    'reset after sending (cURL 56)' => fn () => aGuzzleFailure(NetworkException::class, 'cURL error 56: Recv failure: Connection reset by peer'),
    'empty reply (cURL 52)' => fn () => aGuzzleFailure(NetworkException::class, 'cURL error 52: Empty reply from server'),
    'an old Guzzle calling a timeout a connect failure' => fn () => aGuzzleFailure(ConnectException::class, 'cURL error 28: Operation timed out after 15001 milliseconds'),
    'an old Guzzle calling an empty reply a connect failure' => fn () => aGuzzleFailure(ConnectException::class, 'cURL error 52: Empty reply from server'),
    'nothing to go on' => fn () => new ConnectionException('Operation timed out'),
    'not a transport failure' => fn () => new RuntimeException('Something else'),
]);

/*
 * The text as Slack is sent it: escaped, and with nothing in it that can ping the channel.
 */

it('stops a dish name or a note from pinging the whole channel', function () {
    $prepared = SlackBot::prepare('Tacos for @channel, @Here and @EVERYONE');

    expect($prepared)->toBe("Tacos for @\u{2060}channel, @\u{2060}Here and @\u{2060}EVERYONE")
        ->and($prepared)->not->toContain('@channel');
});

it('turns Slack’s own mention syntax into plain text', function () {
    expect(SlackBot::prepare('<!channel> <!here|here> <@U123>'))
        ->toBe('&lt;!channel&gt; &lt;!here|here&gt; &lt;@U123&gt;');
});

it('leaves an email address and Slack’s bold, italic and strike alone', function () {
    expect(SlackBot::prepare('mail ana@here.com *bold* _italic_ ~gone~'))
        ->toBe('mail ana@here.com *bold* _italic_ ~gone~');
});
