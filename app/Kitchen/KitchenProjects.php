<?php

namespace App\Kitchen;

use App\Grocery\GroceryBasket;
use App\Grocery\IngredientNeed;
use App\Models\FreezerItem;
use App\Models\Ingredient;
use App\Models\KitchenProject;
use App\Models\Plan;
use App\Models\PlanProject;
use App\Planning\CalendarDate;
use App\Planning\ShoppingWindow;
use App\Settings\HouseholdSettings;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Kitchen projects on the prep block and the freezer stash, as the rest of the app
 * uses them (MM-12).
 *
 * The rules are plain classes with unit tests — ProjectCadence (when a project is
 * due), PrepBlockPlacement (which block, which window), StashLevel (the low-stash
 * threshold and the restock) — and this is the one door that touches the database:
 *
 *   placeOn()      put the due projects on a plan's prep block (MealPlanner calls it
 *                  inside planWindow()'s transaction)
 *   markDone()     the "done" button: record the date, top the stash up, once
 *   needsFor()     the ingredients of a plan's projects, for the grocery list
 *   onPlan()       a plan's projects as the page shows them
 *   stash()        the freezer stash as the page shows it
 *
 * **A placement is stored** (`plan_projects`), not worked out on read: the plan is
 * the record of what was set for a window, as a night's cook and time are copied
 * when it is planned (MM-3). Derived on read, a project would leave the list the
 * moment it was marked done — its `last_done_on` moves — and the household would be
 * warned the list had changed after the shop for a batch of soup they had just made.
 * See docs/decisions.md, "What MM-12 added".
 */
class KitchenProjects
{
    public function __construct(
        private readonly ?PrepBlockPlacement $placement = null,
    ) {}

    public function placement(): PrepBlockPlacement
    {
        return $this->placement ?? PrepBlockPlacement::fromSettings();
    }

    // -----------------------------------------------------------------
    // Placing
    // -----------------------------------------------------------------

    /**
     * Put the projects that are due by this plan's prep block on it, and take off
     * the ones that are not any more. Returns the other plans that gave a project
     * up, whose grocery lists then need making again.
     *
     * The decisions are BlockPlacements' (plain values, unit-tested): what is read
     * here is handed to it, and what it decides is written. Four reads, whatever
     * the household keeps: this plan's rows, the other plans' unfinished rows from
     * today on, the projects with their freezer meals.
     *
     * "Due" is ProjectCadence's, read after the window's dinners have spent their
     * portions, so a plan that takes the soup down to the warning level puts the
     * soup on its own prep block.
     *
     * @return array<int, Plan>
     */
    public function placeOn(Plan $plan, ?ShoppingWindow $window = null): array
    {
        $today = CalendarDate::today(HouseholdSettings::timeZone());
        $block = $this->placement()->prepDateIn($window ?? $plan->window());
        $ours = $plan->projects()->get()->keyBy('kitchen_project_id');

        $elsewhere = PlanProject::query()
            ->where('plan_id', '!=', $plan->getKey())
            ->whereNull('done_on')
            ->where('prep_date', '>=', $today->toDateString())
            ->get();
        $onTheBlock = $block === null
            ? collect()
            : $elsewhere->filter(fn (PlanProject $row) => $row->prep_date->equalTo($block));

        $threshold = HouseholdSettings::lowFreezerStashPortions();
        $projects = KitchenProject::query()->with('producesFreezerItem')->orderBy('name')->get()->keyBy('id');

        $changes = BlockPlacements::decide(
            block: $block,
            today: $today,
            planHasPassed: $plan->hasPassed(),
            projects: $projects->map(fn (KitchenProject $project) => $this->cadenceOf($project, $threshold))->all(),
            ours: $ours->map(fn (PlanProject $row) => ['done' => $row->isDone(), 'prepDate' => $row->prep_date])->all(),
            waitingElsewhere: $elsewhere->pluck('kitchen_project_id')->unique()->values()->all(),
            othersOnTheBlock: $onTheBlock->pluck('kitchen_project_id')->unique()->values()->all(),
        );

        $gaveUp = [];

        if ($changes->takeTheBlock) {
            $onTheBlock->each(fn (PlanProject $row) => $row->delete());
            $gaveUp = Plan::query()->whereKey($onTheBlock->pluck('plan_id')->unique()->all())->get()->all();
        }

        foreach ($changes->remove as $projectId) {
            $ours->get($projectId)?->delete();
        }

        foreach ($changes->refresh as $projectId => $reason) {
            $ours->get($projectId)?->update(['prep_date' => $block?->toDateString(), 'reason' => $reason]);
        }

        foreach ($changes->add as $projectId => $reason) {
            $plan->projects()->create([
                'kitchen_project_id' => $projectId,
                'prep_date' => $block?->toDateString(),
                'reason' => $reason,
            ]);
        }

        return $gaveUp;
    }

