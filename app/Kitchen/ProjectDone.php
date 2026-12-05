<?php

namespace App\Kitchen;

use Carbon\CarbonImmutable;

/**
 * What marking a kitchen project done did, as plain values, so the page can say
 * it in one sentence (MM-12).
 */
final class ProjectDone
{
    public function __construct(
        public readonly string $project,
        /** The day recorded: the block's, or the day it was made when that was earlier (DoneDay). */
        public readonly CarbonImmutable $doneOn,
        public readonly CarbonImmutable $prepDate,
        public readonly CarbonImmutable $nextDue,
        /** The freezer meal it tops up, or null for a project that stocks the fridge. */
        public readonly ?string $freezerItem = null,
        /** Portions that really went into the count (fewer than it makes when the count is capped). */
        public readonly int $portionsAdded = 0,
        public readonly int $portionsNow = 0,
        public readonly bool $capped = false,
        public readonly bool $retired = false,
    ) {}

    /**
     * "Big batch minestrone is done, on the Mon 12 Jan prep block. 6 portions of
     * Frozen minestrone went in the freezer, so there are 7 now. Next due Mon 2 Feb."
     *
     * It names the day recorded, because that is what the next due date counts from.
     */
    public function sentence(): string
    {
        $parts = [$this->doneOn->lessThan($this->prepDate)
            ? sprintf('%s is done, made %s, ahead of its prep block.', $this->project, $this->doneOn->format('D j M'))
            : sprintf('%s is done, on the %s prep block.', $this->project, $this->prepDate->format('D j M'))];

        if ($this->freezerItem !== null) {
            $parts[] = sprintf(
                '%d %s of %s went in the freezer, so there %s %d now.',
                $this->portionsAdded,
                $this->portionsAdded === 1 ? 'portion' : 'portions',
                $this->freezerItem,
                $this->portionsNow === 1 ? 'is' : 'are',
                $this->portionsNow,
            );

            if ($this->capped) {
                $parts[] = sprintf('The freezer count stops at %d, as it does on the Kitchen page.', StashLevel::MOST_PORTIONS);
            }

            if ($this->retired) {
                $parts[] = $this->freezerItem.' is out of the stash, so nothing is planned around it until you bring it back.';
            }
        }

        $parts[] = 'Next due '.$this->nextDue->format('D j M').'.';

        return implode(' ', $parts);
    }
}
