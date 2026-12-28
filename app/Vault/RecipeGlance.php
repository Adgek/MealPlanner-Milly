<?php

namespace App\Vault;

/**
 * The words about a recipe that are worked out rather than stored: how far ahead a prep
 * step starts and whether the source is something to open, on its card (MM-41), and the
 * initials that stand in for its photo on the rows of /recipes (MM-42).
 *
 * Plain values in and out, so tests/Unit/Vault pins each one (AGENTS.md).
 */
final class RecipeGlance
{
    /** Words that say nothing about a dish, so "Mac and Cheese" is MC. */
    private const SMALL_WORDS = ['a', 'an', 'and', 'for', 'in', 'of', 'on', 'or', 'the', 'with'];

    /**
     * The dish's initials, for the circle where its photo would be: the first letter or
     * number of its first two words. "" when the name has neither, so the row keeps the
     * fork and knife.
     */
    public static function initials(string $name): string
    {
        $words = array_filter(
            preg_split('/\s+/u', $name) ?: [],
            fn (string $word): bool => preg_match('/[\p{L}\p{N}]/u', $word) === 1,
        );
        $telling = array_filter($words, fn (string $word): bool => ! in_array(mb_strtolower($word), self::SMALL_WORDS, true));

        $letters = array_map(function (string $word): string {
            preg_match('/[\p{L}\p{N}]/u', $word, $first);
            $capital = mb_strtoupper($first[0]);

            // "ß" has no capital of one letter.
            return mb_strlen($capital) === 1 ? $capital : $first[0];
        }, array_slice($telling === [] ? $words : $telling, 0, 2));

        return implode('', $letters);
    }

    /**
     * When a prep step starts, from its hours before dinner. The card is about the
     * recipe, not about a night, so it says "the night before" and never a time:
     * App\Reminders\AheadOfDinner works that out once there is a date.
     */
    public static function lead(int $hours): string
    {
        return match (true) {
            $hours <= 0 => 'While you cook',
            $hours === 1 => '1 hour before dinner',
            $hours === 24 => 'The night before, 24 hours ahead',
            $hours % 24 === 0 => intdiv($hours, 24).' days before dinner',
            default => $hours.' hours before dinner',
        };
    }

    /**
     * The site a source points at ("example.com"), or null when it isn't a web
     * address: a cookbook, "YouTube: …". Only http and https are ever a link, so
     * nothing typed there can run as a script.
     */
    public static function site(?string $source): ?string
    {
        $parts = parse_url(trim((string) $source));

        if (! is_array($parts) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return null;
        }

        $host = strtolower($parts['host'] ?? '');

        return $host === '' ? null : (string) preg_replace('/^www\./', '', $host);
    }
}