    /**
     * A project as the scheduling rule sees it. The stash it restocks is low by
     * StashLevel's rule, with the threshold read once by the caller.
     */
    public function cadenceOf(KitchenProject $project, int $threshold): ProjectCadence
    {
        $item = $project->producesFreezerItem;

        return new ProjectCadence(
            lastDoneOn: $project->last_done_on,
            everyDays: $project->every_days,
            stashLow: $item !== null && $item->isRunningLow($threshold),
        );
    }

    // -----------------------------------------------------------------
    // Done
    // -----------------------------------------------------------------

    /**
     * The "done" button: record the day the batch belongs to on the placement and
     * the project, and put what it made in the freezer — all of it or none of it.
     *
     * **The day is DoneDay's**: the prep block's day when it is tapped on the block
     * or after it (so a tap the morning after does not push the next block back a
     * week), the day it was made when that is before the block, and refused before
     * the shop that buys for the block or once its window is over.
     *
     * **Two phones tapping at once add the portions once.** Everything is decided
     * on rows read under a lock inside the transaction, never on the model the page
     * handed in: the project first (to read, under its lock, which freezer meal it
     * fills), then that freezer meal (the order the planner takes it in before it
     * writes a placement, so the two cannot deadlock), then the placement. The
     * second tap waits for the first, reads `done_on` already set, and is refused
     * with a sentence (ProjectException). A refusal is decided inside the
     * transaction and thrown after it, so nothing it read is undone with it.
     *
     * The portions go on the count even for a retired freezer meal: they are in
     * the freezer, and the count is what is there (MM-15). The count stops at
     * StashLevel::MOST_PORTIONS, where the stash form stops.
     *
     * A placement removed meanwhile (its project deleted on the other phone) is a
     * ModelNotFoundException, which the page turns into a sentence too.
     */
    public function markDone(PlanProject|int $placement): ProjectDone
    {
        $id = $placement instanceof PlanProject ? $placement->getKey() : $placement;
        $today = CalendarDate::today(HouseholdSettings::timeZone());

        $outcome = DB::transaction(function () use ($id, $today): ProjectDone|ProjectException {
            // Which project: a placement never changes project, so this needs no lock.
            $projectId = PlanProject::query()->whereKey($id)->value('kitchen_project_id')
                ?? throw (new ModelNotFoundException)->setModel(PlanProject::class, [$id]);

            $project = KitchenProject::query()->lockForUpdate()->findOrFail($projectId);
            $item = $project->produces_freezer_item_id === null
                ? null
                : FreezerItem::query()->lockForUpdate()->find($project->produces_freezer_item_id);
            $row = PlanProject::query()->with('plan')->lockForUpdate()->findOrFail($id);

            if ($row->isDone()) {
                return ProjectException::alreadyDone(
                    $project->name,
                    $row->done_on,
                    fillsTheFreezer: $item !== null && (int) $project->produces_portions > 0,
                );
            }

            try {
                $day = DoneDay::for(
                    project: $project->name,
                    today: $today,
                    prepDate: $row->prep_date,
                    shoppingDate: $row->plan->shopping_date,
                    lastNight: $row->plan->last_night,
                );
            } catch (ProjectException $refused) {
                return $refused;
            }

            $row->update(['done_on' => $day->toDateString()]);
            $project->update(['last_done_on' => $day->toDateString()]);

            $makes = (int) $project->produces_portions;
            $done = [
                'project' => $project->name,
                'doneOn' => $day,
                'prepDate' => $row->prep_date,
                'nextDue' => $day->addDays($project->every_days),
            ];

            if ($item === null || $makes < 1) {
                return new ProjectDone(...$done);
            }

            $was = $item->portions_left;
            $now = StashLevel::restocked($was, $makes);
            $item->update(['portions_left' => $now]);

            return new ProjectDone(
                ...$done,
                freezerItem: $item->name,
                portionsAdded: $now - $was,
                portionsNow: $now,
                capped: $now - $was < $makes,
                retired: $item->isRetired(),
            );
        });

        if ($outcome instanceof ProjectException) {
            throw $outcome;
        }

        return $outcome;
    }

