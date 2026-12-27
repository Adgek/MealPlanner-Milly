<?php

use App\Enums\CookableBy;
use App\Enums\EffortTier;
use App\Livewire\Kitchen;
use App\Livewire\ProjectEditor;
use App\Models\FreezerItem;
use App\Models\Ingredient;
use App\Models\KitchenProject;
use App\Models\Plan;
use App\Models\PlanNight;
use App\Models\PlanProject;
use App\Models\Recipe;
use App\Planning\MealPlanner;
use App\Settings\HouseholdSettings;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
 * The kitchen page (MM-15): the recurring projects, and the freezer stash they
 * fill.
 *
 * The stash is the dangerous half. A planned freezer meal holds a portion out of
 * the count (MM-6), so removing an item has to hand the portion back and leave
 * the reservation gone — and a night that has gone by is the record that a
 * portion was eaten, which must not move.
 */

/**
 * A date relative to today on the kitchen clock.
 */
function aKitchenNight(int $daysFromToday): string
{
    return (new MealPlanner)->today()->addDays($daysFromToday)->toDateString();
}

/*
|--------------------------------------------------------------------------
| The freezer stash
|--------------------------------------------------------------------------
*/

it('opens with the stash the household has', function () {
    FreezerItem::factory()->create([
        'name' => 'Frozen minestrone',
        'portions_left' => 4,
        'thaw_lead_time_hours' => 24,
        'kid_off_ramp' => 'Strain a portion so it is mostly pasta.',
    ]);

    Livewire::test(Kitchen::class)
        ->assertOk()
        ->assertCount('rows', 1)
        ->assertSet('rows.0.name', 'Frozen minestrone')
        ->assertSet('rows.0.portions_left', '4')
        ->assertSet('rows.0.thaw_lead_time_hours', '24')
        ->assertSet('rows.0.kid_off_ramp', 'Strain a portion so it is mostly pasta.');
});

it('adds a freezer meal', function () {
    Livewire::test(Kitchen::class)
        ->call('addRow')
        ->set('rows.0.name', 'Frozen chili')
        ->set('rows.0.portions_left', '6')
        ->set('rows.0.thaw_lead_time_hours', '12')
        ->set('rows.0.kid_off_ramp', 'Cheese on top.')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('saved', true);

    $item = FreezerItem::query()->firstWhere('name', 'Frozen chili');

    expect($item->portions_left)->toBe(6)
        ->and($item->thaw_lead_time_hours)->toBe(12)
        ->and($item->kid_off_ramp)->toBe('Cheese on top.')
        ->and($item->isAvailable())->toBeTrue();
});

it('starts a new freezer meal with the household’s thaw time from Settings (MM-25)', function () {
    // Was a 24 written into the page. It is a household value now, with 24 as
    // its starting default.
    Livewire::test(Kitchen::class)
        ->call('addRow')
        ->assertSet('rows.0.thaw_lead_time_hours', '24');

    HouseholdSettings::set(HouseholdSettings::KEY_DEFAULT_THAW_LEAD_TIME_HOURS, 12);

    Livewire::test(Kitchen::class)
        ->call('addRow')
        ->assertSet('rows.0.thaw_lead_time_hours', '12')
        ->set('rows.0.name', 'Frozen dumplings')
        ->call('save')
        ->assertHasNoErrors();

    expect(FreezerItem::query()->firstWhere('name', 'Frozen dumplings')->thaw_lead_time_hours)->toBe(12);
});

it('leaves every freezer meal’s own thaw time alone when the default changes', function () {
    FreezerItem::factory()->create(['name' => 'Frozen minestrone', 'thaw_lead_time_hours' => 24]);
    FreezerItem::factory()->create(['name' => 'Frozen chili', 'thaw_lead_time_hours' => 0]);

    HouseholdSettings::set(HouseholdSettings::KEY_DEFAULT_THAW_LEAD_TIME_HOURS, 6);

    // The default only pre-fills a row that does not exist yet, so the page
    // shows and saves each meal's own value, and the new row gets the 6.
    Livewire::test(Kitchen::class)
        ->assertSet('rows.0.thaw_lead_time_hours', '0')
        ->assertSet('rows.1.thaw_lead_time_hours', '24')
        ->call('addRow')
        ->assertSet('rows.2.thaw_lead_time_hours', '6')
        ->set('rows.2.name', 'Frozen dumplings')
        ->call('save')
        ->assertHasNoErrors();

    expect(FreezerItem::query()->orderBy('name')->pluck('thaw_lead_time_hours', 'name')->all())->toBe([
        'Frozen chili' => 0,
        'Frozen dumplings' => 6,
        'Frozen minestrone' => 24,
    ]);
});

