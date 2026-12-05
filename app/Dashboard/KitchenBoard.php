<?php

namespace App\Dashboard;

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
use Illuminate\Support\Carbon;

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
 * projects and one for the stash. It does not grow with the vault, the history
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
     * @param  array<int, array{name: string, when: string}>  $projectsDue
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
        public readonly array $projectsDue,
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

        [$projectsDue, $nextProject] = self::projects($today);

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
            projectsDue: $projectsDue,
            nextProject: $nextProject,
            stash: FreezerItem::query()->inTheVault()->orderBy('name')->get()
                ->map(fn (FreezerItem $item) => [
                    'name' => $item->name,
                    'portions' => $item->portions_left,
                    'low' => $item->isRunningLow(),
                ])->all(),
        );
    }

    /**
     * The projects that are due, oldest first, and the next one coming up when
     * none is. Read-only: marking one done and fitting it into a prep block is
     * MM-12's.
     *
     * @return array{0: array<int, array{name: string, when: string}>, 1: array{name: string, when: string}|null}
     */
    private static function projects(CarbonImmutable $today): array
    {
        $due = [];
        $upcoming = [];

        foreach (KitchenProject::query()->orderBy('name')->get() as $project) {
            $on = CalendarDate::of($project->dueOn(Carbon::parse($today->toDateString())));

            if ($on->greaterThan($today)) {
                $upcoming[] = ['on' => $on, 'name' => $project->name, 'when' => 'due '.NextBlocks::dayWords($on, $today)];

                continue;
            }

            $due[] = ['on' => $on, 'name' => $project->name, 'when' => match (true) {
                $project->last_done_on === null => 'never done',
                $on->equalTo($today) => 'due today',
                default => 'due since '.$on->format('D j M'),
            }];
        }

        $byDate = fn (array $a, array $b) => $a['on'] <=> $b['on'];
        usort($due, $byDate);
        usort($upcoming, $byDate);

        $strip = fn (array $row) => ['name' => $row['name'], 'when' => $row['when']];

        return [array_map($strip, $due), $upcoming === [] ? null : $strip($upcoming[0])];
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
