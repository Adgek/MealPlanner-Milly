<?php

use App\Enums\CookAssignment;
use App\Enums\EffortTier;
use App\Kitchen\KitchenProjects;
use App\Kitchen\ProjectException;
use App\Models\FreezerItem;
use App\Models\KitchenProject;
use App\Models\Plan;
use App\Models\PlanProject;
use App\Planning\Exceptions\PlanningException;
use App\Planning\MealPlanner;
use App\Planning\MealPool;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/*
 * Marking a kitchen project done (MM-12): it records the date and puts what it
 * made in the freezer, once, however many phones tap it.
 *
 * Monday 12 January 2026, 8:30 pm in Toronto — the prep block — with Sunday's shop
 * (Mon 12 – Wed 14) planned and the soup on Monday's block.
 */

beforeEach(function () {
    theKitchenClockSays('2026-01-10 19:00');
    theWeekIs();
});

afterEach(fn () => Carbon::setTestNow());

/**
 * The soup project on Sunday's plan, and the clock at the prep block.
 *
 * @return array{0: PlanProject, 1: FreezerItem, 2: KitchenProject}
 */
function theSoupOnTheBlock(int $portionsLeft = 1, int $makes = 6): array
{
    $soup = FreezerItem::factory()->create(['name' => 'Frozen minestrone', 'portions_left' => $portionsLeft]);
    $project = KitchenProject::factory()->producing($soup, $makes)
        ->create(['name' => 'Big batch minestrone', 'every_days' => 21, 'last_done_on' => '2025-12-22']);

    $planner = new MealPlanner;
    $plan = $planner->planWindow($planner->windowFor(aDate('2026-01-11')));

    theKitchenClockSays('2026-01-12 20:30');

    return [$plan->projects()->firstOrFail(), $soup, $project];
}

it('records the kitchen date and adds what it made to the stash', function () {
    [$placement, $soup, $project] = theSoupOnTheBlock(portionsLeft: 1);

    $done = (new KitchenProjects)->markDone($placement);

    expect($placement->fresh()->done_on->toDateString())->toBe('2026-01-12')
        ->and($project->fresh()->last_done_on->toDateString())->toBe('2026-01-12')
        ->and($soup->fresh()->portions_left)->toBe(7)
        ->and($done->sentence())->toBe(
            'Big batch minestrone is done. 6 portions of Frozen minestrone went in the freezer, so there are 7 now. '
            .'Next due Mon 2 Feb.'
        );
});

it('records the kitchen’s date late in the evening, not tomorrow in UTC', function () {
    [$placement, , $project] = theSoupOnTheBlock();

    theKitchenClockSays('2026-01-12 23:30'); // 04:30 on the 13th in UTC

    (new KitchenProjects)->markDone($placement);

    expect($project->fresh()->last_done_on->toDateString())->toBe('2026-01-12');
});

it('adds the portions once when it is tapped twice, and says so the second time', function () {
    [$placement, $soup] = theSoupOnTheBlock(portionsLeft: 1);

    (new KitchenProjects)->markDone($placement);

    expect(fn () => (new KitchenProjects)->markDone($placement))
        ->toThrow(ProjectException::class, 'Big batch minestrone was already marked done on Mon 12 Jan');

    expect($soup->fresh()->portions_left)->toBe(7);
});

it('decides on the row read under a lock, not on what the tapping phone was showing', function () {
    // Two phones. The first one's tap lands between the second one's first look
    // at the row and its write. The suite runs in one transaction, so the race is
    // interleaved rather than run on a second connection (as GroceryDuplicateLinesTest
    // does): the other phone's whole "done" runs the moment this one has read the
    // row the page gave it. This one then has to see it, and refuse.
    [$placement, $soup] = theSoupOnTheBlock(portionsLeft: 1);
    $stale = PlanProject::query()->findOrFail($placement->id);

    $raced = false;
    $locking = [];

    DB::listen(function (QueryExecuted $query) use (&$raced, &$locking, $placement) {
        if (str_contains($query->sql, 'for update')) {
            $locking[] = $query->sql;
        }

        if ($raced || ! str_contains($query->sql, '`plan_projects`') || str_contains($query->sql, 'for update')) {
            return;
        }

        $raced = true;
        (new KitchenProjects)->markDone(PlanProject::query()->findOrFail($placement->id));
    });

    expect(fn () => (new KitchenProjects)->markDone($stale))->toThrow(ProjectException::class);

    expect($raced)->toBeTrue()
        ->and($soup->fresh()->portions_left)->toBe(7)
        ->and(array_filter($locking, fn (string $sql) => str_contains($sql, '`plan_projects`')))->not->toBeEmpty()
        ->and(array_filter($locking, fn (string $sql) => str_contains($sql, '`freezer_items`')))->not->toBeEmpty();
});

