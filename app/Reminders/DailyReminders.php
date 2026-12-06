<?php

namespace App\Reminders;

use App\Enums\ReminderKind;
use App\Kitchen\KitchenProjects;
use App\Kitchen\ProjectCard;
use App\Kitchen\StashLine;
use App\Models\Plan;
use App\Models\PlanNight;
use App\Models\PlanProject;
use App\Planning\MealPlanner;
use App\Planning\Pick;
use App\Planning\PlanningRules;
use App\Planning\ShoppingCalendar;
use App\Review\NightCard;
use App\Review\NightCardBuilder;
use App\Slack\PlanPost;
use App\Slack\PlanPostMessage;
use App\Slack\SlackBot;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * The Slack reminders, read out of the database (MM-13): which are due, and what
 * each one says. ReminderTiming decides when; ReminderMessage words them; this
 * reads what they are about, through the doors the pages already use:
 *
 *   - **tonight's dinner** is NightCardBuilder's card over `Pick::fromPlanNight()`
 *     with MealPlanner's raw-split notes, as on `/dashboard` (MM-14, MM-11);
 *   - **the prep** is `PrepReminders::fromSettings()->dueOn($today, $tomorrow)`, the
 *     dashboard's rule (MM-14), cut to the starts this reminder covers;
 *   - **the shop's projects** are `KitchenProjects::onPlan()`, `/plan`'s (MM-12);
 *   - **the prep block** is its `plan_projects` rows as ProjectCards, and the stash
 *     is `KitchenProjects::stash()`, `/plan`'s (MM-12).
 *
 * **Read only.** Nothing here plans, claims or writes, so the seven-day preview
 * (`milly:reminders`) can call exactly what the sender calls. A reminder for a night
 * with no plan says so; it does not make one (MM-9's post makes the plans).
 */
final class DailyReminders
{
    /** How many days `milly:reminders` lists: today and the six after it. */
    public const PREVIEW_DAYS = 7;

    public function __construct(
        private readonly ReminderTiming $timing,
        private readonly ?MealPlanner $planner = null,
    ) {}

    public static function fromSettings(?MealPlanner $planner = null): self
    {
        return new self(ReminderTiming::fromSettings(), $planner);
    }

    public function timing(): ReminderTiming
    {
        return $this->timing;
    }

    /**
     * The reminders due at this moment, composed, in the order they go out.
     * Skipped ones are included, so a caller can say why nothing went.
     *
     * @return array<int, Reminder>
     */
    public function dueAt(DateTimeInterface $now): array
    {
        return array_map(fn (ReminderSlot $slot) => $this->compose($slot), $this->timing->due($now));
    }

    /**
     * Every reminder of one kitchen day, composed.
     *
     * @return array<int, Reminder>
     */
    public function on(DateTimeInterface $day): array
    {
        return array_map(fn (ReminderSlot $slot) => $this->compose($slot), $this->timing->slotsOn($day));
    }

    /**
     * Today's reminders and the next six days', composed: the preview.
     *
     * @return array<int, Reminder>
     */
    public function week(DateTimeInterface $now): array
    {
        $today = $this->timing->today($now);
        $week = [];

        for ($offset = 0; $offset < self::PREVIEW_DAYS; $offset++) {
            array_push($week, ...$this->on($today->addDays($offset)));
        }

        return $week;
    }

    /**
     * One reminder of a kind on a day, composed, or null when the day has none of
     * that kind (no shop that day, not the prep block's day).
     */
    public function one(ReminderKind $kind, DateTimeInterface $day): ?Reminder
    {
        $slot = $this->timing->slot($kind, $day);

        return $slot === null ? null : $this->compose($slot);
    }

    public function compose(ReminderSlot $slot): Reminder
    {
        $reminder = match ($slot->kind) {
            ReminderKind::Dinner => new Reminder($slot, ReminderMessage::dinner($slot->day, $this->tonight($slot->day), $this->planUrl())),
            ReminderKind::Prep => $this->prep($slot),
            ReminderKind::Shop => new Reminder($slot, $this->shop($slot)),
            ReminderKind::PrepBlock => new Reminder($slot, $this->prepBlock($slot)),
        };

        if ($reminder->text === null) {
            return $reminder;
        }

        // A guard, not a feature: a reminder is a few lines. Measured as sent, the way
        // MM-9's post is, so the preview shows the cut a send would make.
        return new Reminder($slot, PlanPostMessage::fit(
            $reminder->text,
            $this->planUrl(),
            SlackBot::TEXT_LIMIT,
            fn (string $part): int => mb_strlen(SlackBot::prepare($part)),
        ));
    }

    /**
     * The night's card, as `/dashboard` builds it, or null when nothing is planned.
     */
    private function tonight(CarbonImmutable $day): ?NightCard
    {
        $night = PlanNight::query()
            ->where('date', $day->toDateString())
            ->with(['recipe', 'freezerItem'])
            ->first();

        if ($night === null) {
            return null;
        }

        $notes = $this->planner()->splitNotesFor([$night]);

        return NightCardBuilder::for(
            $night,
            Pick::fromPlanNight($night, PlanningRules::fromSettings())->withSplitNote($notes[$day->toDateString()] ?? null),
        );
    }

    private function prep(ReminderSlot $slot): Reminder
    {
        [$from, $until] = $this->timing->prepCovers($slot->day);
        $tomorrow = $slot->day->addDay();
        $byDay = PrepReminders::fromSettings()->dueOn($slot->day, $tomorrow);

        $items = array_values(array_filter(
            [...$byDay[$slot->day->toDateString()], ...$byDay[$tomorrow->toDateString()]],
            fn (DueAhead $item) => $item->startBy->greaterThanOrEqualTo($from) && $item->startBy->lessThan($until),
        ));

        $text = ReminderMessage::prep($slot->day, $items);

        return $text === null
            ? Reminder::skipped($slot, sprintf(
                'nothing to start between %s and %s',
                $from->format('g:i a D j M'),
                $until->format('g:i a D j M'),
            ))
            : new Reminder($slot, $text);
    }

    private function shop(ReminderSlot $slot): string
    {
        $plan = Plan::query()
            ->with(['nights' => fn ($query) => $query->select(['id', 'plan_id', 'date'])])
            ->firstWhere('shopping_date', $slot->day->toDateString());

        return ReminderMessage::shop(
            $slot->from,
            $plan?->nights->pluck('date')->all(),
            $plan === null ? [] : $this->kitchen()->onPlan($plan)->all(),
            $this->planUrl(),
        );
    }

    private function prepBlock(ReminderSlot $slot): string
    {
        $projects = PlanProject::query()
            ->where('prep_date', $slot->day->toDateString())
            ->with([
                'plan',
                'project' => fn ($query) => $query->withCount('ingredients'),
                'project.producesFreezerItem',
            ])
            ->orderBy('id')
            ->get()
            ->map(fn (PlanProject $row) => ProjectCard::of($row))
            ->all();

        $unplannedShop = null;

        if ($projects === []) {
            $shop = ShoppingCalendar::fromSettings()->windowCovering($slot->day)->shoppingDate;
            $unplannedShop = Plan::query()->where('shopping_date', $shop->toDateString())->exists() ? null : $shop;
        }

        return ReminderMessage::prepBlock(
            $slot->from,
            $slot->until,
            $projects,
            $unplannedShop,
            array_values(array_filter($this->kitchen()->stash(), fn (StashLine $line) => $line->low)),
            $this->planUrl(),
        );
    }

    /**
     * The plan page's address, from APP_URL: MM-9's, so every post links the same way.
     */
    public function planUrl(): string
    {
        return (new PlanPost)->planUrl();
    }

    private function kitchen(): KitchenProjects
    {
        return $this->planner()->kitchen();
    }

    private function planner(): MealPlanner
    {
        return $this->planner ?? new MealPlanner;
    }
}
