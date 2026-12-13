<?php

namespace App\Kitchen;

use App\Enums\ProjectDueReason;

/**
 * What placing projects on one plan's prep block changes (MM-12), as plain values:
 * BlockPlacements decides it, KitchenProjects::placeOn() writes it.
 *
 * @template TKey of array-key
 */
final class BlockChanges
{
    /**
     * @param  array<TKey, ProjectDueReason>  $add  projects to put on the block
     * @param  array<TKey, ProjectDueReason>  $refresh  projects already on it, not done, still due: keep, with the block's date and this reason
     * @param  array<int, TKey>  $remove  projects on it, not done, that come off
     * @param  bool  $takeTheBlock  whether other plans' unfinished rows for the same block come off them
     */
    public function __construct(
        public readonly array $add = [],
        public readonly array $refresh = [],
        public readonly array $remove = [],
        public readonly bool $takeTheBlock = false,
    ) {}

    public function isEmpty(): bool
    {
        return $this->add === [] && $this->refresh === [] && $this->remove === [] && ! $this->takeTheBlock;
    }
}