it('makes the next prep block wait for the cadence again', function () {
    [$placement] = theSoupOnTheBlock();
    (new KitchenProjects)->markDone($placement);

    // A week on, planning Sunday 18th's shop: due Mon 2 Feb, not Mon 19 Jan.
    theKitchenClockSays('2026-01-17 19:00');
    $planner = new MealPlanner;

    expect($planner->planWindow($planner->windowFor(aDate('2026-01-18')))->projects()->count())->toBe(0);
});

it('tops up a project that stocks the fridge without touching the freezer', function () {
    $stock = KitchenProject::factory()->neverDone()->create(['name' => 'Chicken stock', 'every_days' => 14]);
    $planner = new MealPlanner;
    $plan = $planner->planWindow($planner->windowFor(aDate('2026-01-11')));
    theKitchenClockSays('2026-01-12 20:30');

    $done = (new KitchenProjects)->markDone($plan->projects()->firstOrFail());

    expect($stock->fresh()->last_done_on->toDateString())->toBe('2026-01-12')
        ->and($done->sentence())->toBe('Chicken stock is done. Next due Mon 26 Jan.');
});

it('counts the portions on a freezer meal the household retired, and says the picker leaves it alone', function () {
    [$placement, $soup] = theSoupOnTheBlock(portionsLeft: 0);
    $soup->retire();

    $done = (new KitchenProjects)->markDone($placement);

    expect($soup->fresh()->portions_left)->toBe(6)
        ->and($done->sentence())->toContain('Frozen minestrone is out of the stash, so nothing is planned around it until you bring it back.');
});

it('stops the count where the stash form does', function () {
    [$placement, $soup] = theSoupOnTheBlock(portionsLeft: 96);

    $done = (new KitchenProjects)->markDone($placement);

    expect($soup->fresh()->portions_left)->toBe(99)
        ->and($done->sentence())->toContain('The freezer count stops at 99');
});

it('lets the picker, a hand-pick and the hand-pick list see the new portions at once', function () {
    // The stash was empty: a hand-pick of the soup is refused and the list says so.
    [$placement, $soup] = theSoupOnTheBlock(portionsLeft: 0);
    $planner = new MealPlanner;
    $tuesday = theNight(Plan::query()->firstOrFail(), 1);

    expect(fn () => $planner->chooseMeal($tuesday, $soup))->toThrow(PlanningException::class);

    (new KitchenProjects)->markDone($placement);

    $choice = collect($planner->handPickChoicesFor($tuesday))->first(fn ($choice) => $choice->isFreezer());

    expect($choice->choosable())->toBeTrue()
        ->and($choice->portionsAvailable)->toBe(6)
        ->and(MealPool::fromVault()->freezerMeals())->toHaveCount(1);

    $planner->chooseMeal($tuesday, $soup->fresh());

    expect($soup->fresh()->portions_left)->toBe(5);
});

it('leaves the stash’s recency alone: a batch made is not a portion eaten', function () {
    // Monday's night holds a portion (spent on the 12th). Restocking does not move
    // when the soup was last eaten (MM-18), so it still draws as eaten on the 12th.
    [$placement, $soup] = theSoupOnTheBlock(portionsLeft: 2);
    theWeekIs(cook: CookAssignment::Partner, timeBudget: EffortTier::Chaos15);
    $planner = new MealPlanner;
    $planner->chooseMeal(theNight(Plan::query()->firstOrFail(), 0), $soup);

    $before = MealPool::fromVault()->option('freezer:'.$soup->id)->lastCookedBefore(aDate('2026-01-14'));

    (new KitchenProjects)->markDone($placement);

    $after = MealPool::fromVault()->option('freezer:'.$soup->id)->lastCookedBefore(aDate('2026-01-14'));

    expect($after?->toDateString())->toBe('2026-01-12')
        ->and($after?->toDateString())->toBe($before?->toDateString());
});

it('can be tapped the day after the block, and records the day it was tapped', function () {
    // Nobody tapped it on Monday night. Tuesday's window still shows it.
    [$placement, $soup, $project] = theSoupOnTheBlock(portionsLeft: 1);
    theKitchenClockSays('2026-01-13 08:00');

    (new KitchenProjects)->markDone($placement);

    expect($project->fresh()->last_done_on->toDateString())->toBe('2026-01-13')
        ->and($placement->fresh()->done_on->toDateString())->toBe('2026-01-13')
        ->and($soup->fresh()->portions_left)->toBe(7);
});

it('says a placement removed on the other phone is not there', function () {
    [$placement, , $project] = theSoupOnTheBlock();
    $project->delete();

    expect(fn () => (new KitchenProjects)->markDone($placement))
        ->toThrow(ModelNotFoundException::class);
});
