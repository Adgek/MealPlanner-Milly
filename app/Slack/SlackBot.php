<?php

namespace App\Slack;

use App\Settings\HouseholdSettings;
use App\Slack\Exceptions\PlanNotPosted;
use App\Slack\Exceptions\PlanPostUnconfirmed;
use App\Slack\Exceptions\SlackNotConfigured;
use Carbon\CarbonImmutable;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The household's Slack channel, as one outbound call (MM-9).
 *
 * Outbound only: the bot posts with a token over HTTPS, so the home machine needs
 * no inbound connection (docs/decisions.md, row 4). The token comes from `.env`
 * through config/services.php, and stays there. The channel is a setting since
 * MM-31 (HouseholdSettings::slackChannel()), with the `.env` one as its fallback.
 *
 * Every call to Slack is made here: the posts, and the Settings page's check of
 * the token and the channel (MM-31).
 *
 * The call is made with the Http client rather than Laravel's Slack notification
 * channel, because the notification channel does not hand back the message's `ts`,
 * and the record of the post keeps that.
 */
final class SlackBot
{
    public const ENDPOINT = 'https://slack.com/api/chat.postMessage';

    /**
     * Who the token belongs to (MM-31). Needs no scope beyond the token itself.
     */
    public const AUTH_TEST = 'https://slack.com/api/auth.test';

    /**
     * The channels the bot is in (MM-31). Needs channels:read (and groups:read for a
     * private channel), which a bot that only posts does not have; then Slack says
     * `missing_scope`, and the page says Slack will not tell.
     */
    public const BOT_CHANNELS = 'https://slack.com/api/users.conversations';

    /**
     * How many pages of the bot's channels to read before giving up. A household bot
     * is in a handful; 5 pages of 200 is far past that.
     */
    public const MOST_CHANNEL_PAGES = 5;

    /**
     * The whole connection check, every call in it, in seconds (MM-31 review). The
     * page runs it as it opens, and Livewire queues a Save behind it, so a slow
     * Slack must not hold the household up for a minute.
     */
    public const CHECK_SECONDS = 8;

    /**
     * Not worth starting another call with less than this left of the budget.
     */
    private const LEAST_SECONDS_FOR_A_CALL = 1;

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
        'channel_not_found' => 'Slack cannot find that channel. Check the channel on the Settings page, under Slack.',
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
            return 'No Slack channel is set. Name the household channel on the Settings page, under Slack, like #meal-plan.';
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
        $problem = self::problemWith(self::token(), self::channel());

