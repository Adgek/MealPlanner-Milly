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
use Carbon\CarbonImmutable;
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
     *   - A plan that has gone by, or whose prep block has, is left alone: what was
     *     on that block is the record of it.
     *   - A window with no prep block (the shopping days or the prep day changed)
     *     keeps the projects that are done and loses the rest.
     *   - **The plan holding the block wins it**: a project on another plan's row
     *     for the same date (left there when the shopping days moved) comes off
     *     that plan, as a night does (MM-6).
     *   - A project already done on this plan stays, whatever its cadence says now.
     *   - A project not done yet is re-judged: due, its row is kept (and its reason
     *     and date refreshed); not due any more, it comes off.
     *   - **A project is on one upcoming prep block at a time.** One that is still
     *     waiting on another plan's block, today or later, is not put on this one as
     *     well, so its ingredients are not bought twice.
     *
     * "Due" is ProjectCadence's, read after the window's dinners have spent their
     * portions, so a plan that takes the soup down to the warning level puts the
     * soup on its own prep block.
     *
     * @return array<int, Plan>
     */
    public function placeOn(Plan $plan, ?ShoppingWindow $window = null): array
    {
        if ($plan->hasPassed()) {
            return [];
        }

        $today = CalendarDate::today(HouseholdSettings::timeZone());
        $block = $this->placement()->prepDateIn($window ?? $plan->window());
        $ours = $plan->projects()->get()->keyBy('kitchen_project_id');

        if ($block === null) {
            $ours->reject(fn (PlanProject $row) => $row->isDone() || $row->prep_date->lessThan($today))
                ->each(fn (PlanProject $row) => $row->delete());

            return [];
        }

        if ($block->lessThan($today)) {
            return [];
        }

        $gaveUp = $this->takeTheBlockFromOtherPlans($plan, $block);

        $waitingElsewhere = PlanProject::query()
            ->where('plan_id', '!=', $plan->getKey())
            ->whereNull('done_on')
            ->where('prep_date', '>=', $today->toDateString())
            ->pluck('kitchen_project_id')
            ->flip();

        $threshold = HouseholdSettings::lowFreezerStashPortions();

        foreach (KitchenProject::query()->with('producesFreezerItem')->orderBy('name')->get() as $project) {
            $row = $ours->get($project->getKey());

            if ($row?->isDone()) {
                continue;
            }

            $reason = $this->cadenceOf($project, $threshold)->reasonBy($block);

            if ($reason === null) {
                $row?->delete();

                continue;
            }

            if ($row !== null) {
                $row->update(['prep_date' => $block->toDateString(), 'reason' => $reason]);

                continue;
            }

            if ($waitingElsewhere->has($project->getKey())) {
                continue;
            }

            $plan->projects()->create([
                'kitchen_project_id' => $project->getKey(),
                'prep_date' => $block->toDateString(),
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

    /**
     * @return array<int, Plan>
     */
    private function takeTheBlockFromOtherPlans(Plan $plan, CarbonImmutable $block): array
    {
        $theirs = PlanProject::query()
            ->where('plan_id', '!=', $plan->getKey())
            ->where('prep_date', $block->toDateString())
            ->whereNull('done_on')
            ->get();

        if ($theirs->isEmpty()) {
            return [];
        }

        $planIds = $theirs->pluck('plan_id')->unique()->all();
        $theirs->each(fn (PlanProject $row) => $row->delete());

        return Plan::query()->whereKey($planIds)->get()->all();
    }

    // -----------------------------------------------------------------
    // Done
    // -----------------------------------------------------------------

    /**
     * The "done" button: record the kitchen's date on the placement and the
     * project, and put what it made in the freezer — all of it or none of it.
     *
     * **Two phones tapping at once add the portions once.** Everything is decided
     * on rows read under a lock inside the transaction, never on the model the
     * page handed in: the freezer item first (the same order the planner takes it
     * in when it spends a portion, so the two cannot deadlock each other), then
     * the placement, then the project. The second tap waits for the first, reads
     * `done_on` already set, and is refused with a sentence (ProjectException).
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

        // A plain look first, only to know which freezer item to lock. Nothing is
        // decided on it: the rows are read again under their locks below.
        $itemId = KitchenProject::query()
            ->whereKey(PlanProject::query()->whereKey($id)->value('kitchen_project_id'))
            ->value('produces_freezer_item_id');

        return DB::transaction(function () use ($id, $today, $itemId) {
            $item = $itemId === null ? null : FreezerItem::query()->lockForUpdate()->find($itemId);
            $row = PlanProject::query()->lockForUpdate()->findOrFail($id);
            $project = KitchenProject::query()->lockForUpdate()->findOrFail($row->kitchen_project_id);

            if ($row->isDone()) {
                throw ProjectException::alreadyDone(
                    $project->name,
                    $row->done_on,
                    fillsTheFreezer: $project->produces_freezer_item_id !== null && (int) $project->produces_portions > 0,
                );
            }

            $row->update(['done_on' => $today->toDateString()]);
            $project->update(['last_done_on' => $today->toDateString()]);

            $makes = (int) $project->produces_portions;

            if ($item === null || (int) $project->produces_freezer_item_id !== $item->getKey() || $makes < 1) {
                return new ProjectDone(
                    project: $project->name,
                    doneOn: $today,
                    nextDue: $today->addDays($project->every_days),
                );
            }

            $was = $item->portions_left;
            $now = StashLevel::restocked($was, $makes);
            $item->update(['portions_left' => $now]);

            return new ProjectDone(
                project: $project->name,
                doneOn: $today,
                nextDue: $today->addDays($project->every_days),
                freezerItem: $item->name,
                portionsAdded: $now - $was,
                portionsNow: $now,
                capped: $now - $was < $makes,
                retired: $item->isRetired(),
            );
        });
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

        return PlanProject::query()
            ->where('plan_id', $plan->getKey())
            ->with([
                'project' => fn ($query) => $query->withCount('ingredients'),
                'project.producesFreezerItem',
            ])
            ->orderBy('prep_date')
            ->orderBy('id')
            ->get()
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
