<?php

namespace App\Slack;

use App\Slack\Exceptions\PlanNotPosted;
use App\Slack\Exceptions\PlanPostUnconfirmed;
use App\Slack\Exceptions\SlackNotConfigured;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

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
     * Post the text to the household channel and return Slack's timestamp for it.
     *
     * @throws PlanNotPosted when Slack answered that it did not post
     * @throws PlanPostUnconfirmed when the request went out and no answer came back
     */
    public function post(string $text): string
    {
        try {
            $response = Http::withToken((string) config('services.slack.notifications.bot_user_oauth_token'))
                ->acceptJson()
                ->asJson()
                ->timeout(15)
                ->post(self::ENDPOINT, [
                    'channel' => (string) config('services.slack.notifications.channel'),
                    'text' => self::escape($text),
                    'unfurl_links' => false,
                    'unfurl_media' => false,
                ]);
        } catch (ConnectionException $failure) {
            throw new PlanPostUnconfirmed(
                'Slack did not answer, so the plan may or may not have been posted. '
                .'Look in the channel before running the command again. ('.$failure->getMessage().')',
                previous: $failure,
            );
        }

        $body = $response->json();

        if (! $response->successful()) {
            throw new PlanNotPosted(sprintf(
                'Slack answered HTTP %d, so the plan was not posted. Try again.',
                $response->status(),
            ));
        }

        if (! is_array($body) || ($body['ok'] ?? false) !== true) {
            $code = is_array($body) ? (string) ($body['error'] ?? 'unknown_error') : 'unknown_error';

            throw new PlanNotPosted(self::REFUSALS[$code] ?? sprintf(
                'Slack did not post the plan (%s).',
                $code,
            ));
        }

        return (string) ($body['ts'] ?? '');
    }
}
