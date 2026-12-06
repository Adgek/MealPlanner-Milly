<?php

namespace App\Reminders;

use App\Kitchen\ProjectCard;
use App\Kitchen\StashLine;
use App\Planning\CalendarDate;
use App\Planning\NightRuns;
use App\Review\NightCard;
use App\Slack\PlanPostMessage;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * What each Slack reminder says (MM-13).
 *
 * Built from the values the pages already show, so Slack says what the tablet and
 * `/plan` say and cannot drift from them:
 *
 *   - **tonight** is NightCardBuilder's card (MM-9, MM-14): the cook under the
 *     household's own name, the time the picker allowed (`timeLabel()`, never the
 *     budget alone, MM-20), the kid off-ramp, then the planner's note — which
 *     carries MM-11's raw-split note — and the household's own reason, as two lines;
 *   - **a prep step or a thaw** is AheadOfDinner's DueAhead, in the dashboard's words
 *     ("Soak the beans — Start by 6:00 pm · for Chili tomorrow");
 *   - **a kitchen project** is ProjectCard's status and what it makes (MM-12);
 *   - **a low freezer meal** is StashLine's count and note (MM-12).
 *
 * Pure: nothing here reads the database, so the wording is unit-tested (AGENTS.md).
 * The Slack escaping of & < > and the mention guard are SlackBot::prepare()'s, at
 * sending, so the preview shows the text as typed.
 */
final class ReminderMessage
{
    /**
     * Tonight's dinner. A night nothing is planned for still gets a reminder: it is
     * the one evening the household most needs telling.
     */
    public static function dinner(DateTimeInterface $night, ?NightCard $card, string $planUrl): string
    {
        $heading = 'Tonight, '.CalendarDate::of($night)->format('D j M').': ';

        if ($card === null) {
            return $heading."nothing is planned yet.\n".'The plan: '.$planUrl."\n".PlanPostMessage::HOME_WIFI;
        }

        $lines = [$heading.$card->dinner];

        // A night off has no cook and no time; its line already says who is not cooking.
        if ($card->timeAvailable !== null) {
            $lines[] = 'Cooking: '.$card->cookAndTime();
        }

        if ($card->kidOffRamp !== null) {
            $lines[] = 'Kids: '.$card->kidOffRamp;
        }

        if ($card->explanation !== null) {
            $lines[] = $card->explanation;
        }

        if ($card->householdNote() !== null) {
            $lines[] = $card->householdNote();
        }

        if ($card->nothingFits) {
            $lines[] = rtrim((string) $card->deadEndAdvice(), '.').': '.$planUrl;
            $lines[] = PlanPostMessage::HOME_WIFI;
        }

        return implode("\n", $lines);
    }

    /**
     * What to start, in the order it has to start. Null when there is nothing, so
     * the reminder is not sent: "nothing to soak today" is not news.
     *
     * @param  array<int, DueAhead>  $items
     */
    public static function prep(DateTimeInterface $day, array $items): ?string
    {
        if ($items === []) {
            return null;
        }

        $day = CalendarDate::of($day);
        $lines = ['Prep to start, '.$day->format('D j M')];

        foreach ($items as $item) {
            $lines[] = sprintf(
                '• %s — %s %s · %s',
                $item->what(),
                $item->startByLabel(),
                $item->day()->equalTo($day) ? 'today' : strtolower(NextBlocks::dayWords($item->day(), $day)),
                $item->forWhat($day),
            );
        }

        return implode("\n", $lines);
    }

    /**
     * At the shop's own time: which nights its list buys for, and the kitchen
     * projects on the list with them.
     *
     * @param  array<int, CarbonImmutable>|null  $nights  the nights the shop's plan holds; null when it has no plan
     * @param  array<int, ProjectCard>  $projects  the projects on the plan's prep block
     */
    public static function shop(CarbonImmutable $shopAt, ?array $nights, array $projects, string $planUrl): string
    {
        $heading = 'Shopping now, '.$shopAt->format('g:i a');

        if ($nights === null || $nights === []) {
            return $heading."\n"
                .'There is no plan for this shop yet, so there is no list. Make one on the plan: '.$planUrl."\n"
                .PlanPostMessage::HOME_WIFI;
        }

        $count = NightRuns::count($nights);
        $lines = [sprintf('%s: the list for %s, %d night%s', $heading, NightRuns::label($nights), $count, $count === 1 ? '' : 's')];

        if ($projects !== []) {
            $lines[] = sprintf(
                'It also buys for the prep block on %s: %s',
                $projects[0]->prepDate->format('D j M'),
                implode(', ', array_map(fn (ProjectCard $project) => $project->name, $projects)),
            );
        }

        $lines[] = 'The list and its ticks: '.$planUrl;
        $lines[] = PlanPostMessage::HOME_WIFI;

        return implode("\n", $lines);
    }

    /**
     * At the start of the prep block: what is on it and why, and which freezer
     * meals are running low (MM-12 left "a low freezer meal in Slack" to here).
     *
     * @param  array<int, ProjectCard>  $projects  the placements on this block
     * @param  CarbonImmutable|null  $unplannedShop  the shop that buys for the block, when it has no plan
     * @param  array<int, StashLine>  $low  the freezer meals running low
     */
    public static function prepBlock(
        CarbonImmutable $start,
        CarbonImmutable $end,
        array $projects,
        ?CarbonImmutable $unplannedShop,
        array $low,
        string $planUrl,
    ): string {
        $lines = ['Prep block now, '.NextBlocks::timeRange($start, $end)];

        if ($projects === []) {
            $lines[] = $unplannedShop === null
                ? 'Nothing is on it: no kitchen project is due.'
                : sprintf('Nothing is on it: the %s shop that buys for it has no plan.', $unplannedShop->format('D j M'));
        } else {
            $lines[] = 'On it:';

            foreach ($projects as $project) {
                $lines[] = sprintf('• %s — %s. %s', $project->name, $project->status(), $project->makesLabel());
            }

            $lines[] = 'Mark each one done on the plan once it is made: '.$planUrl;
            $lines[] = PlanPostMessage::HOME_WIFI;
        }

        if ($low !== []) {
            $onThisBlock = array_map(
                fn (ProjectCard $project) => $project->name,
                array_filter($projects, fn (ProjectCard $project) => ! $project->isDone()),
            );

            $lines[] = 'Freezer stash running low:';

            foreach ($low as $item) {
                $here = array_values(array_intersect($item->restockedBy, $onThisBlock));

                $lines[] = sprintf(
                    '• %s — %s. %s',
                    $item->name,
                    $item->countLabel(),
                    $here === [] ? $item->lowNote() : implode(' and ', $here).' '.(count($here) === 1 ? 'is' : 'are').' on this block.',
                );
            }
        }

        return implode("\n", $lines);
    }
}