        if ($problem !== null) {
            throw new SlackNotConfigured($problem);
        }
    }

    /**
     * Where every post goes: the channel on the Settings page, or the one in .env
     * while none is saved there (MM-31).
     */
    public static function channel(): string
    {
        return HouseholdSettings::slackChannel();
    }

    /**
     * What the Settings page can say about the token without asking Slack: why it
     * cannot work (missing, the placeholder, not a bot token), or null when only
     * Slack can say more (MM-31).
     */
    public static function setUpProblem(): ?SlackConnection
    {
        return SlackConnection::notSetUp(self::token());
    }

    /**
     * The bot token, from .env. Read here and sent to Slack; never shown.
     */
    private static function token(): string
    {
        $token = config('services.slack.notifications.bot_user_oauth_token');

        return is_string($token) ? trim($token) : '';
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
     * $then is what a "not posted" sentence ends with: the scheduled posts try again
     * on the next run, and the Settings page's test post (MM-31) does not.
     *
     * @throws PlanNotPosted when nothing reached the channel: Slack answered that it did
     *                       not post, or the connection was never made
     * @throws PlanPostUnconfirmed when the request went out and no readable answer came back
     */
    public function post(string $text, string $what = 'the plan', string $then = 'The next run tries again.'): string
    {
        try {
            $response = Http::withToken(self::token())
                ->acceptJson()
                ->asJson()
                ->timeout(15)
                ->post(self::ENDPOINT, [
                    'channel' => self::channel(),
                    'text' => self::prepare($text),
                    // Never turn a plain @name into a mention (prepare() also sees to it).
                    'link_names' => false,
                    'unfurl_links' => false,
                    'unfurl_media' => false,
                ]);
        } catch (ConnectionException $failure) {
            if (self::nothingWasSent($failure)) {
                throw new PlanNotPosted(
                    'Could not reach Slack, so '.$what.' was not posted. '.$then.' ('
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
                'Slack answered HTTP %d, so %s was not posted. %s',
                $response->status(),
                $what,
                $then,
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
            $code = is_string($body['error'] ?? null) ? $body['error'] : 'unknown_error';

            throw new PlanNotPosted(
                self::REFUSALS[$code] ?? sprintf('Slack did not post %s (%s).', $what, $code),
                slackError: $code,
            );
        }

        return is_scalar($body['ts'] ?? null) ? (string) $body['ts'] : '';
    }

    /**
     * Is Slack working? (MM-31) The token is judged by its shape first, so a missing
     * one or the placeholder costs no call. Then `auth.test` says who the bot is, and
     * `users.conversations` whether it is in the channel, when Slack will say. The
     * whole check gets CHECK_SECONDS, however many calls it makes.
     *
     * Nothing here throws: whatever happens is a sentence for the Settings page.
     */
    public function check(): SlackConnection
    {
        $notSetUp = SlackConnection::notSetUp(self::token());

        if ($notSetUp !== null) {
            return $notSetUp;
        }

        $deadline = self::now() + self::CHECK_SECONDS;

        try {
            $response = $this->ask(self::AUTH_TEST, $deadline);
        } catch (ConnectionException) {
            return SlackConnection::unreachable();
        }

        $status = SlackConnection::fromAuthTest($response->status(), $response->json());

        if (! $status->connected()) {
            return $status;
        }

        return $this->withTheChannel($status, $deadline);
    }

    /**
     * Post a short test message to the household channel, as the plan would go
     * (MM-31). Refuses as the posts do when Slack is not set up.
     *
     * @return string Slack's timestamp for the message
     *
     * @throws SlackNotConfigured
     * @throws PlanNotPosted
     * @throws PlanPostUnconfirmed
     */
    public function testPost(string $text): string
    {
        self::assertConfigured();

        return $this->post($text, 'the test post', 'Press Send a test post to try again.');
    }

    /**
     * What Slack says about the bot and the channel, on a connected status: true or
     * false only when Slack said so, null whenever it did not (a missing scope, a
     * refusal, an answer that is not Slack's, more pages than the cap, no time left).
     */
    private function withTheChannel(SlackConnection $status, float $deadline): SlackConnection
    {
        $channel = self::channel();
        $bot = $status->bot ?? 'the bot';

        if ($channel === '') {
            return $status->withChannel(null, 'No channel is set yet: name it below.');
        }

        $notInTime = 'Slack did not say in time whether the bot is in '.$channel.'. Send a test post to find out.';
        $conversations = [];
        $cursor = null;

        for ($page = 0; $page < self::MOST_CHANNEL_PAGES; $page++) {
            if ($deadline - self::now() < self::LEAST_SECONDS_FOR_A_CALL) {
                return $status->withChannel(null, $notInTime);
            }

            try {
                $response = $this->ask(self::BOT_CHANNELS, $deadline, array_filter([
                    'types' => 'public_channel,private_channel',
                    'exclude_archived' => 'true',
                    'limit' => 200,
                    'cursor' => $cursor,
                ]));
            } catch (ConnectionException) {
                return $status->withChannel(null, 'Slack did not say whether the bot is in '.$channel.'. Send a test post to find out.');
            }

            $body = $response->json();
            $readable = is_array($body)
                && is_bool($body['ok'] ?? null)
                && (! array_key_exists('error', $body) || is_string($body['error']))
                && (! array_key_exists('needed', $body) || is_string($body['needed']))
                && (! array_key_exists('channels', $body) || is_array($body['channels']))
                && (! array_key_exists('response_metadata', $body) || is_array($body['response_metadata']))
                && is_string($body['response_metadata']['next_cursor'] ?? '');

            if (! $readable || $body['ok'] !== true) {
                $code = match (true) {
                    ! $readable => 'an answer that could not be read',
                    isset($body['error']) => $body['error'],
                    default => 'HTTP '.$response->status(),
                };

                if ($code === 'missing_scope') {
                    $needed = trim($body['needed'] ?? '') ?: 'channels:read';

                    return $status->withChannel(null, 'Slack will not say whether the bot is in '.$channel.' without the '.$needed
                        .' scope, which posting does not need. Send a test post: Slack refuses it if the bot is not in the channel.');
                }

                return $status->withChannel(null, 'Slack did not say whether the bot is in '.$channel.' ('.$code.'). Send a test post to find out.');
            }

            $conversations = [...$conversations, ...array_values($body['channels'] ?? [])];

            if (SlackChannel::isAmong($channel, $conversations)) {
                return $status->withChannel(true, 'The bot is in '.$channel.', so the plan and the reminders can land there.');
            }

            $cursor = $body['response_metadata']['next_cursor'] ?? '';

            if ($cursor === '') {
                return $status->withChannel(false, sprintf(
                    'Slack does not list %s among the bot’s channels. In Slack, open the channel and type /invite @%s, or check the channel’s name below.',
                    $channel,
                    $bot,
                ));
            }
        }

        // Pages left unread: the channel may be on one of them.
        return $status->withChannel(null, sprintf(
            'Slack lists more of the bot’s channels than this page reads, and %s was not among the first %d. Send a test post to find out.',
            $channel,
            self::MOST_CHANNEL_PAGES * 200,
        ));
    }

    /**
     * One read-only call to Slack's Web API with the bot token, in whatever is left
     * of the check's time.
     *
     * @param  array<string, mixed>  $query
     */
    private function ask(string $endpoint, float $deadline, array $query = []): Response
    {
        $left = max(self::LEAST_SECONDS_FOR_A_CALL, $deadline - self::now());

        return Http::withToken(self::token())
            ->acceptJson()
            ->connectTimeout(min(5, $left))
            ->timeout($left)
            ->get($endpoint, $query);
    }

    /**
     * The clock the check's budget runs on, in seconds. Carbon's, so a test can move it.
     */
    private static function now(): float
    {
        return (float) CarbonImmutable::now()->format('U.u');
    }
}
