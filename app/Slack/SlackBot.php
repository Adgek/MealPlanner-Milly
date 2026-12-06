<?php

namespace App\Slack;

use App\Slack\Exceptions\PlanNotPosted;
use App\Slack\Exceptions\PlanPostUnconfirmed;
use App\Slack\Exceptions\SlackNotConfigured;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The household's Slack channel, as one outbound call (MM-9).
 *
 * Outbound only: the bot posts with a token over HTTPS, so the home machine needs
 * no inbound connection (docs/decisions.md, row 4). The token and the channel come
 * from `.env` through config/services.php, the names Laravel's own Slack channel
 * already uses.
 *
 * The call is made with the Http client rather than Laravel's Slack notification
 * channel, because the notification channel does not hand back the message's `ts`,
 * and the record of the post keeps that.
 */
final class SlackBot
{
    public const ENDPOINT = 'https://slack.com/api/chat.postMessage';

    /**
     * The longest text the post sends. Slack takes about 40,000 characters in one
     * message and answers `msg_too_long` past that; this leaves a margin under it.
     */
    public const TEXT_LIMIT = 39000;

    /**
     * cURL's numbers for a failure before the connection was made: the name did not
     * resolve, the connection was refused or never came up, or the TLS handshake
     * failed. No byte of the request has left at that point. It is Guzzle's own list
     * of connection errors (`CurlFactory::CURL_CONNECTION_ERRORS`).
     */
    private const CONNECT_PHASE_CURL_ERRORS = [5, 6, 7, 35, 51, 60, 83, 90, 91, 96, 97, 98, 101];

    /**
     * cURL's number for a timeout, which can be either side of the line: on connecting
     * (nothing sent) or while waiting for the answer (maybe posted).
     */
    private const CURL_TIMEOUT = 28;

    /**
     * What Slack's error codes mean to the household, when the code is one we know.
     */
    private const REFUSALS = [
        'not_in_channel' => 'The bot is not in that channel. Invite it with /invite @ followed by the bot\'s name, then try again.',
        'channel_not_found' => 'Slack cannot find that channel. Check SLACK_BOT_USER_DEFAULT_CHANNEL in .env.',
        'invalid_auth' => 'Slack did not accept the bot token. Check SLACK_BOT_USER_OAUTH_TOKEN in .env.',
        'not_authed' => 'Slack did not accept the bot token. Check SLACK_BOT_USER_OAUTH_TOKEN in .env.',
        'token_revoked' => 'Slack says the bot token was revoked. Reinstall the app and paste the new token into .env.',
        'missing_scope' => 'The Slack app does not have the chat:write scope. Add it, reinstall the app, and paste the token again.',
    ];

    /**
     * Why Slack cannot be used with these two values, as a sentence a person can act
     * on, or null when they look usable.
     *
     * Pure, so the placeholder and the missing value are unit-tested with no config
     * behind them. The token is checked by shape: a real one starts with `xoxb-`, and
     * the one .env.example ships says "replace" in it.
     */
    public static function problemWith(?string $token, ?string $channel): ?string
    {
        $token = trim((string) $token);
        $channel = trim((string) $channel);

        if ($token === '') {
            return 'SLACK_BOT_USER_OAUTH_TOKEN is not set in .env. Paste the Slack bot token there, then run the command again. The README says how to get one.';
        }

        if (str_contains($token, 'replace')) {
            return 'SLACK_BOT_USER_OAUTH_TOKEN in .env is still the placeholder from .env.example. Paste the Slack bot token there, then run the command again.';
        }

        if (! str_starts_with($token, 'xoxb-')) {
            return 'SLACK_BOT_USER_OAUTH_TOKEN in .env does not look like a Slack bot token, which starts with xoxb-.';
        }

        if ($channel === '') {
            return 'SLACK_BOT_USER_DEFAULT_CHANNEL is not set in .env. Name the household channel there, like #meal-plan.';
        }

        return null;
    }

    /**
     * Refuse to go on when Slack is not set up, before anything is planned or claimed.
     *
     * @throws SlackNotConfigured
     */
    public static function assertConfigured(): void
    {
        $problem = self::problemWith(
            config('services.slack.notifications.bot_user_oauth_token'),
            config('services.slack.notifications.channel'),
        );

        if ($problem !== null) {
            throw new SlackNotConfigured($problem);
        }
    }

    /**
     * The text as Slack reads it. Slack treats &, < and > as the start of its own
     * markup unless they are written as entities, so a dish called "Mac & cheese"
     * would be mangled. Escaped here, at sending, so the preview shows the text as
     * it was typed.
     */
    public static function escape(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }

