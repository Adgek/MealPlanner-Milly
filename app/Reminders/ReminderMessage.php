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
     * How long after the shop's time the shopping reminder still says "now". The
     * scheduler runs every minute, so a reminder later than this was held up: the
     * machine was off, or Slack was refusing. A tolerance of the machine's, not a
     * household value.
     */
    public const ON_TIME_MINUTES = 5;

    /**
     * Tonight's dinner. A night nothing is planned for still gets a reminder: it is
     * the one evening the household most needs telling.
     */
    public static function dinner(DateTimeInterface $night, ?NightCard $card, string $planUrl): string
    {
        $heading = 'Tonight, '.CalendarDate::of($night)->format('D j M').': ';

        if ($card === null) {
            return $heading."nothing is planned yet.\n".'The plan: '.$planUrl."\n".PlanPostMessage::whereItOpens($planUrl);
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
            $lines[] = PlanPostMessage::whereItOpens($planUrl);
        }

        return implode("\n", $lines);
    }

    /**
     * What to start, in the order it has to start. Null when there is nothing, so
     * the reminder is not sent: "nothing to soak today" is not news.
     *
     * A start already gone by when it is sent ($at) says so: "Overdue: it should have
     * started by 6:00 pm yesterday". That happens when the machine was off, or the prep
     * reminder time moved later (MM-13 review, B1); late is still worth saying, since
     * only starts for a dinner still to come are listed.
     *
     * @param  array<int, DueAhead>  $items
     */
    public static function prep(DateTimeInterface $day, array $items, DateTimeInterface $at): ?string
    {
        if ($items === []) {
            return null;
        }

        $day = CalendarDate::of($day);
        $lines = ['Prep to start, '.$day->format('D j M')];

        foreach ($items as $item) {
            $when = $item->startBy->format('g:i a').' '.self::dayFrom($item->day(), $day);

            $lines[] = $item->isOverdueAt($at)
                ? sprintf('• %s — Overdue: it should have started by %s · %s', $item->what(), $when, $item->forWhat($day))
                : sprintf('• %s — Start by %s · %s', $item->what(), $when, $item->forWhat($day));
        }

        return implode("\n", $lines);
    }

    /**
     * A reminder cut to its first line and the way to the plan: what goes out once when
     * Slack still says it is too long, as MM-9's post does, so a retry every minute is
     * not the answer.
     */
    public static function short(string $text, string $planUrl): string
    {
        return strtok($text, "\n")."\n\n".PlanPostMessage::TOO_LONG.' '.$planUrl."\n".PlanPostMessage::whereItOpens($planUrl);
    }

    /** "today", "tomorrow", "yesterday" or "on Mon 12 Jan", counted from the reminder's day. */
    private static function dayFrom(CarbonImmutable $date, CarbonImmutable $day): string
    {
        return match (CalendarDate::daysBetween($day, $date)) {
            0 => 'today',
            1 => 'tomorrow',
            -1 => 'yesterday',
            default => 'on '.$date->format('D j M'),
        };
    }

    /**
     * At the shop's own time: which nights its list buys for, and the kitchen
     * projects on the list with them.
     *
     * Sent more than ON_TIME_MINUTES after the shop's time ($at), it does not say "now":
     * it is due until midnight, so after the machine was off it can arrive in the
     * evening, and it says it is late (MM-13 review).
     *
     * @param  array<int, CarbonImmutable>|null  $nights  the nights the shop's plan holds; null when it has no plan
     * @param  array<int, ProjectCard>  $projects  the projects on the plan's prep block
     */
    public static function shop(CarbonImmutable $shopAt, ?array $nights, array $projects, string $planUrl, DateTimeInterface $at): string
    {
        $heading = CarbonImmutable::instance($at)->lessThan($shopAt->addMinutes(self::ON_TIME_MINUTES))
            ? 'Shopping now, '.$shopAt->format('g:i a')
            : 'Shopping today, '.$shopAt->format('g:i a').' — this reminder is late';

        if ($nights === null || $nights === []) {
            return $heading."\n"
                .'There is no plan for this shop yet, so there is no list. Make one on the plan: '.$planUrl."\n"
                .PlanPostMessage::whereItOpens($planUrl);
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
        $lines[] = PlanPostMessage::whereItOpens($planUrl);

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
            $lines[] = PlanPostMessage::whereItOpens($planUrl);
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