it('bumps the counts in one save', function () {
    $soup = FreezerItem::factory()->portions(1)->create(['name' => 'Frozen minestrone']);
    $chili = FreezerItem::factory()->portions(0)->create(['name' => 'Frozen chili']);

    Livewire::test(Kitchen::class)
        // Alphabetical: chili first.
        ->set('rows.0.portions_left', '4')
        ->set('rows.1.portions_left', '2')
        ->call('save')
        ->assertHasNoErrors();

    expect($chili->fresh()->portions_left)->toBe(4)
        ->and($soup->fresh()->portions_left)->toBe(2);
});

it('lets a count go to zero, which means the box is empty', function () {
    $soup = FreezerItem::factory()->portions(3)->create(['name' => 'Frozen minestrone']);

    Livewire::test(Kitchen::class)
        ->set('rows.0.portions_left', '0')
        ->call('save')
        ->assertHasNoErrors();

    // Zero is normal: the row is the catalogue entry as well as the count (MM-3).
    expect($soup->fresh()->portions_left)->toBe(0)
        ->and(FreezerItem::query()->count())->toBe(1);
});

it('refuses a freezer meal with no name', function () {
    FreezerItem::factory()->portions(2)->create(['name' => 'Frozen minestrone']);

    Livewire::test(Kitchen::class)
        ->set('rows.0.name', '')
        ->call('save')
        ->assertHasErrors('rows.0.name')
        ->assertSee('Name the freezer meal, or remove the row.');
});

it('refuses a count or a thaw time that is not a sane number', function (string $field, string $value, string $message) {
    FreezerItem::factory()->portions(2)->create(['name' => 'Frozen minestrone', 'thaw_lead_time_hours' => 24]);

    Livewire::test(Kitchen::class)
        ->set("rows.0.{$field}", $value)
        ->call('save')
        ->assertHasErrors("rows.0.{$field}")
        ->assertSee($message);

    $item = FreezerItem::query()->firstWhere('name', 'Frozen minestrone');

    expect($item->portions_left)->toBe(2)
        ->and($item->thaw_lead_time_hours)->toBe(24);
})->with([
    'empty count' => ['portions_left', '', 'Say how many portions are left.'],
    'negative count' => ['portions_left', '-1', 'There cannot be fewer than no portions.'],
    'half a portion' => ['portions_left', '1.5', 'Give the portions as a whole number.'],
    'a freezer full' => ['portions_left', '100', 'That is more portions than the freezer holds.'],
    'empty thaw' => ['thaw_lead_time_hours', '', 'Say how long it needs out of the freezer.'],
    'negative thaw' => ['thaw_lead_time_hours', '-2', 'A thaw time cannot be negative.'],
    'a week thawing' => ['thaw_lead_time_hours', '200', 'A week out of the freezer is not thawing.'],
]);

it('refuses a name another freezer meal already has', function () {
    FreezerItem::factory()->create(['name' => 'Frozen minestrone']);

    Livewire::test(Kitchen::class)
        ->call('addRow')
        ->set('rows.1.name', 'Frozen minestrone')
        ->call('save')
        ->assertHasErrors('rows.1.name')
        ->assertSee('There is already a freezer meal with that name.');

    expect(FreezerItem::query()->count())->toBe(1);
});

it('writes no part of the stash when one row is wrong', function () {
    $soup = FreezerItem::factory()->portions(2)->create(['name' => 'Frozen minestrone']);
    $chili = FreezerItem::factory()->portions(1)->create(['name' => 'Frozen chili']);

    Livewire::test(Kitchen::class)
        ->set('rows.0.portions_left', '5')
        ->set('rows.1.portions_left', '-3')
        ->call('save')
        ->assertHasErrors('rows.1.portions_left');

    expect($chili->fresh()->portions_left)->toBe(1)
        ->and($soup->fresh()->portions_left)->toBe(2);
});