    /**
     * The text exactly as it is sent: escaped, and unable to ping anybody.
     *
     * A recipe name or a note is the household's own text, and "Tacos for @channel"
     * must not notify the whole channel at 7 pm. Escaping turns Slack's own mention
     * syntax (`<!channel>`, `<@U123>`) into plain text; a word joiner after the @
     * stops the plain spellings, and reads the same. An email address is left alone,
     * and so are Slack's *bold*, _italic_ and ~strike~, which are only formatting.
     */
    public static function prepare(string $text): string
    {
        return (string) preg_replace(
            '/(?<![\w.@])@(channel|here|everyone)\b/iu',
            "@\u{2060}$1",
            self::escape($text),
        );
    }

    /**
     * Did this failure happen before any of the request left the house?
     *
     * Then Slack cannot have posted it, and the shop can be given back for the next
     * run (MM-9 review, B1: the wifi drops at 7 pm and DNS fails). Anything after the
     * connection — a timeout waiting for the answer, a reset — might have been posted,
     * and that is not this.
     *
     * cURL's own number decides first, because older Guzzle releases raised
     * ConnectException for an operation timeout (28) and an empty reply (52) as well.
     * A timeout counts as before only when Guzzle says it was the connect timeout. With
     * no number anywhere (another handler), a Guzzle ConnectException is taken at its word.
     */
    public static function nothingWasSent(Throwable $failure): bool
    {
        $chain = [];

        for ($link = $failure; $link !== null; $link = $link->getPrevious()) {
            $chain[] = $link;
        }

        foreach ($chain as $link) {
            if (preg_match('/cURL error (\d+)/', $link->getMessage(), $number) !== 1) {
                continue;
            }

            if ((int) $number[1] === self::CURL_TIMEOUT) {
                foreach ($chain as $candidate) {
                    if ($candidate instanceof ConnectTimeoutException) {
                        return true;
                    }
                }

                return false;
            }

            return in_array((int) $number[1], self::CONNECT_PHASE_CURL_ERRORS, true);
        }

        foreach ($chain as $link) {
            if ($link instanceof ConnectException) {
                return true;
            }
        }

        return false;
    }

    /**
     * Post the text to the household channel and return Slack's timestamp for it.
     *
     * $what names the post in the sentences a failure carries: "the plan" for MM-9's
     * post, "the dinner reminder for Tue 13 Jan" for MM-13's. Every post goes through
     * here, so each gets the same escaping, length guard and failure rules.
     *
     * @throws PlanNotPosted when nothing reached the channel: Slack answered that it did
     *                       not post, or the connection was never made
     * @throws PlanPostUnconfirmed when the request went out and no readable answer came back
     */
    public function post(string $text, string $what = 'the plan'): string
    {
        try {
            $response = Http::withToken((string) config('services.slack.notifications.bot_user_oauth_token'))
                ->acceptJson()
                ->asJson()
                ->timeout(15)
                ->post(self::ENDPOINT, [
                    'channel' => (string) config('services.slack.notifications.channel'),
                    'text' => self::prepare($text),
                    // Never turn a plain @name into a mention (prepare() also sees to it).
                    'link_names' => false,
                    'unfurl_links' => false,
                    'unfurl_media' => false,
                ]);
        } catch (ConnectionException $failure) {
            if (self::nothingWasSent($failure)) {
                throw new PlanNotPosted(
                    'Could not reach Slack, so '.$what.' was not posted. The next run tries again. ('
                    .$failure->getMessage().')',
                    previous: $failure,
                );
            }

            throw new PlanPostUnconfirmed(
                'Slack did not answer, so '.$what.' may or may not have been posted. Look in the channel. ('
                .$failure->getMessage().')',
                previous: $failure,
            );
        }

        if (! $response->successful()) {
            // A 4xx or 5xx is Slack saying it did not take the message. A 5xx can in
            // rare cases follow a post that landed; docs/decisions.md (MM-9) says why
            // that is accepted rather than holding the shop back.
            throw new PlanNotPosted(sprintf(
                'Slack answered HTTP %d, so %s was not posted. The next run tries again.',
                $response->status(),
                $what,
            ));
        }

        $body = $response->json();

        if (! is_array($body) || ! array_key_exists('ok', $body)) {
            // A 2xx that is not Slack's own answer: a proxy's page, a cut-off body. Slack
            // may have posted before it, so this is not a refusal.
            throw new PlanPostUnconfirmed(
                'Slack answered, but not in a way that could be read, so '.$what.' may or may not have been posted. '
                .'Look in the channel.',
            );
        }

        if ($body['ok'] !== true) {
            $code = (string) ($body['error'] ?? 'unknown_error');

            throw new PlanNotPosted(
                self::REFUSALS[$code] ?? sprintf('Slack did not post %s (%s).', $what, $code),
                slackError: $code,
            );
        }

        return (string) ($body['ts'] ?? '');
    }
}
