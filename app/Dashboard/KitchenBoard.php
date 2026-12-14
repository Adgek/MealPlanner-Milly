<?php

namespace App\Dashboard;

use App\Enums\NightSelection;
use App\Enums\ProjectDueReason;
use App\Kitchen\ProjectCadence;
use App\Kitchen\ProjectCard;
use App\Models\FreezerItem;
use App\Models\KitchenProject;
use App\Models\Plan;
use App\Models\PlanNight;
use App\Planning\CalendarDate;
use App\Planning\MealPlanner;
use App\Planning\NightRuns;
use App\Planning\Pick;
use App\Planning\PlanningRules;
use App\Planning\RawSplitPairing;
use App\Planning\ShoppingCalendar;
use App\Reminders\AheadOfDinner;
use App\Reminders\NextBlocks;
use App\Reminders\PrepReminders;
use App\Review\NightCard;
use App\Review\NightCardBuilder;
use App\Settings\HouseholdSettings;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * Everything the kitchen dashboard shows (MM-14), read in one go and handed to
 * the page as plain values, so the view never touches the database.
 *
 * What it reads, and does not re-derive:
 *
 *   - **a night is NightCardBuilder's card**, built from the row and its Pick
 *     exactly as `/plan` and the Slack post build it (MM-9): the household's name
 *     for the cook, the time the picker allowed (MM-20), the kid off-ramp, the
 *     planner's note and the household's reason;
 *   - **"tonight" is the kitchen's date** (`CalendarDate::in($now, time_zone)`),
 *     so it moves at midnight in the kitchen, not at midnight UTC;
 *   - **which nights a shop buys for is ShoppingCalendar's** (MM-6), and when the
 *     next shop and prep block are is NextBlocks', both from Settings;
 *   - **what to start today and tomorrow is AheadOfDinner's**, over the tasks
 *     PrepReminders reads off the same nights;
 *   - **how a night looks** (MM-36) is its card's, as `/plan` draws it (MM-37:
 *     dishTone(), cookTone(), timeTone(), splitNote, plannerNote), with the
 *     recipe's photo beside it; a day's jobs, in time order, are Job's, plain
 *     values worded here so the view only lays them out.
 *
 * Its cost is fixed, because the page polls: one settings read (when drawn inside
 * HouseholdSettings::readingOnce(), as the page does), one query for the nights
 * and three for what hangs off them, two for the next shop's plan, one for the
 * stash, one for the projects and one for what is on the next prep block (MM-12). It does not grow with the vault, the history
 * or the number of plans. KitchenDashboardTest counts it.
 */
final class KitchenBoard
{
    /**
     * How many nights after tonight the board lists: a week at a glance with
     * tonight. This is how much fits on the tablet's screen (MM-1: 1280×800
     * landscape), not a household value. A window is at most seven nights, so
     * the rest of the window always fits.
     */
    public const NIGHTS_AFTER_TONIGHT = 6;

    /** Under the cook's name on tonight's card. */
    public const COOK_LABEL = 'Cooking';

    /** Under the time on tonight's card. */
    public const TIME_LABEL = 'Time to cook';

    /** The week strip's tile where the next shop falls. */
    public const SHOP_LABEL = 'Shop';

