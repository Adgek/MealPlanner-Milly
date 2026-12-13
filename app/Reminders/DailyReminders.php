<?php

namespace App\Reminders;

use App\Enums\ReminderKind;
use App\Kitchen\KitchenProjects;
use App\Kitchen\ProjectCard;
use App\Kitchen\StashLine;
use App\Models\Plan;
use App\Models\PlanNight;
use App\Models\PlanProject;
use App\Models\ReminderPost;
use App\Planning\CalendarDate;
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
     * The reminders due at this moment, composed as they would be sent now, in the
     * order they go out. Skipped ones are included, so a caller can say why nothing went.
     *
     * @return array<int, Reminder>
     */
    public function dueAt(DateTimeInterface $now): array
    {
        return array_map(fn (ReminderSlot $slot) => $this->compose($slot, $now), $this->timing->due($now));
    }

    /**
     * Today's reminders and the next six days', each composed as it would be sent at
     * its own time (or now, when that has passed): the preview.
     *
     * The prep reminders are chained the way sending them would chain them: each starts
     * where the one before it stopped — the last one sent, or the one before it in this
     * week that would be sent — so the preview lists each start once, where the sender
     * will (MM-13 review, B1). Nothing is written.
     *
     * @return array<int, Reminder>
     */
    public function week(DateTimeInterface $now): array
    {
        $now = CarbonImmutable::instance($now);
        $today = $this->timing->today($now);
        $covered = ReminderPost::lastPrepCoverBefore($today);
        $week = [];

        for ($offset = 0; $offset < self::PREVIEW_DAYS; $offset++) {
            foreach ($this->timing->slotsOn($today->addDays($offset)) as $slot) {
                $at = $slot->from->greaterThan($now) ? $slot->from : $now;

                if ($slot->kind !== ReminderKind::Prep) {
                    $week[] = $this->composeWith($slot, $at, null);

                    continue;
                }

                $reminder = $this->composeWith($slot, $at, $covered);
                $record = ReminderPost::for(ReminderKind::Prep, $slot->day);
                $week[] = $reminder;

                if ($record?->claimed_at !== null && $record->covers_until !== null) {
                    $covered = $record->covers_until;
                } elseif (! $reminder->isSkipped()) {
                    $covered = $reminder->coversUntil;
                }
            }
        }

        return $week;
    }

    /**
     * One reminder of a kind on a day, composed as it would be sent now, or null when
     * the day has none of that kind (no shop that day, not the prep block's day).
     */
    public function one(ReminderKind $kind, DateTimeInterface $day, ?DateTimeInterface $at = null): ?Reminder
    {
        $slot = $this->timing->slot($kind, $day);

        return $slot === null ? null : $this->compose($slot, $at ?? CarbonImmutable::now());
    }

    /**
     * A reminder as it would be sent at $at. A prep reminder starts where the last one
     * sent before its day stopped (`reminder_posts.covers_until`).
     */
    public function compose(ReminderSlot $slot, DateTimeInterface $at): Reminder
    {
        return $this->composeWith(
            $slot,
            $at,
            $slot->kind === ReminderKind::Prep ? ReminderPost::lastPrepCoverBefore($slot->day) : null,
        );
    }

    private function composeWith(ReminderSlot $slot, DateTimeInterface $at, ?CarbonImmutable $lastCoveredUntil): Reminder
    {
        $at = CarbonImmutable::instance($at);

        $reminder = match ($slot->kind) {
            ReminderKind::Dinner => new Reminder($slot, ReminderMessage::dinner($slot->day, $this->tonight($slot->day), $this->planUrl())),
            ReminderKind::Prep => $this->prep($slot, $at, $lastCoveredUntil),
            ReminderKind::Shop => new Reminder($slot, $this->shop($slot, $at)),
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
        ), coversUntil: $reminder->coversUntil);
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

    /**
     * Every start from where the last prep reminder stopped until the prep time
     * tomorrow (ReminderTiming::prepCovers()), for a dinner still to come when it is
     * sent. A start for a dinner already eaten is no use, however long the machine was
     * off; one for a dinner still ahead is listed even when it is late, and says so.
     */
    private function prep(ReminderSlot $slot, CarbonImmutable $at, ?CarbonImmutable $lastCoveredUntil): Reminder
    {
        [$from, $until] = $this->timing->prepCovers($slot->day, $lastCoveredUntil);

        if (! $from->lessThan($until)) {
            return Reminder::skipped($slot, sprintf(
                'the last prep reminder sent already covered everything until %s',
                $until->format('g:i a D j M'),
            ));
        }

        $rule = new AheadOfDinner($this->timing->dinnerTime, $this->timing->timeZone);
        $days = [];

        for ($date = CalendarDate::of($from); $date->lessThanOrEqualTo(CalendarDate::of($until)); $date = $date->addDay()) {
            $days[] = $date;
        }

        $items = array_values(array_filter(
            array_merge(...array_values((new PrepReminders($rule, $this->planner()))->dueOn(...$days))),
            fn (DueAhead $item) => $item->startBy->greaterThanOrEqualTo($from)
                && $item->startBy->lessThan($until)
                && $rule->dinnerOn($item->task->night)->greaterThan($at),
        ));

        $text = ReminderMessage::prep($slot->day, $items, $at);

        return $text === null
            ? Reminder::skipped($slot, sprintf(
                'nothing to start between %s and %s',
                $from->format('g:i a D j M'),
                $until->format('g:i a D j M'),
            ))
            : new Reminder($slot, $text, coversUntil: $until);
    }

    private function shop(ReminderSlot $slot, CarbonImmutable $at): string
    {
        $plan = Plan::query()
            ->with(['nights' => fn ($query) => $query->select(['id', 'plan_id', 'date'])])
            ->firstWhere('shopping_date', $slot->day->toDateString());

        return ReminderMessage::shop(
            $slot->from,
            $plan?->nights->pluck('date')->all(),
            $plan === null ? [] : $this->kitchen()->onPlan($plan)->all(),
            $this->planUrl(),
            $at,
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
