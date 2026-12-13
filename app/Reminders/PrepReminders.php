<?php

namespace App\Reminders;

use App\Enums\NightSelection;
use App\Models\PlanNight;
use App\Planning\CalendarDate;
use App\Planning\MealPlanner;
use App\Planning\RawSplit;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * The prep and thaw reminders the plan asks for, read out of the database
 * (MM-14), with AheadOfDinner deciding which day each one is due.
 *
 * This is the door MM-13's Slack reminders should use:
 *
 *     PrepReminders::fromSettings()->dueOn($today, $tomorrow)
 *
 * which reads the planned nights once and returns what has to be started on each
 * day asked for. The dashboard reads its nights in one query of its own, so it
 * calls tasksFrom() on them and the rule directly.
 *
 * Only nights with a dinner have anything to start: a recipe brings its prep
 * steps (`recipe_prep_steps.lead_time_hours`), a freezer meal its thaw
 * (`freezer_items.thaw_lead_time_hours`). A night off and a night nothing fitted
 * bring nothing. A retired dinner kept on a locked night is still dinner, so it
 * still brings its prep.
 *
 * **The frozen half of a raw split is thawed the evening before** (MM-27). MM-11's
 * note on the second night says "Thaw it the night before"; halvesToThaw() makes
 * that a task like a freezer meal's thaw, so the tablet's "Prep tomorrow" and the
 * Slack prep reminder say it while there is still time. The splits are read from
 * the nights' whole windows, as the notes are (MealPlanner::splitsAcross()).
 */
final class PrepReminders
{
    private readonly MealPlanner $planner;

    public function __construct(private readonly AheadOfDinner $rule, ?MealPlanner $planner = null)
    {
        $this->planner = $planner ?? new MealPlanner;
    }

    public static function fromSettings(): self
    {
        return new self(AheadOfDinner::fromSettings());
    }

    /**
     * What has to be started on each of the days asked for, keyed by date
     * ("2026-01-13"), in the order the days were given.
     *
     * Three queries however many nights, recipes and steps there are: the nights,
     * their recipes with their steps, and their freezer meals; then one to ask
     * whether any of those dinners has a bulk pack, and four more only when one
     * does, for the raw splits (MealPlanner::splitsAcross()).
     *
     * @return array<string, array<int, DueAhead>>
     */
    public function dueOn(DateTimeInterface ...$days): array
    {
        if ($days === []) {
            return [];
        }

        $dates = array_map(fn (DateTimeInterface $day) => CalendarDate::of($day), $days);
        $first = min($dates);
        $last = max($dates);

        $nights = self::nights($first, $this->rule->lastNightToRead($last))->get();
        $tasks = self::tasksFrom($nights, $this->planner->splitsAcross($nights));

        $due = [];

        foreach ($dates as $date) {
            $due[$date->toDateString()] = $this->rule->dueOn($tasks, $date);
        }

        return $due;
    }

    /**
     * The planned nights from one date through another, with what a reminder
     * needs already loaded. `plan_nights.date` holds one row per night across
     * every plan (MM-6), so a date range is one dinner per night.
     *
     * @return Builder<PlanNight>
     */
    public static function nights(DateTimeInterface $from, DateTimeInterface $through): Builder
    {
        return PlanNight::query()
            ->whereBetween('date', [CalendarDate::of($from)->toDateString(), CalendarDate::of($through)->toDateString()])
            ->with(['recipe.prepSteps', 'freezerItem'])
            ->orderBy('date');
    }

    /**
     * Everything the nights ask to be started ahead, in night order and each
     * recipe's own step order, then the frozen halves of their windows' raw splits.
     * Expects `recipe.prepSteps` and `freezerItem` loaded, as nights() loads them.
     *
     * @param  iterable<PlanNight>  $nights
     * @param  array<int, RawSplit>  $splits  the raw splits of the nights' windows
     * @return array<int, AheadTask>
     */
    public static function tasksFrom(iterable $nights, array $splits = []): array
    {
        $tasks = [];

        foreach ($nights as $night) {
            if ($night->selection === NightSelection::Recipe && $night->recipe !== null) {
                foreach ($night->recipe->prepSteps as $step) {
                    $tasks[] = AheadTask::prepStep($night->date, $night->recipe->name, $step->description, $step->lead_time_hours);
                }
            }

            if ($night->selection === NightSelection::FreezerItem && $night->freezerItem !== null) {
                $tasks[] = AheadTask::thaw($night->date, $night->freezerItem->name, $night->freezerItem->thaw_lead_time_hours);
            }
        }

        return [...$tasks, ...self::halvesToThaw($splits)];
    }

    /**
     * A thaw for every half of a raw split that has to be frozen (MM-27): the second
     * half when the raw one would not keep to its night, and both when the pack was
     * frozen on the shopping day. Each is due by dinner time the evening before,
     * RawSplit::FROZEN_HALF_THAW_HOURS ahead, which is what the note promises.
     *
     * @param  array<int, RawSplit>  $splits
     * @return array<int, AheadTask>
     */
    public static function halvesToThaw(array $splits): array
    {
        $tasks = [];

        foreach ($splits as $split) {
            foreach ($split->halvesToThaw() as $half) {
                $tasks[] = AheadTask::thawHalf($half->date, $half->recipe->name, $split->pack->name, RawSplit::FROZEN_HALF_THAW_HOURS);
            }
        }

        return $tasks;
    }
}