    /**
     * Only what the page reads: what the jobs and the strip are made from stays
     * inside read().
     *
     * @param  array<int, array{kind: 'night', day: string, card: ?NightCard, photo: ?string}|array{kind: 'shop', when: string}>  $comingUp
     * @param  array<int, Job>  $todayJobs
     * @param  array<int, Job>  $tomorrowJobs
     * @param  array<int, array{name: string, portions: int, low: bool}>  $stash
     */
    public function __construct(
        /** Now, on the kitchen clock. */
        public readonly CarbonImmutable $now,
        /** The kitchen's date: the night "tonight" is. */
        public readonly CarbonImmutable $today,
        /** Tonight's card, or null when nothing is planned for tonight. */
        public readonly ?NightCard $tonight,
        /** Tonight's dish's photo, the large file (MM-35), or null: the card's dishIcon() stands in. */
        public readonly ?string $tonightPhoto,
        /** When dinner is, from Settings: "6:00 pm". */
        public readonly string $dinnerTime,
        /** The nights after tonight, with a "shop" row where a new window starts. */
        public readonly array $comingUp,
        /** Today's jobs in time order (MM-36): the shop, prep and thaws, the prep block and its projects. */
        public readonly array $todayJobs,
        /** Tomorrow's, the same way, with the block's projects named under it. */
        public readonly array $tomorrowJobs,
        /** The next shop, for its badge. */
        public readonly CarbonImmutable $nextShop,
        /** The next prep block, for its badge. */
        public readonly CarbonImmutable $prepBlockStart,
        public readonly CarbonImmutable $prepBlockEnd,
        /** The freezer meals in the vault, for the freezer badge. */
        public readonly array $stash,
    ) {}

