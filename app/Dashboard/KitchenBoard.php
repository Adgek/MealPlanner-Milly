<?php

namespace App\Dashboard;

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
use App\Planning\ShoppingCalendar;
use App\Planning\ShoppingWindow;
use App\Reminders\AheadOfDinner;
use App\Reminders\DueAhead;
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
 *     PrepReminders reads off the same nights.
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

    /**
     * @param  array<int, array{kind: 'night', date: string, card: ?NightCard}|array{kind: 'shop', label: string}>  $comingUp
     * @param  array<int, DueAhead>  $prepToday
     * @param  array<int, DueAhead>  $prepTomorrow
     * @param  array<int, array{name: string, status: string, done: bool}>  $prepProjects
     * @param  array{name: string, when: string}|null  $nextProject
     * @param  array<int, array{name: string, portions: int, low: bool}>  $stash
     */
    public function __construct(
        /** Now, on the kitchen clock. */
        public readonly CarbonImmutable $now,
        /** The kitchen's date: the night "tonight" is. */
        public readonly CarbonImmutable $today,
        /** Tonight's card, or null when nothing is planned for tonight. */
        public readonly ?NightCard $tonight,
        /** Is tonight the last night the shop before it bought for? */
        public readonly bool $tonightEndsAWindow,
        /** The nights after tonight, with a "shop" row where a new window starts. */
        public readonly array $comingUp,
        public readonly array $prepToday,
        public readonly array $prepTomorrow,
        public readonly CarbonImmutable $nextShop,
        public readonly ShoppingWindow $nextShopWindow,
        /** The nights the next shop's plan holds (NightRuns), or null when it has no plan yet. */
        public readonly ?string $nextShopPlanned,
        public readonly CarbonImmutable $prepBlockStart,
        public readonly CarbonImmutable $prepBlockEnd,
        /** The kitchen projects on the next prep block (MM-12). */
        public readonly array $prepProjects,
        /**
         * The shop that buys for the next prep block, when it has no plan yet: then
         * $prepProjects is what planning it will put there, not what is there.
         */
        public readonly ?CarbonImmutable $prepBlockUnplannedShop,
        public readonly ?array $nextProject,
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

        // The raw-split notes (MM-11) need each night's whole window, so they are
        // read for the plans these nights belong to, in a fixed number of queries.
        $splitNotes = (new MealPlanner)->splitNotesFor($nights);

        $card = function (string $date) use ($nights, $rules, $splitNotes): ?NightCard {
            $night = $nights->get($date);

            return $night === null ? null : NightCardBuilder::for(
                $night,
                Pick::fromPlanNight($night, $rules)->withSplitNote($splitNotes[$date] ?? null),
            );
        };

        // The nights after tonight, marking where one shop's nights end and the
        // next one's begin.
        $window = $calendar->windowCovering($today);
        $comingUp = [];

        for ($date = $tomorrow; $date->lessThanOrEqualTo($lastShown); $date = $date->addDay()) {
            if (! $window->covers($date)) {
                $window = $calendar->windowCovering($date);
                $shop = $blocks->shopOn($window->shoppingDate);
                $comingUp[] = [
                    'kind' => 'shop',
                    // "Shopping today, 5:30 pm": the nights under it are what that shop buys.
                    'label' => 'Shopping '.self::lowerDay(NextBlocks::dayWords($window->shoppingDate, $today))
                        .($shop === null ? '' : ', '.$shop->format('g:i a')),
                ];
            }

            $comingUp[] = [
                'kind' => 'night',
                'date' => NextBlocks::dayWords($date, $today),
                'card' => $card($date->toDateString()),
            ];
        }

        $tasks = PrepReminders::tasksFrom($nights);

        $nextShop = $blocks->nextShop($now);
        $nextShopWindow = $calendar->windowFor($nextShop);
        $nextPlan = Plan::query()
            ->with(['nights' => fn ($query) => $query->select(['id', 'plan_id', 'date'])])
            ->firstWhere('shopping_date', $nextShopWindow->shoppingDate->toDateString());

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

        return new self(
            now: $now,
            today: $today,
            tonight: $card($today->toDateString()),
            tonightEndsAWindow: $calendar->windowCovering($today)->lastNight->equalTo($today),
            comingUp: $comingUp,
            prepToday: $ahead->dueOn($tasks, $today),
            prepTomorrow: $ahead->dueOn($tasks, $tomorrow),
            nextShop: $nextShop,
            nextShopWindow: $nextShopWindow,
            nextShopPlanned: $nextPlan === null || $nextPlan->nights->isEmpty()
                ? null
                : NightRuns::label($nextPlan->nights->pluck('date')),
            prepBlockStart: $prepStart,
            prepBlockEnd: $prepEnd,
            prepProjects: $prepProjects,
            prepBlockUnplannedShop: $unplannedShop,
            nextProject: $nextProject,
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

    private static function lowerDay(string $day): string
    {
        return in_array($day, ['Today', 'Tomorrow'], true) ? strtolower($day) : $day;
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

    /** "Today, 5:30 pm" or "Wed 14 Jan, 5:30 pm". */
    public function nextShopLabel(): string
    {
        return NextBlocks::dayWords($this->nextShop, $this->today).', '.$this->nextShop->format('g:i a');
    }

    /** What the next shop buys for: "Thu 15 Jan to Sun 18 Jan". */
    public function nextShopNights(): string
    {
        return $this->nextShopWindow->label();
    }

    public function isPrepBlockUnderway(): bool
    {
        return $this->prepBlockStart->lessThanOrEqualTo($this->now);
    }

    /** "Now, until 9:00 pm" or "Mon 19 Jan, 8:00–9:00 pm". */
    public function prepBlockLabel(): string
    {
        if ($this->isPrepBlockUnderway()) {
            return 'Now, until '.$this->prepBlockEnd->format('g:i a');
        }

        return NextBlocks::dayWords($this->prepBlockStart, $this->today).', '
            .$this->prepBlockStart->format('g:i').'–'.$this->prepBlockEnd->format('g:i a');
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

    /** Has anything at all been planned, tonight or in the week shown? */
    public function hasAnyPlan(): bool
    {
        if ($this->tonight !== null) {
            return true;
        }

        foreach ($this->comingUp as $row) {
            if ($row['kind'] === 'night' && $row['card'] !== null) {
                return true;
            }
        }

        return false;
    }
}