/*
|--------------------------------------------------------------------------
| The form and the planner, both writing the same counts
|--------------------------------------------------------------------------
|
| The stash count is the one number two things write: the household types it,
| and the planner spends and hands back portions as nights are planned and
| re-rolled (MM-6). A form that posts every count back would undo whatever the
| planner did while the page was open.
|
*/

it('leaves a count the household never touched alone', function () {
    $soup = FreezerItem::factory()->portions(3)->create(['name' => 'Frozen minestrone']);

    // The page is open on the counter.
    $page = Livewire::test(Kitchen::class)->assertSet('rows.0.portions_left', '3');

    // Meanwhile a night is planned around it, which spends a portion.
    $night = PlanNight::factory()->for(Plan::factory())->on(aKitchenNight(1))->create();
    (new MealPlanner)->chooseMeal($night, $soup);

    expect($soup->fresh()->portions_left)->toBe(2);

    // The household edits something else on the stale page and saves.
    $page->set('rows.0.thaw_lead_time_hours', '12')->call('save')->assertHasNoErrors();

    // The portion stays spent: the form only writes the counts it was told to.
    expect($soup->fresh()->portions_left)->toBe(2)
        ->and($soup->fresh()->thaw_lead_time_hours)->toBe(12);
});

it('still writes a count the household did change', function () {
    $soup = FreezerItem::factory()->portions(3)->create(['name' => 'Frozen minestrone']);

    Livewire::test(Kitchen::class)
        ->set('rows.0.portions_left', '6')
        ->call('save')
        ->assertHasNoErrors();

    expect($soup->fresh()->portions_left)->toBe(6);
});

it('does not hand a spent portion back when the form is saved after a removal', function () {
    $planner = new MealPlanner;

    $soup = FreezerItem::factory()->portions(3)->create(['name' => 'Frozen minestrone']);
    $stew = FreezerItem::factory()->portions(2)->create(['name' => 'Frozen stew']);

    // A chaos night, which is what a freezer meal is planned for by default.
    $night = PlanNight::factory()->for(Plan::factory())->on(aKitchenNight(1))->create([
        'time_budget' => EffortTier::Chaos15,
    ]);
    $planner->chooseMeal($night, $stew);

    $page = Livewire::test(Kitchen::class);

    // Removing the stew re-picks that night, which spends a portion of the soup
    // — a row the household has not touched and whose count is now stale.
    $page->call('confirmRemove', $stew->id)->call('retire', $stew->id);

    expect($soup->fresh()->portions_left)->toBe(2)
        ->and($night->fresh()->freezer_item_id)->toBe($soup->id)
        ->and($night->fresh()->holdsFreezerPortion())->toBeTrue();

    // The page shows what is really in the freezer...
    $page->assertSet('rows.0.portions_left', '2');

    // ...and saving it does not put the spent portion back.
    $page->call('save')->assertHasNoErrors();

    expect($soup->fresh()->portions_left)->toBe(2)
        ->and($night->fresh()->holdsFreezerPortion())->toBeTrue();
});

it('keeps a count the household typed, even when the planner moved it underneath', function () {
    $soup = FreezerItem::factory()->portions(3)->create(['name' => 'Frozen minestrone']);

    // The household counts the freezer and types what is really in there.
    $page = Livewire::test(Kitchen::class)->set('rows.0.portions_left', '8');

    $night = PlanNight::factory()->for(Plan::factory())->on(aKitchenNight(1))->create();
    (new MealPlanner)->chooseMeal($night, $soup);

    $page->call('save')->assertHasNoErrors();

    // What they typed wins: they were standing at the freezer.
    expect($soup->fresh()->portions_left)->toBe(8);
});

/*
|--------------------------------------------------------------------------
| Taking a freezer meal out of the stash
|--------------------------------------------------------------------------
*/

it('says what a removal would touch, portions and all', function () {
    $soup = FreezerItem::factory()->portions(3)->create(['name' => 'Frozen minestrone']);
    KitchenProject::factory()->producing($soup)->create(['name' => 'Big batch minestrone']);

    Livewire::test(Kitchen::class)
        ->call('confirmRemove', $soup->id)
        ->assertSee('3 portions will still be counted in the stash')
        ->assertSee('Big batch minestrone restocks it')
        // A project still points at it, so there is nothing to delete cleanly.
        ->assertDontSee('Delete it for good');
});

