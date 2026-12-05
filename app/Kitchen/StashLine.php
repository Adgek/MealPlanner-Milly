<?php

namespace App\Kitchen;

/**
 * One freezer meal's count, as the plan page and the dashboard show it (MM-12).
 */
final class StashLine
{
    /**
     * @param  array<int, string>  $restockedBy  the kitchen projects that make it
     */
    public function __construct(
        public readonly string $name,
        public readonly int $portions,
        public readonly bool $low,
        public readonly array $restockedBy = [],
    ) {}

    /** "4 portions", "1 portion", "none left". */
    public function countLabel(): string
    {
        return match ($this->portions) {
            0 => 'none left',
            1 => '1 portion',
            default => $this->portions.' portions',
        };
    }

    /**
     * What a low count means, in one line: which project the next prep block
     * planned will get, or that nothing makes it.
     */
    public function lowNote(): ?string
    {
        if (! $this->low) {
            return null;
        }

        return $this->restockedBy === []
            ? 'Running low, and no kitchen project makes it. Add one on the Kitchen page.'
            : 'Running low: '.implode(' and ', $this->restockedBy).' goes on the next prep block that is planned.';
    }
}
