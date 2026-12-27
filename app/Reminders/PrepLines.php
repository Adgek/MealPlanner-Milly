<?php

namespace App\Reminders;

use DateTimeInterface;

/**
 * What each night of a window asks to be started ahead, as `/plan`'s night card says
 * it (MM-37): "Marinate the beef — Start by 4:00 pm on Mon 14 Dec", or "Overdue: it
 * should have started by …" once that has gone by.
 *
 * The tasks come from PrepReminders::tasksFrom(), the same source as the dashboard
 * and the Slack prep reminder, and are placed by AheadOfDinner's rule, so the card,
 * the tablet and Slack cannot disagree about a step or its time. Only a recipe's own
 * prep steps make a line: a freezer meal's thaw and a split's frozen half are left to
 * the dashboard and the reminder (the raw split has its own line on the card). A step
 * with no lead time is part of cooking, so it makes none either.
 *
 * Plain values in and out, so it is unit-tested with no database (AGENTS.md).
 */
final class PrepLines
{
    public function __construct(private readonly AheadOfDinner $rule) {}

    public static function fromSettings(): self
    {
        return new self(AheadOfDinner::fromSettings());
    }

    /**
     * @param  iterable<AheadTask>  $tasks  PrepReminders::tasksFrom() over the nights shown
     * @return array<string, array<int, string>> the night's date (Y-m-d) => its lines, in
     *                                           the order the tasks came (a recipe's step order)
     */
    public function byNight(iterable $tasks, DateTimeInterface $now): array
    {
        $lines = [];

        foreach ($tasks as $task) {
            if ($task->kind !== AheadTask::PREP || ! $task->needsStartingAhead()) {
                continue;
            }

            $due = new DueAhead($task, $this->rule->startBy($task));
            $lines[$task->night->toDateString()][] = $due->what().' — '.$due->datedStartLabelAt($now);
        }

        return $lines;
    }
}
