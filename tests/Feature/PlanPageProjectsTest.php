<?php

use App\Livewire\Plan;
use App\Models\FreezerItem;
use App\Models\KitchenProject;
use App\Models\PlanProject;
use App\Planning\MealPlanner;
use App\Settings\HouseholdSettings;
use Database\Seeders\HouseholdDefaultsSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * The plan page's kitchen half (MM-12): the projects on the window's prep block,
 * each with a "done" button, and the freezer stash counts with the low ones
 * flagged.
 *
 * Saturday 10 January 2026, 7:00 pm in Toronto, starting settings: the page opens
 * on Sunday's shop (Mon 12 – Wed 14), which holds Monday 12 January's prep block.
 */

beforeEach(function () {
    theKitchenClockSays('2026-01-10 19:00');
    theWeekIs();
});

afterEach(fn () => Carbon::setTestNow());

/**
 * The soup project, the freezer meal it makes, and Sunday's shop planned.
 *
 * @return array{0: KitchenProject, 1: FreezerItem}
 */
function theSoupLoopPlanned(int $portionsLeft = 4, string $lastDone = '2025-12-22'): array
{
    $soup = FreezerItem::factory()->create(['name' => 'Frozen minestrone', 'portions_left' => $portionsLeft]);
    $project = KitchenProject::factory()->producing($soup, 6)
        ->create(['name' => 'Big batch minestrone', 'every_days' => 21, 'last_done_on' => $lastDone]);
    $project->ingredients()->create(['name' => 'Carrots', 'quantity' => 4, 'store_section' => 'Produce']);

    aPlannedWindowOf();

    return [$project, $soup];
}

function theDoneButtonFor(): string
{
    return 'confirmProjectDone('.PlanProject::query()->firstOrFail()->id.')';
}

it('shows the projects on the window’s prep block, with why and what they make', function () {
    theSoupLoopPlanned();

    Livewire::test(Plan::class)
        ->assertSeeInOrder([
            'The nights',
            'Prep block',
            'Mon 12 Jan, 8:00–9:00 pm',
            'Big batch minestrone',
            'Due Mon 12 Jan',
            'Makes 6 portions of Frozen minestrone',
            'Its ingredients are on the list below.',
            'Grocery list',
            'Carrots',
            'Mon prep: Big batch minestrone',
        ])
        ->assertSee(theDoneButtonFor(), escape: false)
        ->assertDontSee('markProjectDone', escape: false)
        // It asks first, in the page rather than over it, because a mis-tap adds
        // six portions to the count.
        ->call('confirmProjectDone', PlanProject::query()->firstOrFail()->id)
        ->assertSee('Mark Big batch minestrone done today? It adds 6 portions of Frozen minestrone to the freezer count.')
        ->assertSee('markProjectDone('.PlanProject::query()->firstOrFail()->id.')', escape: false)
        ->call('cancelProjectDone')
        ->assertDontSee('markProjectDone', escape: false);
});

it('marks a project done from the page, and says what went in the freezer', function () {
    [$project, $soup] = theSoupLoopPlanned(portionsLeft: 1);
    theKitchenClockSays('2026-01-12 20:30');

    Livewire::test(Plan::class)
        ->call('markProjectDone', PlanProject::query()->firstOrFail()->id)
        ->assertSee('Big batch minestrone is done. 6 portions of Frozen minestrone went in the freezer, so there are 7 now. Next due Mon 2 Feb.')
        ->assertSee('Done Mon 12 Jan')
        ->assertDontSee(theDoneButtonFor(), escape: false)
        // The stash counts on the page moved with it.
        ->assertSeeInOrder(['Freezer stash', 'Frozen minestrone', '7 portions']);

    expect($soup->fresh()->portions_left)->toBe(7)
        ->and($project->fresh()->last_done_on->toDateString())->toBe('2026-01-12');
});

it('adds the portions once when both phones tap done', function () {
    [, $soup] = theSoupLoopPlanned(portionsLeft: 1);
    theKitchenClockSays('2026-01-12 20:30');
    $id = PlanProject::query()->firstOrFail()->id;

    $mine = Livewire::test(Plan::class)->call('confirmProjectDone', $id)->assertSee('markProjectDone('.$id.')', escape: false);
    $hers = Livewire::test(Plan::class)->call('confirmProjectDone', $id)->assertSee('markProjectDone('.$id.')', escape: false);

    $mine->call('markProjectDone', $id)->assertSee('Big batch minestrone is done.');
    $hers->call('markProjectDone', $id)
        ->assertSee('Nothing changed. Big batch minestrone was already marked done on Mon 12 Jan, so its portions are in the freezer count once.')
        ->assertSee('Done Mon 12 Jan');

    expect($soup->fresh()->portions_left)->toBe(7);
});

