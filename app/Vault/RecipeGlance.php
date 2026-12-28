<?php

namespace App\Vault;

/**
 * The words on the recipe card that are worked out rather than stored (MM-41): how
 * far ahead a prep step starts, and whether the source is something to open.
 *
 * Plain values in and out, so tests/Unit/Vault pins each one (AGENTS.md).
 */
final class RecipeGlance
{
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