    public static function read(?DateTimeInterface $now = null): self
    {
        $timeZone = HouseholdSettings::timeZone();
        $now = CarbonImmutable::instance($now ?? CarbonImmutable::now())->setTimezone($timeZone);
        $today = CalendarDate::in($now, $timeZone);
        $tomorrow = $today->addDay();
        $lastShown = $today->addDays(self::NIGHTS_AFTER_TONIGHT);

        $ahead = AheadOfDinner::fromSettings();
        $calendar = ShoppingCalendar::fromSettings();
        $blocks = NextBlocks::fromSettings();
        $rules = PlanningRules::fromSettings();

        // One read for every night the board shows and every night whose prep
        // could fall today or tomorrow.
        $readThrough = max($lastShown, $ahead->lastNightToRead($tomorrow));
        $nights = PrepReminders::nights($today, $readThrough)->get()
            ->keyBy(fn (PlanNight $night) => $night->date->toDateString());

        // The raw splits (MM-11) need each night's whole window, so they are read
        // for the plans these nights belong to, in a fixed number of queries. They
        // give the nights their notes and the frozen halves their thaws (MM-27).
        $splits = (new MealPlanner)->splitsAcross($nights);
        $splitNotes = RawSplitPairing::notesByDate($splits);

        $picks = $nights->map(fn (PlanNight $night, string $date) => Pick::fromPlanNight($night, $rules)->withSplitNote($splitNotes[$date] ?? null));

        $card = fn (string $date): ?NightCard => $nights->has($date)
            ? NightCardBuilder::for($nights->get($date), $picks->get($date))
            : null;

        // The dish's photo (MM-35), off the recipe the nights already loaded: `large`
        // for tonight's card, `small` for a circle. Null for no photo, and for any
        // night whose dinner is not a recipe; the card's dishIcon() stands in.
        $photo = function (string $date, string $size) use ($nights): ?string {
            $night = $nights->get($date);

            return $night?->selection === NightSelection::Recipe ? $night->recipe?->photoUrl($size) : null;
        };

        $tasks = PrepReminders::tasksFrom($nights, $splits);

        $nextShop = $blocks->nextShop($now);
        $nextShopWindow = $calendar->windowFor($nextShop);

        // The nights after tonight, with a tile where the next shop falls: before
        // the first night it buys for.
        $comingUp = [];

        for ($date = $tomorrow; $date->lessThanOrEqualTo($lastShown); $date = $date->addDay()) {
            if ($date->equalTo($nextShopWindow->firstNight)) {
                $comingUp[] = [
                    'kind' => 'shop',
                    // "Wed 5:30 pm", "Today 10:00 am".
                    'when' => ucfirst(self::shortDay($nextShop, $today)).' '.$nextShop->format('g:i a'),
                ];
            }

            $comingUp[] = [
                'kind' => 'night',
                // The strip's short day: a week fits, so the weekday is enough.
                'day' => $date->format('D'),
                'card' => $card($date->toDateString()),
                'photo' => $photo($date->toDateString(), 'small'),
            ];
        }
        $nextPlan = Plan::query()
            ->with(['nights' => fn ($query) => $query->select(['id', 'plan_id', 'date'])])
            ->firstWhere('shopping_date', $nextShopWindow->shoppingDate->toDateString());
        $nextShopPlanned = $nextPlan === null || $nextPlan->nights->isEmpty()
            ? null
            : NightRuns::label($nextPlan->nights->pluck('date'));

        [$prepStart, $prepEnd] = $blocks->nextPrepBlock($now);

        $stash = FreezerItem::query()->inTheVault()->orderBy('name')->get();
        $block = CalendarDate::of($prepStart);
        [$prepProjects, $unplannedShop, $nextProject] = self::projects(
            $today,
            $block,
            $calendar,
            $stash,
            // A planned window has a row for every night still to come, so the
            // nights already read say whether the block's shop is planned.
            $block->lessThanOrEqualTo($readThrough) ? $nights->has($block->toDateString()) : null,
        );

        $prepToday = $ahead->dueOn($tasks, $today);
        $prepTomorrow = $ahead->dueOn($tasks, $tomorrow);

        // What a shop buys for, in the words the old "Next shop" panel used.
        $shopAbout = fn (CarbonImmutable $shop): string => match (true) {
            ! $shop->equalTo($nextShop) => 'for '.$calendar->windowFor($shop)->label(),
            $nextShopPlanned === null => 'No plan yet for '.$nextShopWindow->label(),
            default => 'Planned: '.$nextShopPlanned,
        };

        // The jobs of one day, in time order: its shop, what to start or thaw, and
        // the prep block if it falls that day. Today lists the block's projects as
        // tiles of their own; tomorrow names them under the block.
        $jobsOn = function (CarbonImmutable $day, array $due, bool $detailed) use (
            $blocks, $now, $today, $nextShop, $shopAbout, $prepStart, $prepEnd, $block, $prepProjects, $unplannedShop, $nextProject,
        ): array {
            $jobs = [];

            if (($shop = $blocks->shopOn($day)) !== null) {
                // Gone by is NextBlocks' answer, not a second rule: a shop before the
                // next one is behind us.
                $jobs[] = Job::shop($shop, $now, $shopAbout($shop), hasPassed: $shop->lessThan($nextShop));
            }

            foreach ($due as $item) {
                $jobs[] = Job::due($item, $now, $today);
            }

            if ($block->equalTo($day)) {
                $nothing = $prepProjects === []
                    ? 'Nothing due on the prep block.'.($nextProject ? " Next: {$nextProject['name']}, {$nextProject['when']}." : '')
                    : null;
                $unplanned = $unplannedShop === null ? null : 'On the list once the '.$unplannedShop->format('D j M').' shop is planned.';

                // Tomorrow names the projects, and says when they are only what
                // planning will put there: "Big batch minestrone · Fresh hummus. On
                // the list once the Sun 11 Jan shop is planned."
                $named = implode(' · ', array_column($prepProjects, 'name'));

                $jobs[] = Job::prepBlock($prepStart, $prepEnd, $now, $nothing ?? match (true) {
                    $detailed => $unplanned,
                    $unplanned === null => $named,
                    default => $named.'. '.$unplanned,
                });

                if ($detailed) {
                    foreach ($prepProjects as $project) {
                        $jobs[] = Job::project($project, $prepStart);
                    }
                }
            }

            return Job::inTimeOrder($jobs);
        };

        return new self(
            now: $now,
            today: $today,
            tonight: $card($today->toDateString()),
            tonightPhoto: $photo($today->toDateString(), 'large'),
            dinnerTime: HouseholdSettings::at(HouseholdSettings::dinnerTime(), $today)->format('g:i a'),
            comingUp: $comingUp,
            todayJobs: $jobsOn($today, $prepToday, detailed: true),
            tomorrowJobs: $jobsOn($tomorrow, $prepTomorrow, detailed: false),
            nextShop: $nextShop,
            prepBlockStart: $prepStart,
            prepBlockEnd: $prepEnd,
            stash: $stash
                ->map(fn (FreezerItem $item) => [
                    'name' => $item->name,
                    'portions' => $item->portions_left,
                    'low' => $item->isRunningLow(),
                ])->all(),
        );
    }

