<?php

namespace App\Kitchen;

use App\Enums\ProjectDueReason;
use App\Models\PlanProject;
use Carbon\CarbonImmutable;

/**
 * One kitchen project on a prep block, as the plan page and the dashboard show it
 * (MM-12). Plain values and the wording, so the view words nothing.
 */
final class ProjectCard
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly CarbonImmutable $prepDate,
        public readonly ProjectDueReason $reason,
        public readonly ?CarbonImmutable $doneOn = null,
        /** When its cadence came round, for "due since Fri 9 Jan"; null if never done. */
        public readonly ?CarbonImmutable $dueOn = null,
        public readonly ?string $freezerItem = null,
        public readonly int $makes = 0,
        public readonly int $ingredientCount = 0,
    ) {}

    public static function of(PlanProject $row): self
    {
        $project = $row->project;
        $item = $project->producesFreezerItem;

        return new self(
            id: (int) $row->getKey(),
            name: $project->name,
            prepDate: $row->prep_date,
            reason: $row->reason,
            doneOn: $row->done_on,
            dueOn: (new ProjectCadence($project->last_done_on, $project->every_days))->dueOn(),
            freezerItem: $item?->name,
            makes: $item === null ? 0 : (int) $project->produces_portions,
            ingredientCount: (int) ($project->ingredients_count ?? 0),
        );
    }

    public function isDone(): bool
    {
        return $this->doneOn !== null;
    }

    /**
     * Why it is on the block, or when it was done: "Never done before", "Due since
     * Fri 9 Jan", "On early: Frozen minestrone is running low", "Done Mon 12 Jan".
     */
    public function status(): string
    {
        if ($this->doneOn !== null) {
            return 'Done '.$this->doneOn->format('D j M');
        }

        return match ($this->reason) {
            ProjectDueReason::NeverDone => 'Never done before',
            ProjectDueReason::StashLow => 'On early: '.($this->freezerItem ?? 'the freezer meal it makes').' is running low',
            ProjectDueReason::Due => $this->dueOn === null || ! $this->dueOn->lessThan($this->prepDate)
                ? 'Due '.$this->prepDate->format('D j M')
                : 'Due since '.$this->dueOn->format('D j M'),
        };
    }

    /** "Makes 6 portions of Frozen minestrone", or "Stocks the fridge". */
    public function makesLabel(): string
    {
        if ($this->freezerItem === null || $this->makes < 1) {
            return 'Stocks the fridge';
        }

        return sprintf('Makes %d %s of %s', $this->makes, $this->makes === 1 ? 'portion' : 'portions', $this->freezerItem);
    }

    /** What tapping "done" will do, for the confirmation before it does it. */
    public function confirmation(): string
    {
        return $this->freezerItem === null || $this->makes < 1
            ? sprintf('Mark %s done today?', $this->name)
            : sprintf(
                'Mark %s done today? It adds %d %s of %s to the freezer count.',
                $this->name,
                $this->makes,
                $this->makes === 1 ? 'portion' : 'portions',
                $this->freezerItem,
            );
    }
}