it('hands a held portion back when it takes an item out of the stash', function () {
    $planner = new MealPlanner;

    $soup = FreezerItem::factory()->portions(2)->create(['name' => 'Frozen minestrone']);
    Recipe::factory()->effort(EffortTier::Chaos15)->cookableBy(CookableBy::Both)->create();

    $night = PlanNight::factory()->for(Plan::factory())->on(aKitchenNight(1))->create();
    $planner->chooseMeal($night, $soup);

    expect($soup->fresh()->portions_left)->toBe(1);

    Livewire::test(Kitchen::class)
        ->call('confirmRemove', $soup->id)
        // The warning counts the portion the planned night is about to hand back.
        ->assertSee('2 portions will still be counted in the stash, including the one held for')
        ->call('retire', $soup->id)
        // Out of the stash, not out of the vault: this is the freezer.
        ->assertSee('Frozen minestrone is out of the stash, and the picker will not plan it again.')
        ->assertSee('1 portion went back into the count.')
        ->assertCount('rows', 0);

    // The portion is back in the freezer and still counted; the reservation is
    // gone, and the night has another dinner.
    expect($soup->fresh()->portions_left)->toBe(2)
        ->and($soup->fresh()->isRetired())->toBeTrue()
        ->and($night->fresh()->holdsFreezerPortion())->toBeFalse()
        ->and($night->fresh()->freezer_item_id)->toBeNull();
});

it('leaves a portion eaten on a night that has gone by out of the count', function () {
    $soup = FreezerItem::factory()->portions(1)->create(['name' => 'Frozen minestrone']);

    PlanNight::factory()->for(Plan::factory())->on(aKitchenNight(-3))
        ->withFreezerItem($soup)
        ->create(['holds_freezer_portion' => true]);

    Livewire::test(Kitchen::class)
        ->call('confirmRemove', $soup->id)
        ->assertSee('The plan says you ate it on')
        ->call('retire', $soup->id);

    expect($soup->fresh()->portions_left)->toBe(1);
});

it('brings a freezer meal back with its count intact', function () {
    $soup = FreezerItem::factory()->portions(3)->retired()->create(['name' => 'Frozen minestrone']);

    Livewire::test(Kitchen::class)
        ->assertSee('Out of the stash')
        ->assertSee('3 portions still counted')
        ->call('bringBack', $soup->id)
        ->assertSee('Frozen minestrone is back in the stash');

    expect($soup->fresh()->isRetired())->toBeFalse()
        ->and($soup->fresh()->portions_left)->toBe(3);
});

it('deletes a freezer meal nothing points at', function () {
    $soup = FreezerItem::factory()->create(['name' => 'Frozen mistake']);

    Livewire::test(Kitchen::class)
        ->call('confirmRemove', $soup->id)
        ->assertSee('Delete it for good')
        ->call('deleteForGood', $soup->id)
        ->assertSee('Frozen mistake is deleted.');

    expect(FreezerItem::query()->count())->toBe(0);
});