    /**
     * The kitchen projects on the next prep block (MM-12), in the plan page's own
     * words (ProjectCard), and the next project coming when there is none.
     *
     * The placements on that date when the plan holding the block has been made
     * (KitchenProjects::placeOn()), done ones included. Before that, what planning
     * it will put there — the same rule (PrepBlockPlacement, ProjectCadence) over
     * the projects as they stand, with the stash read off the board's own stash
     * query — and the shop that will, so the board can say so. Two queries,
     * whatever the household keeps: whether the block's shop is planned is read off
     * the nights the board has already read.
     *
     * @param  EloquentCollection<int, FreezerItem>  $stash  the freezer meals in the vault
     * @return array{0: array<int, array{name: string, status: string, done: bool}>, 1: CarbonImmutable|null, 2: array{name: string, when: string}|null}
     */
    private static function projects(
        CarbonImmutable $today,
        CarbonImmutable $block,
        ShoppingCalendar $calendar,
        EloquentCollection $stash,
        ?bool $blockIsPlanned,
    ): array {
        // The projects and their place on this block, if they have one, in one
        // query: the board polls.
        $projects = KitchenProject::query()
            ->leftJoin('plan_projects', fn ($join) => $join
                ->on('plan_projects.kitchen_project_id', '=', 'kitchen_projects.id')
                ->where('plan_projects.prep_date', $block->toDateString()))
            ->select([
                'kitchen_projects.*',
                'plan_projects.id as placement_id',
                'plan_projects.reason as placement_reason',
                'plan_projects.done_on as placement_done_on',
            ])
            ->orderBy('plan_projects.id')
            ->orderBy('kitchen_projects.name')
            ->get()
            ->keyBy('id');
        $items = $stash->keyBy('id');
        $threshold = HouseholdSettings::lowFreezerStashPortions();
        $cadences = $projects->map(fn (KitchenProject $project) => new ProjectCadence(
            $project->last_done_on,
            $project->every_days,
            // A freezer meal out of the vault is not in $items, so never low.
            stashLow: (bool) $items->get($project->produces_freezer_item_id)?->isRunningLow($threshold),
        ));

        $placed = $projects->filter(fn (KitchenProject $project) => $project->placement_id !== null);
        $unplannedShop = null;

        if ($placed->isNotEmpty()) {
            $cards = $placed->map(fn (KitchenProject $project) => new ProjectCard(
                id: (int) $project->placement_id,
                name: $project->name,
                prepDate: $block,
                reason: ProjectDueReason::from((string) $project->placement_reason),
                doneOn: $project->placement_done_on === null ? null : CalendarDate::parse((string) $project->placement_done_on),
                dueOn: $cadences->get($project->getKey())?->dueOn(),
                freezerItem: $items->get($project->produces_freezer_item_id)?->name,
            ))->values();
        } else {
            $shop = $calendar->windowCovering($block)->shoppingDate;
            $planned = $blockIsPlanned ?? Plan::query()->where('shopping_date', $shop->toDateString())->exists();
            $unplannedShop = $planned ? null : $shop;

            $cards = $planned ? collect() : $cadences
                ->map(fn (ProjectCadence $cadence, int $id) => ($reason = $cadence->reasonBy($block)) === null ? null : new ProjectCard(
                    id: $id,
                    name: $projects->get($id)->name,
                    prepDate: $block,
                    reason: $reason,
                    dueOn: $cadence->dueOn(),
                    freezerItem: $items->get($projects->get($id)->produces_freezer_item_id)?->name,
                ))
                ->filter()
                ->values();
        }

        $next = $cadences
            ->filter(fn (ProjectCadence $cadence) => $cadence->dueOn()?->greaterThan($block))
            ->sortBy(fn (ProjectCadence $cadence) => $cadence->dueOn())
            ->keys()
            ->first();

        return [
            $cards->map(fn (ProjectCard $card) => [
                'name' => $card->name,
                'status' => $card->status(),
                'done' => $card->isDone(),
            ])->values()->all(),
            $cards->isEmpty() ? null : $unplannedShop,
            $next === null ? null : [
                'name' => $projects->get($next)->name,
                'when' => 'due '.NextBlocks::dayWords($cadences->get($next)->dueOn(), $today),
            ],
        ];
    }

