<?php

namespace App\Slack;

/**
 * The household's Slack channel, as the Settings page takes it (MM-31).
 *
 * Plain values only, so the rules are unit-tested with no Slack and no database.
 * A channel is either a name ("#meal-plan", which is how Slack shows it and how
 * the household will type it) or a channel id ("C024BE91L", from the channel's
 * "About" panel), and chat.postMessage takes either.
 */
final class SlackChannel
{
    /**
     * Slack's own limit on a channel name, not counting the #.
     */
    public const LONGEST_NAME = 80;

    /**
     * A channel id: C for a channel, G for an old private one, D for a direct message.
     */
    private const ID = '/^[CGD][A-Z0-9]{8,}$/';

    /**
     * What a channel name may hold: lowercase letters (Slack allows some beyond a to z),
     * numbers, hyphens and underscores.
     */
    private const NAME = '/^#[\p{L}\p{M}\p{N}_-]+$/u';

    /**
     * One spelling for a channel: "#meal-plan", however it was typed. Names are
     * lowercase in Slack, so "#Meal-Plan" is the same channel. An id is kept as it
     * is, without a # typed in front of it. Nothing at all (or a lone #) is "",
     * which means the channel in .env.
     */
    public static function tidy(?string $typed): string
    {
        $name = ltrim(trim((string) $typed), '#');

        if (preg_match(self::ID, $name) === 1) {
            return $name;
        }

        return $name === '' ? '' : '#'.mb_strtolower($name);
    }

    /**
     * Why this (tidied) channel cannot be a Slack channel, in words, or null.
     * Empty is fine: it means the one in .env.
     */
    public static function problemWith(string $channel): ?string
    {
        if ($channel === '' || preg_match(self::ID, $channel) === 1) {
            return null;
        }

        if (preg_match(self::NAME, $channel) !== 1) {
            return 'A channel is one word, like #meal-plan: letters, numbers, - and _, with no spaces.';
        }

        if (mb_strlen($channel) - 1 > self::LONGEST_NAME) {
            return 'Slack keeps a channel’s name to '.self::LONGEST_NAME.' characters. Check the name in Slack.';
        }

        return null;
    }

    /**
     * Is the channel one of these, as Slack lists the bot's channels
     * (`users.conversations`: each with an `id` and a `name` without the #)?
     *
     * @param  array<int, mixed>  $conversations
     */
    public static function isAmong(string $channel, array $conversations): bool
    {
        if ($channel === '') {
            return false;
        }

        foreach ($conversations as $conversation) {
            if (! is_array($conversation)) {
                continue;
            }

            if (($conversation['id'] ?? null) === $channel) {
                return true;
            }

            if (is_string($conversation['name'] ?? null) && '#'.mb_strtolower($conversation['name']) === $channel) {
                return true;
            }
        }

        return false;
    }
}