it('refuses to delete a freezer meal a past night points at', function () {
    $soup = FreezerItem::factory()->create(['name' => 'Frozen minestrone']);
    PlanNight::factory()->for(Plan::factory())->on(aKitchenNight(-2))->withFreezerItem($soup)->create();

    Livewire::test(Kitchen::class)
        ->call('confirmRemove', $soup->id)
        ->call('deleteForGood', $soup->id)
        ->assertSee('Frozen minestrone was kept.');

    expect(FreezerItem::query()->whereKey($soup->id)->exists())->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| Kitchen projects
|--------------------------------------------------------------------------
*/

it('shows the projects with their cadence and what they make', function () {
    $soup = FreezerItem::factory()->create(['name' => 'Frozen minestrone']);
    KitchenProject::factory()->producing($soup, 6)->withIngredients(3)->neverDone()->create([
        'name' => 'Big batch minestrone',
        'every_days' => 21,
    ]);

    $this->get(route('kitchen'))
        ->assertOk()
        ->assertSee('Big batch minestrone')
        ->assertSee('Every 21 days')
        // Never done, so it is due now.
        ->assertSee('due now')
        ->assertSee('Makes 6 portions of Frozen minestrone')
        ->assertSee('3 ingredients')
        ->assertSee('never done');
});

it('says when a project is next due', function () {
    KitchenProject::factory()->create([
        'name' => 'Fresh hummus',
        'every_days' => 7,
        'last_done_on' => aKitchenNight(-2),
    ]);

    $due = (new MealPlanner)->today()->addDays(5)->format('D j M');

    $this->get(route('kitchen'))->assertOk()->assertSee('due '.$due);
});

it('says what removing a project takes with it', function () {
    $soup = FreezerItem::factory()->create(['name' => 'Frozen minestrone']);
    $project = KitchenProject::factory()->producing($soup, 6)->withIngredients(2)->create([
        'name' => 'Big batch minestrone',
    ]);

    // In the project's editor since MM-38, not on the kitchen's row.
    Livewire::test(ProjectEditor::class, ['project' => $project])
        ->call('confirmRemove')
        ->assertSee('Remove Big batch minestrone?')
        ->assertSee('Its 2 ingredients go with it')
        ->assertSee('Nothing will top up Frozen minestrone any more');
});

it('keeps Remove off the kitchen’s project rows: the row is the way into its editor', function () {
    $project = KitchenProject::factory()->create(['name' => 'Fresh hummus']);

    Livewire::test(Kitchen::class)
        ->assertDontSee('confirmRemoveProject')
        ->assertSeeHtml('href="'.route('kitchen.projects.edit', $project).'"');

    Livewire::test(ProjectEditor::class, ['project' => $project])
        ->assertSeeHtml('wire:click="confirmRemove"')
        ->call('confirmRemove')
        ->assertSet('removing', true)
        ->call('cancelRemove')
        ->assertSet('removing', false)
        ->assertDontSee('Remove Fresh hummus?');

    expect(KitchenProject::query()->count())->toBe(1);
});

it('removes a project and its ingredients, leaving the freezer count alone', function () {
    $soup = FreezerItem::factory()->portions(4)->create(['name' => 'Frozen minestrone']);
    $project = KitchenProject::factory()->producing($soup, 6)->withIngredients(2)->create([
        'name' => 'Big batch minestrone',
    ]);

    Livewire::test(ProjectEditor::class, ['project' => $project])
        ->call('confirmRemove')
        ->call('remove')
        ->assertSet('removing', false)
        ->assertRedirect(route('kitchen'));

    $this->get(route('kitchen'))->assertSee('Big batch minestrone is removed.');

    expect(KitchenProject::query()->count())->toBe(0)
        // Ingredients are polymorphic, so the model event has to have fired.
        ->and(Ingredient::query()->where('ingredientable_id', $project->id)->count())->toBe(0)
        ->and($soup->fresh()->portions_left)->toBe(4);
});

it('offers the way to the project editor', function () {
    $project = KitchenProject::factory()->create();

    $this->get(route('kitchen'))
        ->assertOk()
        ->assertSee('href="'.route('kitchen.projects.new').'"', escape: false)
        ->assertSee('href="'.route('kitchen.projects.edit', $project).'"', escape: false);
});

it('says what an empty kitchen means', function () {
    $this->get(route('kitchen'))
        ->assertOk()
        ->assertSee('No kitchen projects yet')
        ->assertSee('Nothing in the freezer yet');
});

it('says so, and keeps the freezer meal, when both phones collide while the removal re-plans a night', function () {
    theWeekIs();
    $soup = FreezerItem::factory()->portions(2)->create(['name' => 'Frozen minestrone']);
    aPlannedWindowOf($soup);

    app()->instance(MealPlanner::class, new MealPlanner(groceries: aListWhoseWriteFails(aMysqlError(
        1213,
        '40001',
        'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction',
    ))));

    Livewire::test(Kitchen::class)
        ->call('confirmRemove', $soup->id)
        ->call('retire', $soup->id)
        ->assertSee('Nothing changed. Both phones were changing the plan');

    expect($soup->fresh()->isRetired())->toBeFalse();
});

it('says plainly that removing a project takes its record of being made with it (MM-12 review)', function () {
    // A project on a plan's prep block: done on an old window, waiting on the next.
    Carbon::setTestNow(Carbon::parse('2026-01-10 19:00', 'America/Toronto'));
    $soup = FreezerItem::factory()->portions(4)->create(['name' => 'Frozen minestrone']);
    $project = KitchenProject::factory()->producing($soup, 6)->create(['name' => 'Big batch minestrone']);
    $old = Plan::factory()->window('2026-01-04')->create();
    PlanProject::factory()->for($old)->create(['kitchen_project_id' => $project->id, 'prep_date' => '2026-01-05', 'done_on' => '2026-01-05']);
    $next = Plan::factory()->window('2026-01-11')->create();
    PlanProject::factory()->for($next)->create(['kitchen_project_id' => $project->id, 'prep_date' => '2026-01-12']);

    Livewire::test(ProjectEditor::class, ['project' => $project])
        ->call('confirmRemove')
        ->assertSee('It comes off the prep block on Mon 12 Jan, and its ingredients off that shop’s list.')
        ->assertSee('The record that it was made on Mon 5 Jan goes with it. The portions it made stay counted.')
        ->call('remove');

    expect(PlanProject::count())->toBe(0)
        ->and($soup->fresh()->portions_left)->toBe(4);

    Carbon::setTestNow();
});

/*
|--------------------------------------------------------------------------
| The stash as list rows (MM-38)
|--------------------------------------------------------------------------
|
| Each freezer meal is a row that opens in place to its fields and its Remove.
| Open or folded, its fields are on the page and the one save takes them all.
|
*/

it('folds a saved stash row to its line, and opens it to its fields and Remove', function () {
    $soup = FreezerItem::factory()->portions(3)->create(['name' => 'Frozen minestrone']);

    $page = Livewire::test(Kitchen::class)
        ->assertSeeHtml('aria-expanded="false"')
        ->assertSee('3 portions');

    expect($page->instance()->isOpen(0, $page->get('rows')[0]))->toBeFalse();

    $page->call('toggleRow', $soup->id)
        ->assertSet('open', [$soup->id])
        ->assertSeeHtml('aria-expanded="true"')
        ->assertSeeHtml('wire:click="confirmRemove('.$soup->id.')"')
        ->call('toggleRow', $soup->id)
        ->assertSet('open', []);
});

it('saves a folded row’s count with the rest', function () {
    $soup = FreezerItem::factory()->portions(3)->create(['name' => 'Frozen minestrone']);

    Livewire::test(Kitchen::class)
        ->set('rows.0.portions_left', '5')
        ->call('save')
        ->assertHasNoErrors();

    expect($soup->fresh()->portions_left)->toBe(5);
});

it('opens a row with a problem, so the message is never folded away', function () {
    FreezerItem::factory()->create(['name' => 'Frozen minestrone']);

    $page = Livewire::test(Kitchen::class)
        ->set('rows.0.name', '')
        ->call('save')
        ->assertSee('Name the freezer meal, or remove the row.');

    expect($page->instance()->isOpen(0, $page->get('rows')[0]))->toBeTrue();
});

it('keeps a new stash row open: it has nothing to fold to yet', function () {
    $page = Livewire::test(Kitchen::class)->call('addRow');

    expect($page->instance()->isOpen(0, $page->get('rows')[0]))->toBeTrue();
});

it('lets the server, not the browser, refuse a folded row’s out-of-range field', function () {
    // A folded row's fields are on the page but hidden. A browser that checked their
    // min/max itself would refuse the submit without a word, because it cannot show
    // a hidden field (MM-38 review), so the forms leave it to the rules here.
    foreach (['kitchen', 'kid-foods', 'recipes.bulk-ingredients'] as $page) {
        expect($this->get(route($page))->assertOk()->getContent())
            ->toMatch('/<form\s+wire:submit="save"[^>]*\snovalidate[\s>]/');
    }

    FreezerItem::factory()->portions(3)->create(['name' => 'Frozen minestrone']);

    $page = Livewire::test(Kitchen::class)
        ->set('rows.0.portions_left', '150')
        ->call('save')
        ->assertSee('That is more portions than the freezer holds. Use 99 or fewer.')
        // The row the message belongs to opens itself.
        ->assertSeeHtml('aria-expanded="true"');

    expect($page->instance()->isOpen(0, $page->get('rows')[0]))->toBeTrue();
});

it('gives a new stash row a plain heading rather than a button that does nothing', function () {
    $soup = FreezerItem::factory()->create(['name' => 'Frozen minestrone']);

    $html = Livewire::test(Kitchen::class)->call('addRow')->html();

    // The saved row is a button that says what it opens; the new one, always open, is not.
    expect(substr_count($html, 'aria-expanded='))->toBe(1)
        ->and($html)->toContain('aria-controls="row-stash-row-0-'.$soup->id.'-editor"')
        ->and($html)->toContain('id="row-stash-row-0-'.$soup->id.'-editor"')
        ->and($html)->toContain('New freezer meal');
});
