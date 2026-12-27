<?php

namespace App\Slack;

/**
 * Whether Slack is working, as the Settings page says it (MM-31).
 *
 * Built from the token alone when it cannot be right (missing, the placeholder,
 * not a bot token), or from Slack's answer to `auth.test` when it might be. Plain
 * values, so every sentence is unit-tested with no network; SlackBot::check() is
 * the one place that makes the call.
 *
 * The token itself is never part of this: the page says where it lives and how to
 * change it, and never shows it (docs/decisions.md, "What MM-31 added").
 */
final class SlackConnection
{
    public const CONNECTED = 'connected';

    public const NOT_SET_UP = 'not_set_up';

    public const REJECTED = 'rejected';

    public const UNREACHABLE = 'unreachable';

    public const TROUBLE = 'trouble';

    /**
     * The line a household adds to .env, with the token's start for a shape.
     */
    public const ENV_LINE = 'SLACK_BOT_USER_OAUTH_TOKEN=xoxb-…';

    /**
     * Where the token comes from, and what happens after it is pasted.
     */
    private const WHERE_THE_TOKEN_IS = 'In a browser, open api.slack.com/apps, pick the app, then OAuth & Permissions, and copy the Bot User OAuth Token (it starts with xoxb-). ';

    private const AFTER_EDITING_ENV = 'On the home server that file is app.env, in ~/docker/mealplanner-milly. Save it, run `docker compose up -d` in the same folder, then press Check connection.';

    /**
     * Slack's codes for a token it will not take, and what to do about each.
     */
    private const REJECTIONS = [
        'invalid_auth' => 'copy',
        'not_authed' => 'copy',
        'token_expired' => 'copy',
        'token_revoked' => 'reinstall',
        'account_inactive' => 'reinstall',
    ];

    private function __construct(
        public readonly string $state,
        public readonly string $headline,
        public readonly ?string $fix = null,
        public readonly ?string $envLine = null,
        public readonly ?string $workspace = null,
        public readonly ?string $bot = null,
        public readonly ?bool $inChannel = null,
        public readonly ?string $channelNote = null,
    ) {}

    /**
     * What is wrong with the token before Slack is asked, or null when it looks
     * like a bot token and only Slack can say more. The same three cases as
     * SlackBot::problemWith(), in the page's words.
     */
    public static function notSetUp(?string $token): ?self
    {
        $token = trim((string) $token);

        $headline = match (true) {
            $token === '' => 'Slack is not set up: there is no bot token in .env.',
            str_contains($token, 'replace') => 'Slack is not set up: the bot token in .env is still the placeholder from .env.example.',
            ! str_starts_with($token, 'xoxb-') => 'The token in .env does not look like a Slack bot token, which starts with xoxb-.',
            default => null,
        };

        if ($headline === null) {
            return null;
        }

        return new self(
            self::NOT_SET_UP,
            $headline,
            self::WHERE_THE_TOKEN_IS.'Put it on this line in .env, on the machine the app runs on. '.self::AFTER_EDITING_ENV,
            self::ENV_LINE,
        );
    }

    /**
     * Slack's answer to `auth.test`: the HTTP status and the decoded body.
     */
    public static function fromAuthTest(int $status, mixed $body): self
    {
        if ($status < 200 || $status >= 300) {
            return new self(
                self::TROUBLE,
                sprintf('Slack answered HTTP %d, so the connection could not be checked.', $status),
                'That is usually Slack’s end, not the token. Check again in a few minutes. The posts wait and try again on their own.',
            );
        }

        if (! self::readable($body)) {
            return new self(
                self::TROUBLE,
                'Slack’s answer could not be read, so the connection could not be checked.',
                'Something between this machine and Slack answered instead. Check again in a few minutes.',
            );
        }

        if ($body['ok'] === true) {
            $bot = trim($body['user'] ?? '') ?: 'the bot';
            $workspace = trim($body['team'] ?? '') ?: 'its';

            return new self(
                self::CONNECTED,
                sprintf('Connected as %s to the %s workspace.', $bot, $workspace),
                workspace: $workspace,
                bot: $bot,
            );
        }

        $code = $body['error'] ?? 'unknown_error';

        if (! array_key_exists($code, self::REJECTIONS)) {
            return new self(
                self::TROUBLE,
                sprintf('Slack would not check the token (%s).', $code),
                'Check again in a few minutes. If it says the same, look the code up at api.slack.com/methods/auth.test.',
            );
        }

        $fix = self::REJECTIONS[$code] === 'reinstall'
            ? 'Reinstall the app to the workspace at api.slack.com/apps, copy the new Bot User OAuth Token (it starts with xoxb-), and paste it into SLACK_BOT_USER_OAUTH_TOKEN in .env. '
            : self::WHERE_THE_TOKEN_IS.'Then paste it into SLACK_BOT_USER_OAUTH_TOKEN in .env, replacing the one there. ';

        return new self(
            self::REJECTED,
            sprintf('Token rejected: Slack did not accept the bot token in .env (%s).', $code),
            $fix.self::AFTER_EDITING_ENV,
        );
    }

    /**
     * Is this Slack's own answer, in the shapes Slack sends? A proxy or a broken
     * answer can be valid JSON with a list where a name should be; that is trouble
     * to report, not a string to make of it (MM-31 review).
     *
     * @phpstan-assert-if-true array{ok: bool, error?: string, user?: string, team?: string} $body
     */
    private static function readable(mixed $body): bool
    {
        if (! is_array($body) || ! is_bool($body['ok'] ?? null)) {
            return false;
        }

        foreach (['error', 'user', 'team'] as $key) {
            if (array_key_exists($key, $body) && ! is_string($body[$key])) {
                return false;
            }
        }

        return true;
    }

    /**
     * No answer at all: the name did not resolve, the connection was refused, or it
     * timed out.
     */
    public static function unreachable(): self
    {
        return new self(
            self::UNREACHABLE,
            'Slack unreachable: this machine could not connect to slack.com.',
            'Check the machine’s internet connection, then check again. The posts wait and try again on their own once it is back.',
        );
    }

    /**
     * The same status, with what Slack says about the bot and the channel:
     * true or false when it said, null when it would not.
     */
    public function withChannel(?bool $inChannel, string $note): self
    {
        return new self(
            $this->state,
            $this->headline,
            $this->fix,
            $this->envLine,
            $this->workspace,
            $this->bot,
            $inChannel,
            $note,
        );
    }

    public function connected(): bool
    {
        return $this->state === self::CONNECTED;
    }

    /**
     * For a Livewire property, which holds plain arrays.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function fromArray(array $values): self
    {
        return new self(
            (string) ($values['state'] ?? self::TROUBLE),
            (string) ($values['headline'] ?? ''),
            $values['fix'] ?? null,
            $values['envLine'] ?? null,
            $values['workspace'] ?? null,
            $values['bot'] ?? null,
            $values['inChannel'] ?? null,
            $values['channelNote'] ?? null,
        );
    }
}