    /**
     * A day, said short for a badge or the week strip: "today", "tomorrow", "Wed",
     * and from a week away the date, "Mon 21 Dec", since "Mon" on a Monday evening
     * would read as tonight. The next shop and prep block are at most a week away.
     */
    public static function shortDay(DateTimeInterface $date, DateTimeInterface $today): string
    {
        $days = CalendarDate::daysBetween($today, $date);

        return match (true) {
            $days === 0 => 'today',
            $days === 1 => 'tomorrow',
            $days >= 7 => CalendarDate::of($date)->format('D j M'),
            default => CalendarDate::of($date)->format('D'),
        };
    }

    /**
     * The one calm tile a column shows when nothing is due: [title, state].
     *
     * @param  'today'|'tomorrow'  $day
     * @return array{0: string, 1: string}
     */
    public static function quietDay(string $day): array
    {
        return ["Nothing due {$day}", "Nothing to prep or thaw {$day}, and no shop."];
    }

    // -----------------------------------------------------------------
    // Wording, so the view does none
    // -----------------------------------------------------------------

    /** "Wednesday 14 January". */
    public function dateLine(): string
    {
        return $this->now->format('l j F');
    }

    /** "3:42 pm". */
    public function clock(): string
    {
        return $this->now->format('g:i a');
    }

    /** "Tonight · 6:00 pm", or plain "Tonight" when nobody is cooking. */
    public function tonightHeading(): string
    {
        return $this->tonight === null || $this->tonight->isNightOff
            ? 'Tonight'
            : 'Tonight · '.$this->dinnerTime;
    }

    /**
     * The shop badge: a countdown on the day ("Shop in 19 min", "Shop now"), and
     * before that the day and time ("Shop tomorrow 8 am", "Shop Wed 5:30 pm").
     */
    public function shopBadge(): string
    {
        if (CalendarDate::of($this->nextShop)->equalTo($this->today)) {
            return 'Shop '.Job::countdown($this->now, $this->nextShop);
        }

        return 'Shop '.self::shortDay($this->nextShop, $this->today).' '.self::shortTime($this->nextShop);
    }

    public function isPrepBlockUnderway(): bool
    {
        return $this->prepBlockStart->lessThanOrEqualTo($this->now);
    }

    /** "Prep block now, until 9 pm", "Prep block today 8 pm", "Prep block Mon 8 pm". */
    public function prepBlockBadge(): string
    {
        if ($this->isPrepBlockUnderway()) {
            return 'Prep block now, until '.self::shortTime($this->prepBlockEnd);
        }

        return 'Prep block '.self::shortDay($this->prepBlockStart, $this->today).' '.self::shortTime($this->prepBlockStart);
    }

    /**
     * A time for a badge, as short as it reads: "8 pm", "5:30 pm". The badges share
     * one row with the date and the clock, so every word counts.
     */
    public static function shortTime(DateTimeInterface $moment): string
    {
        return $moment->format('i') === '00' ? $moment->format('g a') : $moment->format('g:i a');
    }

    /** "Freezer 9 · 1 low": the portions in the stash and how many meals are running low. */
    public function freezerBadge(): string
    {
        if ($this->stashIsEmpty()) {
            return 'Freezer empty';
        }

        $low = $this->lowCount();

        return 'Freezer '.$this->stashPortions().($low === 0 ? '' : ' · '.$low.' low');
    }

    /** How many freezer meals are running low (the low-stash warning in Settings). */
    public function lowCount(): int
    {
        return count(array_filter(array_column($this->stash, 'low')));
    }

    public function stashPortions(): int
    {
        return array_sum(array_column($this->stash, 'portions'));
    }

    /** Nothing in the stash at all: no meals kept, or none of them with a portion. */
    public function stashIsEmpty(): bool
    {
        return $this->stashPortions() === 0;
    }
}