    // -----------------------------------------------------------------
    // Reading
    // -----------------------------------------------------------------

    /**
     * What a plan's projects ask the shop for, each need labelled with the block
     * it is for ("Mon prep: Big batch minestrone"). Done or not: either way the
     * ingredients were bought for it. Two queries, however many projects.
     *
     * @return array<int, IngredientNeed>
     */
    public function needsFor(Plan $plan): array
    {
        $rows = PlanProject::query()
            ->where('plan_id', $plan->getKey())
            ->with('project:id,name')
            ->orderBy('prep_date')
            ->orderBy('id')
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $ingredients = Ingredient::query()
            ->where('ingredientable_type', (new KitchenProject)->getMorphClass())
            ->whereIn('ingredientable_id', $rows->pluck('kitchen_project_id'))
            ->orderBy('id')
            ->get()
            ->groupBy('ingredientable_id');

        $needs = [];

        foreach ($rows as $row) {
            $label = GroceryBasket::projectLabel($row->project->name, $row->prep_date);

            foreach ($ingredients->get($row->kitchen_project_id, collect()) as $ingredient) {
                $needs[] = IngredientNeed::fromIngredient($ingredient, $label);
            }
        }

        return $needs;
    }

    /**
     * A plan's projects as the page shows them, in block order.
     *
     * @return Collection<int, ProjectCard>
     */
    public function onPlan(Plan $plan): Collection
    {
        // Three queries however many projects: the placements, their projects
        // (with how many ingredients each has) and the freezer meals they make.
        // The plan is the one asked about, so it costs no query.
        return PlanProject::query()
            ->where('plan_id', $plan->getKey())
            ->with([
                'project' => fn ($query) => $query->withCount('ingredients'),
                'project.producesFreezerItem',
            ])
            ->orderBy('prep_date')
            ->orderBy('id')
            ->get()
            ->each(fn (PlanProject $row) => $row->setRelation('plan', $plan))
            ->map(fn (PlanProject $row) => ProjectCard::of($row));
    }

    /**
     * The freezer stash as the page shows it: every meal in the vault, its count,
     * whether it is low, and the projects that restock it. Two queries.
     *
     * @return array<int, StashLine>
     */
    public function stash(?int $threshold = null): array
    {
        $threshold ??= HouseholdSettings::lowFreezerStashPortions();

        $restockers = KitchenProject::query()
            ->whereNotNull('produces_freezer_item_id')
            ->orderBy('name')
            ->get(['name', 'produces_freezer_item_id'])
            ->groupBy('produces_freezer_item_id');

        return FreezerItem::query()->inTheVault()->orderBy('name')->get()
            ->map(fn (FreezerItem $item) => new StashLine(
                name: $item->name,
                portions: $item->portions_left,
                low: $item->isRunningLow($threshold),
                restockedBy: $restockers->get($item->getKey(), collect())->pluck('name')->all(),
            ))
            ->all();
    }
}
