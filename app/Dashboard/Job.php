<?php

namespace App\Dashboard;

use App\Reminders\AheadTask;
use App\Reminders\DueAhead;
use App\Reminders\NextBlocks;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * One tile in the dashboard's "Today" or "Tomorrow" column (MM-36): a shop, a prep
 * step or a thaw, the prep block, a kitchen project on it.
 *
 * A plain value, worded here so the view does none, and placed by the moment it is
 * due so a day's jobs can be put in time order (inTimeOrder()). The words are the
 * board's own, which are the prep reminder's and `/plan`'s (MM-14, MM-27): a
 * prep step still says "Start by 6:00 pm · for Chili tomorrow".
 *
 * `tone` and `icon` are a meaning from docs/design.md ("Icons"): shopping blue with
 * the cart, a prep step orange with the drop, a thaw cyan, the prep block and its
 * projects orange with the knife, a project that is done green with the tick.
 *
 * Unit-tested with no database (tests/Unit/Dashboard).
 */
final class Job
{
    public function __construct(
        /** When it is due, on the kitchen clock: the order of the column. */
        public readonly CarbonImmutable $at,
        public readonly string $title,
        public readonly ?string $state = null,
        public readonly string $tone = 'plain',
        public readonly ?string $icon = null,
        /** The "do this next" tile: today's shop, until its time has gone by. */
        public readonly bool $strong = false,
        /** A start that has gone by: written in the soft ink, and the state says "Overdue". */
        public readonly bool $overdue = false,
        /** A kitchen project already done: the state in done's words, with the tick. */
        public readonly bool $done = false,
        /**
         * Behind us: a shop gone by, a project done. Still shown in its place, but the
         * first to give up its place when a column is full (fitting()). An overdue
         * step is not spent: it still has to be done.
         */
        public readonly bool $spent = false,
    ) {}

    /**
     * A shop on today or tomorrow: "Shop at 10:00 am".
     *
     * Today's, before its time, is the strong tile and counts down ("in 19 min ·
     * Planned: Mon 12 Jan to Wed 14 Jan"). Once its time has gone by it stays, plain,
     * at its place in the day ("Gone by · …"), so the column still reads in time
     * order. Tomorrow's is plain, with no countdown.
     *
     * Whether it has gone by is the caller's, from NextBlocks::nextShop() (a shop
     * before the next one has), so the board has one rule for it, not two.
     *
     * @param  string  $about  what it buys for, in the board's words: "Planned: Thu 15 Jan to Sun 18 Jan",
     *                         "No plan yet for Thu 15 Jan to Sun 18 Jan"
     */
    public static function shop(CarbonImmutable $at, DateTimeInterface $now, string $about, bool $hasPassed): self
    {
        // Both on the shop's own clock, so "today" is the kitchen's day, not UTC's.
        $isToday = $at->isSameDay(CarbonImmutable::instance($now)->setTimezone($at->getTimezone()));

        $state = match (true) {
            $hasPassed => 'Gone by · '.$about,
            $isToday => self::countdown($now, $at).' · '.$about,
            default => $about,
        };

        return new self(
            at: $at,
            title: 'Shop at '.$at->format('g:i a'),
            state: $state,
            tone: 'shop',
            icon: 'cart',
            strong: $isToday && ! $hasPassed,
            spent: $hasPassed,
        );
    }

    /**
     * A prep step or a thaw, in the prep reminder's words (MM-13, MM-27):
     * "Soak the beans", "Start by 6:00 pm · for Chili tomorrow", or once the start
     * has gone by, "Overdue: it should have started by 6:00 pm · …".
     */
    public static function due(DueAhead $item, DateTimeInterface $now, DateTimeInterface $today): self
    {
        $isThaw = in_array($item->task->kind, [AheadTask::THAW, AheadTask::THAW_HALF], true);

        return new self(
            at: $item->startBy,
            title: $item->what(),
            state: $item->startLabelAt($now).' · '.$item->forWhat($today),
            tone: $isThaw ? 'thaw' : 'prep',
            icon: $isThaw ? 'snowflake-melt' : 'water',
            overdue: $item->isOverdueAt($now),
        );
    }

    /**
     * The prep block: "Prep block 8:00–9:00 pm", or while it is on, "Prep block now,
     * until 9:00 pm". The day is the column's heading, so it is not repeated.
     */
    public static function prepBlock(CarbonImmutable $start, CarbonImmutable $end, DateTimeInterface $now, ?string $state = null): self
    {
        $underway = $start->lessThanOrEqualTo($now);

        return new self(
            at: $start,
            title: $underway
                ? 'Prep block now, until '.$end->format('g:i a')
                : 'Prep block '.NextBlocks::timeRange($start, $end),
            state: $state,
            tone: 'prep',
            icon: 'knife',
        );
    }

    /**
     * A kitchen project on today's prep block (MM-12), in the plan page's words
     * (ProjectCard::status()): "Due since Fri 9 Jan", "Done Mon 12 Jan".
     *
     * @param  array{name: string, status: string, done: bool}  $project
     */
    public static function project(array $project, CarbonImmutable $block): self
    {
        return new self(
            at: $block,
            title: $project['name'],
            state: $project['status'],
            tone: $project['done'] ? 'done' : 'prep',
            icon: $project['done'] ? 'check' : 'knife',
            done: $project['done'],
            spent: $project['done'],
        );
    }

    /**
     * A day's jobs in the order they are due. Jobs due at the same moment keep the
     * order they were given in, so the projects follow their prep block.
     *
     * @param  array<int, self>  $jobs
     * @return array<int, self>
     */
    public static function inTimeOrder(array $jobs): array
    {
        // usort is stable (PHP 8.0+), which is what keeps a block's projects under it.
        usort($jobs, fn (self $a, self $b) => $a->at->getTimestamp() <=> $b->at->getTimestamp());

        return $jobs;
    }

    /**
     * The jobs a column has room for, in time order: all of them when they fit.
     * When they do not, what is behind us (a shop gone by, a project done) gives up
     * its place first, so tonight's prep block is not pushed into "and N more" by
     * the morning's shop; then the latest are left for "and N more". An overdue step
     * still counts: it still has to be done (MM-36 review).
     *
     * @param  array<int, self>  $jobs  in time order
     * @return array<int, self>
     */
    public static function fitting(array $jobs, int $limit): array
    {
        $over = count($jobs) - $limit;

        if ($over <= 0) {
            return $jobs;
        }

        $kept = [];

        foreach ($jobs as $job) {
            if ($job->spent && $over > 0) {
                $over--;

                continue;
            }

            $kept[] = $job;
        }

        return array_slice($kept, 0, $limit);
    }

    /**
     * How long until a moment, said for a glance across the room: "in 19 min",
     * "in 2 h 5 min", "in 3 h", or "now" within its minute. Whole minutes, counted
     * down, so 9:41:30 to a 10:00 shop is "in 18 min" only once 9:42 has come.
     */
    public static function countdown(DateTimeInterface $now, DateTimeInterface $then): string
    {
        $minutes = intdiv(
            CarbonImmutable::instance($then)->getTimestamp() - CarbonImmutable::instance($now)->startOfMinute()->getTimestamp(),
            60,
        );

        if ($minutes <= 0) {
            return 'now';
        }

        if ($minutes < 60) {
            return "in {$minutes} min";
        }

        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return "in {$hours} h".($rest === 0 ? '' : " {$rest} min");
    }
}
