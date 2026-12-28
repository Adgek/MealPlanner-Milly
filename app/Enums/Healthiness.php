<?php

namespace App\Enums;

/**
 * How healthy the household says a recipe is (MM-46, decided in MM-43).
 *
 * Their own judgement, set in the recipe editor: no calories, and nothing in the app
 * works it out. A recipe nobody has rated has no case here. It is stored as null and
 * says so, because "medium" would be an answer nobody gave. The planner is to treat
 * null as medium (MM-48); that is its rule, not something to write into the row.
 */
enum Healthiness: string
{
    case Healthy = 'healthy';
    case Medium = 'medium';
    case Unhealthy = 'unhealthy';

    /**
     * The rating in words, for a recipe that may not have one.
     */
    public static function labelFor(?self $rating): string
    {
        return match ($rating) {
            self::Healthy => 'Healthy',
            self::Medium => 'Medium',
            self::Unhealthy => 'Unhealthy',
            null => 'Not rated yet',
        };
    }
}