it('refuses a project that is not on the window on screen, and one removed on the other phone', function () {
    [$project] = theSoupLoopPlanned();
    $id = PlanProject::query()->firstOrFail()->id;

    // The window being cooked out of (Thu 8 – Sun 11), which holds no prep block.
    $planner = new MealPlanner;
    $planner->planWindow($planner->currentWindow());
    $page = Livewire::test(Plan::class)->call('show', '2026-01-07');
    $page->call('markProjectDone', $id)
        ->assertSee('That kitchen project is not on this window’s prep block. Here it is as it stands.');

    $page = Livewire::test(Plan::class);
    $project->delete();
    $page->call('markProjectDone', $id)
        ->assertSee('That kitchen project is not on this window’s prep block.');

    expect($project->fresh())->toBeNull();
});

it('shows the stash counts, and flags a low one with the project that restocks it', function () {
    FreezerItem::factory()->create(['name' => 'Pupusas', 'portions_left' => 1]);
    theSoupLoopPlanned(portionsLeft: 5, lastDone: '2026-01-05');

    Livewire::test(Plan::class)
        ->assertSeeInOrder(['Freezer stash', 'Frozen minestrone', '5 portions', 'Pupusas', '1 portion', 'Low'])
        ->assertSee('Running low, and no kitchen project makes it. Add one on the Kitchen page.')
        ->assertSee('Low means 2 portions or fewer, as set in Settings.');
});

it('says a low stash pulled its project onto the block', function () {
    theSoupLoopPlanned(portionsLeft: 2, lastDone: '2026-01-05');

    Livewire::test(Plan::class)
        ->assertSeeInOrder(['Prep block', 'Big batch minestrone', 'On early: Frozen minestrone is running low'])
        ->assertSeeInOrder(['Freezer stash', 'Frozen minestrone', '2 portions', 'Low'])
        ->assertSee('Running low: Big batch minestrone goes on the next prep block that is planned.');
});

it('follows the warning level in Settings', function () {
    theSoupLoopPlanned(portionsLeft: 4, lastDone: '2026-01-05');
    HouseholdSettings::set(HouseholdSettings::KEY_LOW_FREEZER_STASH_PORTIONS, 5);

    Livewire::test(Plan::class)
        ->assertSee('Running low: Big batch minestrone')
        ->assertSee('Low means 5 portions or fewer, as set in Settings.');
});

it('says when the window holds no prep block, and when the next one is', function () {
    theSoupLoopPlanned();
    $planner = new MealPlanner;
    $planner->planWindow($planner->currentWindow()); // Thu 8 – Sun 11

    Livewire::test(Plan::class)
        ->call('show', '2026-01-07')
        ->assertSee('No prep block in these nights. The next one is Mon 12 Jan, bought for by the Sun 11 Jan shop.')
        ->assertSee('Freezer stash');
});

it('says when nothing is due on the window’s prep block', function () {
    theSoupLoopPlanned(lastDone: '2026-01-09');

    Livewire::test(Plan::class)
        ->assertSee('Nothing is due on this prep block.')
        ->assertDontSee('confirmProjectDone', escape: false);
});

/**
 * @return array<int, string>
 */
function theStatementsOnePlanPollSends(): array
{
    $page = Livewire::test(Plan::class);
    $statements = [];

    DB::listen(function (QueryExecuted $query) use (&$statements) {
        $statements[] = $query->sql;
    });

    $page->call('$refresh');

    return $statements;
}

it('asks the same number of questions on every 10-second poll, however many projects and freezer meals there are', function () {
    (new HouseholdDefaultsSeeder)->run();
    theSoupLoopPlanned();

    $small = theStatementsOnePlanPollSends();

    FreezerItem::factory()->count(12)->create(['portions_left' => 1]);
    foreach (range(1, 15) as $i) {
        KitchenProject::factory()->neverDone()->producing(FreezerItem::query()->inRandomOrder()->first(), 3)
            ->withIngredients(3)->create(['name' => 'Project '.$i]);
    }
    (new MealPlanner)->planWindow();
    // The list caught up once; the poll measured is the one after.
    Livewire::test(Plan::class);

    $large = theStatementsOnePlanPollSends();

    $kitchen = fn (array $sql) => array_values(array_filter(
        $sql,
        fn (string $statement) => str_contains($statement, '`plan_projects`')
            || str_contains($statement, '`kitchen_projects`')
            || str_contains($statement, '`freezer_items`'),
    ));

    expect(PlanProject::count())->toBe(16)
        ->and(count($large))->toBe(count($small))
        // The kitchen half of the page: the placements with their projects and
        // freezer meals, the projects for the stash, the stash — and the list's
        // own read of the placements' ingredients.
        ->and(count($kitchen($large)))->toBeLessThanOrEqual(7)
        // The page is drawn with every setting read once, so the threshold and the
        // prep block cost nothing extra, and a poll is cheaper than before the
        // stash was on it (49 statements then, 35 of them settings reads).
        ->and(array_filter($large, fn (string $sql) => str_contains($sql, '`settings`')))->toHaveCount(1)
        ->and(count($large))->toBeLessThanOrEqual(20);
});
