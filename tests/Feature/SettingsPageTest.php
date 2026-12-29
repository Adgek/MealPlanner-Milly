<?php

use App\Enums\CookableBy;
use App\Enums\CookAssignment;
use App\Enums\EffortTier;
use App\Enums\NightSelection;
use App\Enums\Weekday;
use App\Grocery\GroceryListBuilder;
use App\Grocery\GrocerySectionOrder;
use App\Livewire\Settings;
use App\Models\CookScheduleNight;
use App\Models\Ingredient;
use App\Models\KidBackupFood;
use App\Models\KitchenProject;
use App\Models\Plan;
use App\Models\PlanNight;
use App\Models\Recipe;
use App\Models\Setting;
use App\Planning\MealPlanner;
use App\Planning\PlanningRules;
use App\Settings\HouseholdSettings;
use Database\Seeders\HouseholdDefaultsSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The Settings page (MM-4): the one place the household changes a value that
 * would otherwise be hard-coded.
 *
 * Two things are worth the test time. First, that every setting really saves —
 * a page that silently drops one field is worse than no page, because the
 * household believes the week has changed. Second, that bad input is refused
 * with something a person can act on, and that a refused save changes nothing
 * at all.
 */

/**
 * A whole week, so a test only has to say the part it cares about.
 *
 * @return array<string, array{cook: string, time_budget: string}>
 */
function aWeekOf(CookAssignment $cook, EffortTier $timeBudget): array
{
    $week = [];

    foreach (Weekday::week() as $weekday) {
        $week[$weekday->value] = [
            'cook' => $cook->value,
            'time_budget' => $timeBudget->value,
        ];
    }

    return $week;
}

/**
 * Every field filled in with something other than the starting default, so a
 * setting that fails to save shows up as the default it was left at.
 *
 * @return array<string, mixed>
 */
function aFilledInForm(): array
{
    $schedule = aWeekOf(CookAssignment::Me, EffortTier::Project60);
    $schedule[Weekday::Tuesday->value] = [
        'cook' => CookAssignment::Partner->value,
        'time_budget' => EffortTier::Chaos15->value,
    ];
    $schedule[Weekday::Friday->value] = [
        'cook' => CookAssignment::Nobody->value,
        'time_budget' => EffortTier::Chaos15->value,
    ];

    return [
        'cookNames' => ['me' => 'Adrian', 'partner' => 'Milly'],
        'timeZone' => 'America/Vancouver',
        'schedule' => $schedule,
        'shoppingTimes' => [
            ['weekday' => Weekday::Saturday->value, 'time' => '09:00'],
            ['weekday' => Weekday::Tuesday->value, 'time' => '18:15'],
        ],
        'prepBlock' => [
            'weekday' => Weekday::Sunday->value,
            'start' => '19:00',
            'end' => '20:30',
        ],
        'dinnerTime' => '17:45',
        'planPostTime' => '20:00',
        'dailyDinnerReminderTime' => '14:30',
        'prepReminderTime' => '07:15',
        'rawSplitFridgeLifeDays' => '3',
        'lowFreezerStashPortions' => '4',
        // MM-22: the picker's three dials and the walk round the store.
        'varietyLookbackDays' => '35',
        'partnerSoloEffortCap' => EffortTier::Workhorse30->value,
        'freezerMealsOnSoloOrChaosNightsOnly' => false,
        'storeSectionOrder' => ['Produce', 'Meat', 'Dairy'],
        // MM-25: the thaw time a new freezer meal starts with.
        'defaultThawLeadTimeHours' => '36',
        // MM-27: how strongly the picker prefers a raw split.
        'rawSplitPreference' => '4',
        // MM-48: how many unhealthy dinners in a row are fine.
        'unhealthyDinnersInARow' => '2',
    ];
}

/**
 * The page with a valid form in it, and one thing changed. $overrides is keyed
 * by property path, so a test can break exactly one field.
 *
 * @param  array<string, mixed>  $overrides
 */
function aSettingsForm(array $overrides = []): Testable
{
    $component = Livewire::test(Settings::class)->set(aFilledInForm());

    foreach ($overrides as $property => $value) {
        $component->set($property, $value);
    }

    return $component;
}

/*
|--------------------------------------------------------------------------
| Showing what the household has now
|--------------------------------------------------------------------------
*/

it('opens with the settings the household is running on', function () {
    $this->seed(HouseholdDefaultsSeeder::class);

    HouseholdSettings::set(HouseholdSettings::KEY_DINNER_TIME, '17:15');
    CookScheduleNight::forWeekday(Weekday::Thursday)->update([
        'cook' => CookAssignment::Partner,
        'time_budget' => EffortTier::Chaos15,
    ]);

    Livewire::test(Settings::class)
        ->assertSet('dinnerTime', '17:15')
        ->assertSet('timeZone', 'America/Toronto')
        ->assertSet('planPostTime', '19:00')
        ->assertSet('dailyDinnerReminderTime', '15:00')
        ->assertSet('prepReminderTime', '08:00')
        ->assertSet('rawSplitFridgeLifeDays', '2')
        ->assertSet('lowFreezerStashPortions', '2')
        ->assertSet('varietyLookbackDays', '21')
        ->assertSet('partnerSoloEffortCap', '15_min_chaos')
        ->assertSet('freezerMealsOnSoloOrChaosNightsOnly', true)
        ->assertSet('storeSectionOrder', [])
        ->assertSet('defaultThawLeadTimeHours', '24')
        ->assertSet('rawSplitPreference', '10')
        ->assertSet('unhealthyDinnersInARow', '1')
        ->assertSet('prepBlock', ['weekday' => 'monday', 'start' => '20:00', 'end' => '21:00'])
        // Weekday order, Monday first, however the trips are stored (MM-16).
        ->assertSet('shoppingTimes', [
            ['weekday' => 'wednesday', 'time' => '17:30'],
            ['weekday' => 'sunday', 'time' => '10:00'],
        ])
        ->assertSet('schedule.thursday', ['cook' => 'partner', 'time_budget' => '15_min_chaos'])
        ->assertSet('schedule.monday', ['cook' => 'together', 'time_budget' => '30_min_workhorse']);
});

it('offers a whole week even on a database that was never seeded', function () {
    expect(Setting::count())->toBe(0)
        ->and(CookScheduleNight::count())->toBe(0);

    Livewire::test(Settings::class)
        ->assertOk()
        ->assertCount('schedule', 7)
        ->assertSet('schedule.sunday', ['cook' => 'together', 'time_budget' => '30_min_workhorse'])
        ->assertSet('timeZone', 'America/Toronto');
});

it('renders the household’s values in the form', function () {
    $this->seed(HouseholdDefaultsSeeder::class);

    HouseholdSettings::set(HouseholdSettings::KEY_DINNER_TIME, '17:15');

    $this->get('/settings')
        ->assertOk()
        ->assertSee('The week')
        ->assertSee('Shopping days')
        // The value is rendered server-side: the first paint of a Livewire page
        // is plain HTML, so an unmarked field would show the wrong setting.
        ->assertSee('value="17:15"', escape: false)
        ->assertSee('Save settings');
});

it('calls the cooks by the names the household typed', function () {
    Livewire::test(Settings::class)
        ->set('cookNames', ['me' => 'Adrian', 'partner' => 'Milly'])
        // The week's pickers read back the names before anything is saved.
        ->assertSee('Adrian')
        ->assertSee('Milly')
        ->assertSee('Together');
});

/*
|--------------------------------------------------------------------------
| Saving
|--------------------------------------------------------------------------
*/

it('saves every setting on the page', function () {
    $this->seed(HouseholdDefaultsSeeder::class);

    aSettingsForm()
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('saved', true)
        ->assertSee('Saved.');

    expect(HouseholdSettings::cookNames())->toBe(['me' => 'Adrian', 'partner' => 'Milly'])
        ->and(HouseholdSettings::timeZone())->toBe('America/Vancouver')
        ->and(HouseholdSettings::dinnerTime())->toBe('17:45')
        ->and(HouseholdSettings::planPostTime())->toBe('20:00')
        ->and(HouseholdSettings::dailyDinnerReminderTime())->toBe('14:30')
        ->and(HouseholdSettings::prepReminderTime())->toBe('07:15')
        ->and(HouseholdSettings::rawSplitFridgeLifeDays())->toBe(3)
        ->and(HouseholdSettings::lowFreezerStashPortions())->toBe(4)
        ->and(HouseholdSettings::varietyLookbackDays())->toBe(35)
        ->and(HouseholdSettings::partnerSoloEffortCap())->toBe(EffortTier::Workhorse30)
        ->and(HouseholdSettings::freezerMealsOnSoloOrChaosNightsOnly())->toBeFalse()
        ->and(HouseholdSettings::storeSectionOrder())->toBe(['Produce', 'Meat', 'Dairy'])
        ->and(HouseholdSettings::defaultThawLeadTimeHours())->toBe(36)
        ->and(HouseholdSettings::rawSplitPreference())->toBe(4)
        ->and(HouseholdSettings::unhealthyDinnersInARow())->toBe(2)
        ->and(HouseholdSettings::prepBlock())->toBe([
            'weekday' => Weekday::Sunday,
            'start' => '19:00',
            'end' => '20:30',
        ]);

    // Saved as the form had them, Saturday then Tuesday, and read back in
    // weekday order (MM-16).
    $windows = HouseholdSettings::shoppingTimes();

    expect($windows)->toHaveCount(2)
        ->and($windows[0])->toBe(['weekday' => Weekday::Tuesday, 'time' => '18:15'])
        ->and($windows[1])->toBe(['weekday' => Weekday::Saturday, 'time' => '09:00']);
});

it('saves the week as the seven rows the plan copies from', function () {
    $this->seed(HouseholdDefaultsSeeder::class);

    aSettingsForm()->call('save')->assertHasNoErrors();

    $week = CookScheduleNight::week();

    expect($week)->toHaveCount(7)
        ->and($week['tuesday']->cook)->toBe(CookAssignment::Partner)
        ->and($week['tuesday']->time_budget)->toBe(EffortTier::Chaos15)
        ->and($week['friday']->cook)->toBe(CookAssignment::Nobody)
        ->and($week['monday']->cook)->toBe(CookAssignment::Me)
        ->and($week['monday']->time_budget)->toBe(EffortTier::Project60);
});

it('keeps the numbers as numbers, not as the strings a form posts', function () {
    $this->seed(HouseholdDefaultsSeeder::class);

    aSettingsForm()->call('save')->assertHasNoErrors();

    expect(Setting::read(HouseholdSettings::KEY_RAW_SPLIT_FRIDGE_LIFE_DAYS))->toBe(3)
        ->and(Setting::read(HouseholdSettings::KEY_LOW_FREEZER_STASH_PORTIONS))->toBe(4)
        ->and(Setting::read(HouseholdSettings::KEY_VARIETY_LOOKBACK_DAYS))->toBe(35)
        ->and(Setting::read(HouseholdSettings::KEY_RAW_SPLIT_PREFERENCE))->toBe(4)
        ->and(Setting::read(HouseholdSettings::KEY_UNHEALTHY_DINNERS_IN_A_ROW))->toBe(2)
        // A yes/no stays a yes/no, not "0" or "", so a reader that checks it
        // strictly gets the answer the household gave.
        ->and(Setting::read(HouseholdSettings::KEY_FREEZER_MEALS_ON_SOLO_OR_CHAOS_NIGHTS_ONLY))->toBeFalse()
        ->and(Setting::read(HouseholdSettings::KEY_PARTNER_SOLO_EFFORT_CAP))->toBe('30_min_workhorse');
});

it('stores a typed time in the format the rest of the app reads', function () {
    // "9:00" and "17:30:00" are both things a browser or a person produces;
    // HouseholdSettings::at() and the scheduler only understand "HH:MM".
    aSettingsForm([
        'dinnerTime' => '9:00',
        'planPostTime' => '17:30:00',
        'shoppingTimes.0.time' => ' 8:05 ',
    ])->call('save')->assertHasNoErrors();

    // Form row zero is the Saturday trip, and the trips come back in weekday
    // order, so Saturday follows Tuesday.
    expect(HouseholdSettings::dinnerTime())->toBe('09:00')
        ->and(HouseholdSettings::planPostTime())->toBe('17:30')
        ->and(HouseholdSettings::shoppingTimes()[1])->toBe(['weekday' => Weekday::Saturday, 'time' => '08:05']);
});

it('trims the cooks’ names', function () {
    aSettingsForm(['cookNames' => ['me' => '  Adrian ', 'partner' => ' Milly']])
        ->call('save')
        ->assertHasNoErrors();

    expect(HouseholdSettings::cookNames())->toBe(['me' => 'Adrian', 'partner' => 'Milly']);
});

it('lets the household turn the freezer warning off with a zero', function () {
    aSettingsForm(['lowFreezerStashPortions' => '0'])
        ->call('save')
        ->assertHasNoErrors();

    expect(HouseholdSettings::lowFreezerStashPortions())->toBe(0);
});

it('shows what was saved when the page is opened again', function () {
    aSettingsForm()->call('save')->assertHasNoErrors();

    Livewire::test(Settings::class)
        ->assertSet('dinnerTime', '17:45')
        ->assertSet('cookNames', ['me' => 'Adrian', 'partner' => 'Milly'])
        ->assertSet('schedule.tuesday', ['cook' => 'partner', 'time_budget' => '15_min_chaos']);
});

it('retires the saved banner as soon as something is edited again', function () {
    aSettingsForm()
        ->call('save')
        ->assertSet('saved', true)
        ->set('dinnerTime', '18:30')
        ->assertSet('saved', false);
});

/*
|--------------------------------------------------------------------------
| The shopping days, added and removed
|--------------------------------------------------------------------------
*/

it('adds a shopping day on the first free weekday', function () {
    $this->seed(HouseholdDefaultsSeeder::class);

    Livewire::test(Settings::class)
        // Starts on Wednesday and Sunday: the defaults, in weekday order.
        ->call('addShoppingTime')
        ->assertCount('shoppingTimes', 3)
        // The new row appears at the bottom of the form, where the household
        // just pressed the button — rows do not reshuffle under a thumb.
        ->assertSet('shoppingTimes.2.weekday', 'monday')
        // The summary beside them reads as the week does, all the same (MM-16).
        ->assertSee('Monday 10:00 am · Wednesday 5:30 pm · Sunday 10:00 am')
        ->call('save')
        ->assertHasNoErrors();

    // And it is in weekday order for everyone who reads the setting, though it
    // was saved with Monday last.
    expect(HouseholdSettings::shoppingTimes())->toBe([
        ['weekday' => Weekday::Monday, 'time' => '10:00'],
        ['weekday' => Weekday::Wednesday, 'time' => '17:30'],
        ['weekday' => Weekday::Sunday, 'time' => '10:00'],
    ]);
});

it('never offers more shopping days than there are days', function () {
    $component = Livewire::test(Settings::class);

    foreach (range(1, 10) as $ignored) {
        $component->call('addShoppingTime');
    }

    $component->assertCount('shoppingTimes', 7)->call('save')->assertHasNoErrors();
});

it('removes a shopping day', function () {
    $this->seed(HouseholdDefaultsSeeder::class);

    Livewire::test(Settings::class)
        // Row zero is Wednesday, the first of the two in weekday order.
        ->call('removeShoppingTime', 0)
        ->assertCount('shoppingTimes', 1)
        // The rows close up, so the remaining one is row zero.
        ->assertSet('shoppingTimes.0.weekday', 'sunday')
        ->call('save')
        ->assertHasNoErrors();

    $windows = HouseholdSettings::shoppingTimes();

    expect($windows)->toHaveCount(1)
        ->and($windows[0]['weekday'])->toBe(Weekday::Sunday);
});

/*
|--------------------------------------------------------------------------
| Validation
|--------------------------------------------------------------------------
*/

it('refuses a week with no shopping day in it', function () {
    $this->seed(HouseholdDefaultsSeeder::class);

    Livewire::test(Settings::class)
        ->call('removeShoppingTime', 0)
        ->call('removeShoppingTime', 0)
        ->assertCount('shoppingTimes', 0)
        ->call('save')
        ->assertHasErrors('shoppingTimes')
        ->assertSee('Keep at least one shopping day');

    // Nothing was written: the household still shops twice a week.
    expect(HouseholdSettings::shoppingTimes())->toHaveCount(2);
});

it('refuses the same shopping day twice', function () {
    aSettingsForm([
        'shoppingTimes' => [
            ['weekday' => Weekday::Sunday->value, 'time' => '10:00'],
            ['weekday' => Weekday::Sunday->value, 'time' => '17:30'],
        ],
    ])
        ->call('save')
        ->assertHasErrors('shoppingTimes.1.weekday')
        ->assertSee('Each shopping day can only be listed once.');
});

it('refuses a shopping trip with no time on it', function () {
    aSettingsForm(['shoppingTimes.1.time' => ''])
        ->call('save')
        ->assertHasErrors('shoppingTimes.1.time')
        ->assertSee('Give every shopping trip a time.');
});

it('refuses a shopping day that is not a day', function () {
    aSettingsForm(['shoppingTimes.0.weekday' => 'funday'])
        ->call('save')
        ->assertHasErrors('shoppingTimes.0.weekday')
        ->assertSee('Pick a day for every shopping trip.');
});

it('refuses a time that is not a time', function (string $field) {
    aSettingsForm([$field => '25:00'])
        ->call('save')
        ->assertHasErrors($field)
        ->assertSee('Use a 24-hour time, like 17:30.');
})->with([
    'dinner' => 'dinnerTime',
    'plan post' => 'planPostTime',
    'daily reminder' => 'dailyDinnerReminderTime',
    'prep reminder' => 'prepReminderTime',
    'prep block start' => 'prepBlock.start',
    'prep block end' => 'prepBlock.end',
    'a shopping trip' => 'shoppingTimes.0.time',
]);

it('refuses a time that was left empty', function (string $field, string $message) {
    aSettingsForm([$field => ''])
        ->call('save')
        ->assertHasErrors($field)
        ->assertSee($message);
})->with([
    ['dinnerTime', 'Give dinner a time.'],
    ['planPostTime', 'Give the plan post a time.'],
    ['dailyDinnerReminderTime', 'Give the daily reminder a time.'],
    ['prepReminderTime', 'Give the prep reminder a time.'],
    ['prepBlock.start', 'Give the prep block a start time.'],
    ['prepBlock.end', 'Give the prep block an end time.'],
]);

it('refuses a prep block that ends before it starts', function (string $start, string $end) {
    aSettingsForm(['prepBlock.start' => $start, 'prepBlock.end' => $end])
        ->call('save')
        ->assertHasErrors('prepBlock.end')
        ->assertSee('The prep block has to end after it starts.');
})->with([
    'ends earlier' => ['21:00', '20:00'],
    // A block with no length in it would plan no prep at all.
    'ends when it starts' => ['20:00', '20:00'],
]);

it('refuses a cook with no name', function () {
    aSettingsForm(['cookNames' => ['me' => '', 'partner' => 'Milly']])
        ->call('save')
        ->assertHasErrors('cookNames.me')
        ->assertSee('Both cooks need a name.');
});

it('refuses a name too long to read on a plan', function () {
    aSettingsForm(['cookNames.partner' => str_repeat('a', 41)])
        ->call('save')
        ->assertHasErrors('cookNames.partner')
        ->assertSee('Keep a cook’s name to 40 characters or fewer.');
});

it('refuses a time zone the app does not know', function () {
    aSettingsForm(['timeZone' => 'Mars/Olympus_Mons'])
        ->call('save')
        ->assertHasErrors('timeZone')
        ->assertSee('That is not a time zone the app knows.');
});

it('refuses an empty time zone', function () {
    aSettingsForm(['timeZone' => ''])
        ->call('save')
        ->assertHasErrors('timeZone')
        ->assertSee('Pick the household’s time zone.');
});

it('refuses a night with nobody and no time on it', function (string $property, string $message) {
    aSettingsForm([$property => 'whenever'])
        ->call('save')
        ->assertHasErrors($property)
        ->assertSee($message);
})->with([
    ['schedule.monday.cook', 'Pick who cooks on every night of the week.'],
    ['schedule.monday.time_budget', 'Pick how much time there is on every night of the week.'],
]);

it('refuses a raw-split fridge life that is not a sane number of days', function (string $value, string $message) {
    aSettingsForm(['rawSplitFridgeLifeDays' => $value])
        ->call('save')
        ->assertHasErrors('rawSplitFridgeLifeDays')
        ->assertSee($message);
})->with([
    'empty' => ['', 'Say how long a raw split keeps, in days.'],
    'zero' => ['0', 'A raw split has to keep for at least a day.'],
    'a fortnight' => ['15', 'Two weeks in the fridge is not a raw split.'],
    'words' => ['two', 'Give the fridge life as a whole number of days.'],
    'half a day' => ['2.5', 'Give the fridge life as a whole number of days.'],
]);

it('refuses a new freezer meal’s thaw time that is not a sane number of hours (MM-25)', function (string $value, string $message) {
    aSettingsForm(['defaultThawLeadTimeHours' => $value])
        ->call('save')
        ->assertHasErrors('defaultThawLeadTimeHours')
        ->assertSee($message);

    expect(Setting::query()->where('key', HouseholdSettings::KEY_DEFAULT_THAW_LEAD_TIME_HOURS)->exists())->toBeFalse();
})->with([
    'empty' => ['', 'Say how long a new freezer meal needs out of the freezer. Use 0 if it goes straight in the pot.'],
    'negative' => ['-2', 'A thaw time cannot be negative.'],
    'over a week' => ['169', 'A week out of the freezer is not thawing. Use 168 hours or fewer.'],
    'words' => ['a day', 'Give the thaw time as a whole number of hours.'],
    'half an hour' => ['1.5', 'Give the thaw time as a whole number of hours.'],
]);

it('lets a new freezer meal start with no thaw time at all', function () {
    aSettingsForm(['defaultThawLeadTimeHours' => '0'])
        ->call('save')
        ->assertHasNoErrors();

    expect(HouseholdSettings::defaultThawLeadTimeHours())->toBe(0);
});

it('says the thaw time only starts a new freezer meal off', function () {
    $this->get('/settings')
        ->assertOk()
        ->assertSee('Thaw time for a new freezer meal (hours)')
        ->assertSee('What a new freezer meal on the Kitchen page starts with. Each meal keeps its own thaw time, so changing this changes none of them.');
});

it('refuses a negative freezer warning', function () {
    aSettingsForm(['lowFreezerStashPortions' => '-1'])
        ->call('save')
        ->assertHasErrors('lowFreezerStashPortions')
        ->assertSee('The warning level cannot be negative.');
});

it('says plainly that nothing was saved', function () {
    aSettingsForm(['dinnerTime' => ''])
        ->call('save')
        ->assertSet('saved', false)
        ->assertSee('Nothing was saved.');
});

it('writes no setting at all when one field is wrong', function () {
    $this->seed(HouseholdDefaultsSeeder::class);

    // Everything else on the form is valid and different from the defaults.
    aSettingsForm(['dinnerTime' => 'teatime'])
        ->call('save')
        ->assertHasErrors('dinnerTime');

    expect(HouseholdSettings::dinnerTime())->toBe('18:00')
        ->and(HouseholdSettings::timeZone())->toBe('America/Toronto')
        ->and(HouseholdSettings::cookNames())->toBe(['me' => 'Me', 'partner' => 'Partner'])
        ->and(HouseholdSettings::rawSplitFridgeLifeDays())->toBe(2)
        ->and(HouseholdSettings::varietyLookbackDays())->toBe(21)
        ->and(HouseholdSettings::partnerSoloEffortCap())->toBe(EffortTier::Chaos15)
        ->and(HouseholdSettings::freezerMealsOnSoloOrChaosNightsOnly())->toBeTrue()
        ->and(HouseholdSettings::storeSectionOrder())->toBe([])
        ->and(HouseholdSettings::shoppingTimes())->toBe([
            ['weekday' => Weekday::Wednesday, 'time' => '17:30'],
            ['weekday' => Weekday::Sunday, 'time' => '10:00'],
        ])
        ->and(CookScheduleNight::forWeekday(Weekday::Monday)->cook)->toBe(CookAssignment::Together);
});

/*
|--------------------------------------------------------------------------
| What a change does, and does not, reach
|--------------------------------------------------------------------------
*/

it('leaves the plan that is already out alone', function () {
    $this->seed(HouseholdDefaultsSeeder::class);

    $plan = Plan::factory()->create();
    $night = PlanNight::factory()->for($plan)->create([
        'cook' => CookAssignment::Together,
        'time_budget' => EffortTier::Workhorse30,
    ]);

    // The household rewrites its normal week: every night is now mine, 60 minutes.
    aSettingsForm()->call('save')->assertHasNoErrors();

    // The plan on the fridge copied its values when it was made (MM-3), so it
    // only changes when someone re-plans it.
    expect($night->fresh()->cook)->toBe(CookAssignment::Together)
        ->and($night->fresh()->time_budget)->toBe(EffortTier::Workhorse30);
});

it('changes the time zone the scheduler reads, and not the one the app stores in', function () {
    aSettingsForm(['timeZone' => 'Europe/Berlin'])->call('save')->assertHasNoErrors();

    // AppServiceProvider points app.schedule_timezone at this setting on every
    // console boot, so the reminders move with it (docs/decisions.md). What must
    // not move is the zone the app computes and stores in: that stays UTC, or
    // every timestamp already in MySQL would mean something else.
    expect(HouseholdSettings::timeZone())->toBe('Europe/Berlin')
        ->and(config('app.timezone'))->toBe('UTC')
        ->and(date_default_timezone_get())->toBe('UTC');
});

/*
|--------------------------------------------------------------------------
| How dinners are picked (MM-22)
|--------------------------------------------------------------------------
|
| MM-6's three dials. MM-18 renamed the freezer one and changed what it means:
| it keeps the stash for my partner's solo nights and 15-minute nights, and the
| solo cap no longer decides whether the stash is open.
|
*/

it('explains the picker’s dials in the household’s words, with the cook’s own name', function () {
    $this->seed(HouseholdDefaultsSeeder::class);

    HouseholdSettings::set(HouseholdSettings::KEY_COOK_NAMES, ['me' => 'Adrian', 'partner' => 'Milly']);

    $this->get('/settings')
        ->assertOk()
        ->assertSee('How dinners are picked')
        ->assertSee('Favourites come back round after about')
        ->assertSee('The most time Milly has on her own')
        ->assertSee('Keep freezer meals for Milly’s solo nights and 15-minute nights')
        ->assertSee('Untick it to let a freezer meal come up on any night.')
        // Nothing in the code's words.
        ->assertDontSee('lookback', escape: false)
        ->assertDontSee('effort cap')
        // The box is ticked on first paint, before Livewire has run.
        ->assertSee('id="freezerMealsOnSoloOrChaosNightsOnly"', escape: false)
        ->assertSee('checked', escape: false);
});

it('says what the picker is doing right now, in one line', function () {
    $this->seed(HouseholdDefaultsSeeder::class);

    Livewire::test(Settings::class)
        ->set('cookNames.partner', 'Milly')
        ->assertSee('Favourites come back round after about 21 days · Milly has 15 minutes on her own · Freezer meals are kept for Milly’s solo nights and 15-minute nights · A dinner that shares a bulk pack with another is 10 times as likely')
        ->set('varietyLookbackDays', '0')
        ->set('partnerSoloEffortCap', EffortTier::Workhorse30->value)
        ->set('freezerMealsOnSoloOrChaosNightsOnly', false)
        ->set('rawSplitPreference', '1')
        ->assertSee('Any dinner can come back round straight away · Milly has 30 minutes on her own · A freezer meal can come up on any night · A dinner that shares a bulk pack draws like any other');
});

it('lets the household stop caring how recently a dinner was cooked', function () {
    // Zero is coherent: every dinner that fits gets the same chance
    // (NightPickerTest pins that), and nothing repeats inside one shop's nights
    // whatever this says. So it is allowed, and it means "don't care".
    aSettingsForm(['varietyLookbackDays' => '0'])
        ->call('save')
        ->assertHasNoErrors();

    expect(HouseholdSettings::varietyLookbackDays())->toBe(0);
});

it('refuses a lookback that is not a sane number of days', function (string $value, string $message) {
    aSettingsForm(['varietyLookbackDays' => $value])
        ->call('save')
        ->assertHasErrors('varietyLookbackDays')
        ->assertSee($message);
})->with([
    'empty' => ['', 'Say how many days before a favourite comes back round.'],
    'negative' => ['-1', 'That cannot be negative. Use 0 to stop caring how recently a dinner was cooked.'],
    'more than three months' => ['91', 'Use 90 days or fewer'],
    'words' => ['three weeks', 'Give it as a whole number of days.'],
    'half a day' => ['20.5', 'Give it as a whole number of days.'],
]);

it('takes any of the three tiers as the most time she has on her own', function (EffortTier $tier) {
    aSettingsForm(['partnerSoloEffortCap' => $tier->value])
        ->call('save')
        ->assertHasNoErrors();

    expect(HouseholdSettings::partnerSoloEffortCap())->toBe($tier);
})->with(EffortTier::cases());

it('refuses a solo cap that is not one of the tiers', function (string $value) {
    aSettingsForm(['cookNames.partner' => 'Milly', 'partnerSoloEffortCap' => $value])
        ->call('save')
        ->assertHasErrors('partnerSoloEffortCap')
        ->assertSee('Pick how much time Milly has on her own.');
})->with(['', '45_min', 'whenever']);

it('lets the household open the freezer to every night, and close it again', function () {
    aSettingsForm(['freezerMealsOnSoloOrChaosNightsOnly' => false])->call('save')->assertHasNoErrors();

    expect(HouseholdSettings::freezerMealsOnSoloOrChaosNightsOnly())->toBeFalse();

    aSettingsForm(['freezerMealsOnSoloOrChaosNightsOnly' => true])->call('save')->assertHasNoErrors();

    expect(HouseholdSettings::freezerMealsOnSoloOrChaosNightsOnly())->toBeTrue();
});

it('refuses a freezer rule that is not a yes or a no', function () {
    // The box can only post true or false; this is a request built by hand.
    aSettingsForm(['freezerMealsOnSoloOrChaosNightsOnly' => 'sometimes'])
        ->call('save')
        ->assertHasErrors('freezerMealsOnSoloOrChaosNightsOnly');
});

it('hands the picker the household’s new rules', function () {
    aSettingsForm([
        'varietyLookbackDays' => '7',
        'partnerSoloEffortCap' => EffortTier::Project60->value,
        'freezerMealsOnSoloOrChaosNightsOnly' => false,
        'rawSplitPreference' => '3',
        'unhealthyDinnersInARow' => '4',
    ])->call('save')->assertHasNoErrors();

    $rules = PlanningRules::fromSettings();

    expect($rules->varietyLookbackDays)->toBe(7)
        ->and($rules->partnerSoloEffortCap)->toBe(EffortTier::Project60)
        ->and($rules->freezerMealsOnSoloOrChaosNightsOnly)->toBeFalse()
        ->and($rules->rawSplitPreference)->toBe(3)
        ->and($rules->unhealthyDinnersInARow)->toBe(4);
});

it('lets the household turn the preference for a raw split down to none', function () {
    // MM-27: 1 is "no preference": a dinner that shares a pack draws like any other
    // (PairingPickerTest pins it seed for seed). A second half past the fridge life
    // is still left out while something else fits, whatever this says.
    aSettingsForm(['rawSplitPreference' => '1'])->call('save')->assertHasNoErrors();

    expect(HouseholdSettings::rawSplitPreference())->toBe(1);
});

it('refuses a raw-split preference that is not a sane multiple', function (string $value, string $message) {
    aSettingsForm(['rawSplitPreference' => $value])
        ->call('save')
        ->assertHasErrors('rawSplitPreference')
        ->assertSee($message);
})->with([
    'empty' => ['', 'Say how strongly to prefer dinners that share a bulk pack. Use 1 for no preference.'],
    'zero' => ['0', '1 means no preference; there is nothing lower. Use 1 to stop preferring a pair.'],
    'negative' => ['-2', '1 means no preference; there is nothing lower. Use 1 to stop preferring a pair.'],
    'too strong' => ['51', 'Past 50 a pair is all but certain anyway. Use 50 or fewer.'],
    'words' => ['lots', 'Give it as a whole number of times.'],
    'a fraction' => ['2.5', 'Give it as a whole number of times.'],
]);

it('offers the unhealthy dinners in a row under the planning rules', function () {
    $this->get('/settings')
        ->assertOk()
        ->assertSeeInOrder(['Planning rules', 'Unhealthy dinners in a row', '0 turns this off.'])
        ->assertSee('id="unhealthyDinnersInARow"', escape: false);
});

it('takes any number of unhealthy dinners in a row from none to a week', function (string $value, int $saved) {
    // 0 turns the rule off (UnhealthyDinnersPickerTest pins that it changes nothing).
    aSettingsForm(['unhealthyDinnersInARow' => $value])->call('save')->assertHasNoErrors();

    expect(HouseholdSettings::unhealthyDinnersInARow())->toBe($saved);
})->with([
    'off' => ['0', 0],
    'one' => ['1', 1],
    'with a space' => [' 2 ', 2],
    'a week' => ['7', 7],
]);

it('refuses a number of unhealthy dinners that is not one', function (string $value, string $message) {
    aSettingsForm(['unhealthyDinnersInARow' => $value])
        ->call('save')
        ->assertHasErrors('unhealthyDinnersInARow')
        ->assertSee($message);

    expect(HouseholdSettings::unhealthyDinnersInARow())->toBe(1);
})->with([
    'empty' => ['', 'Say how many unhealthy dinners in a row are fine. Use 0 if you don’t mind.'],
    'negative' => ['-1', 'That cannot be negative. Use 0 if you don’t mind how many.'],
    'more than a week' => ['8', 'That is more than a week of them. Use 7 or fewer, or 0 if you don’t mind how many.'],
    'words' => ['two', 'Give it as a whole number of dinners.'],
    'a fraction' => ['1.5', 'Give it as a whole number of dinners.'],
]);

/*
|--------------------------------------------------------------------------
| The walk round the store (MM-22, for MM-7's store_section_order)
|--------------------------------------------------------------------------
*/

it('says the list is A to Z until the household writes its walk down', function () {
    Livewire::test(Settings::class)
        ->assertSet('storeSectionOrder', [])
        ->assertSeeText('Right now: every section A to Z, because no walk is written down yet.');
});

it('reads the walk back as one line, with the rest after it', function () {
    Livewire::test(Settings::class)
        ->set('storeSectionOrder', ['Produce', 'Meat', 'Dairy'])
        ->assertSeeText('Right now: Produce → Meat → Dairy, then every other section A to Z.');
});

it('offers the sections the recipes already use, and the kid backups', function () {
    Ingredient::factory()->create(['store_section' => 'Produce']);
    Ingredient::factory()->create(['store_section' => 'Bakery']);
    Ingredient::factory()->create(['store_section' => 'produce']);
    Ingredient::factory()->create(['store_section' => null]);
    KidBackupFood::factory()->create();

    Livewire::test(Settings::class)
        ->assertSee('Not on your walk yet')
        // One aisle each, A to Z, which is where the list will put them.
        ->assertSeeInOrder(['Add Bakery', 'Add Kid backup', 'Add Produce'])
        ->assertDontSee('Add produce')
        ->call('addStoreSection', 'Produce')
        ->assertSet('storeSectionOrder', ['Produce'])
        ->assertDontSee('Add Produce')
        ->assertSee('Add Bakery');
});

it('wires each Add button to the section it names', function () {
    // The buttons are rendered by Blade, so a name has to reach the click as a
    // real argument. A quote in it must not break out of the attribute.
    Ingredient::factory()->create(['store_section' => 'Bakery']);
    Ingredient::factory()->create(['store_section' => "Baker's corner"]);

    $html = $this->get('/settings')->assertOk()->getContent();

    expect($html)
        ->toContain('wire:click="addStoreSection(\'Bakery\')"')
        ->toContain('wire:click="addStoreSection(\'Baker\\u0027s corner\')"')
        ->not->toContain('@js');
});

it('does not offer a section only the pantry basics use', function () {
    // Pantry basics are listed under "Check you have" at the end, whatever
    // their section says (MM-7), so nobody walks to them and placing them
    // would change nothing.
    Ingredient::factory()->pantryBasic()->create(['store_section' => 'Spices']);
    Ingredient::factory()->create(['store_section' => 'Produce']);

    Livewire::test(Settings::class)
        ->assertSee('Add Produce')
        ->assertDontSee('Add Spices');
});

it('starts the walk from every section in use, in one tap', function () {
    Ingredient::factory()->create(['store_section' => 'Produce']);
    Ingredient::factory()->create(['store_section' => 'Dairy']);
    Ingredient::factory()->create(['store_section' => 'Meat']);

    Livewire::test(Settings::class)
        ->set('storeSectionOrder', ['Meat'])
        ->call('addEveryUnplacedSection')
        ->assertSet('storeSectionOrder', ['Meat', 'Dairy', 'Produce'])
        ->assertDontSee('Not on your walk yet');
});

it('refuses "Check you have" on the walk, because it is always last', function () {
    // MM-27, from the MM-22 review: the pantry basics are their own section at the
    // end of the list (MM-7), so a walk that names it would change nothing.
    aSettingsForm(['storeSectionOrder' => ['Produce', 'check you have']])
        ->call('save')
        ->assertHasErrors('storeSectionOrder.1')
        ->assertSee('“check you have” is always last on the list: it is what to look for at home, not an aisle.');
});

it('takes "Other" on the walk, and moves the lines with no section there', function () {
    aSettingsForm(['storeSectionOrder' => ['Other', 'Produce']])->call('save')->assertHasNoErrors();

    expect(HouseholdSettings::storeSectionOrder())->toBe(['Other', 'Produce'])
        ->and((new GrocerySectionOrder(HouseholdSettings::storeSectionOrder()))->sort(['Produce', 'Other', 'Dairy']))
        ->toBe(['Other', 'Produce', 'Dairy']);
});

it('offers the sections the kitchen projects use, and says so', function () {
    // MM-12 put a project's ingredients on the list, so its sections are aisles too.
    $project = KitchenProject::factory()->create();
    Ingredient::factory()->for($project, 'ingredientable')->create(['store_section' => 'Bulk bins']);
    Ingredient::factory()->create(['store_section' => 'Produce']);

    Livewire::test(Settings::class)
        ->assertSee('Your recipes and kitchen projects use these')
        ->assertSeeInOrder(['Add Bulk bins', 'Add Produce']);
});

it('does not offer a section only a retired recipe uses', function () {
    // Out of the vault, it is never planned again (MM-15), so its aisle is never on a list.
    $retired = Recipe::factory()->create();
    Ingredient::factory()->for($retired, 'ingredientable')->create(['store_section' => 'Deli']);
    $retired->retire();
    Ingredient::factory()->create(['store_section' => 'Produce']);

    Livewire::test(Settings::class)
        ->assertSee('Add Produce')
        ->assertDontSee('Add Deli');
});

it('still offers a retired recipe’s section while a lock keeps it on a plan still to come', function () {
    // MM-27 review: a locked night keeps a retired dinner (MM-15), and its ingredients
    // are on that window's list, so its aisle is still walked.
    Carbon::setTestNow(Carbon::parse('2026-01-11 08:00', 'America/Toronto'));
    theWeekIs();
    $kept = Recipe::factory()->create(['cookable_by' => CookableBy::Both, 'effort_tier' => EffortTier::Workhorse30]);
    Ingredient::factory()->for($kept, 'ingredientable')->create(['store_section' => 'Deli']);
    $plan = (new MealPlanner)->planWindow();
    (new MealPlanner)->chooseMeal($plan->nights()->orderBy('date')->first(), $kept, lock: true);
    $kept->retire();

    Livewire::test(Settings::class)->assertSee('Add Deli');

    // Once that night has gone by, the aisle goes with it.
    Carbon::setTestNow(Carbon::parse('2026-01-20 08:00', 'America/Toronto'));

    Livewire::test(Settings::class)->assertDontSee('Add Deli');
});

it('offers an accented section apart from its plain spelling, as the list keeps them apart', function () {
    // MySQL's DISTINCT under utf8mb4_unicode_ci called "Épicerie" and "Epicerie" one
    // section; MergeKey, and so the list, calls them two headings.
    Ingredient::factory()->create(['store_section' => 'Epicerie']);
    Ingredient::factory()->create(['store_section' => 'Épicerie']);

    Livewire::test(Settings::class)
        ->assertSee('Add Epicerie')
        ->assertSee('Add Épicerie');
});

it('will not add an aisle that is already on the walk', function () {
    Livewire::test(Settings::class)
        ->set('storeSectionOrder', ['Produce'])
        ->call('addStoreSection', ' produce ')
        ->assertSet('storeSectionOrder', ['Produce']);
});

it('adds an empty row to type a section the recipes do not use yet', function () {
    Livewire::test(Settings::class)
        ->set('storeSectionOrder', ['Produce'])
        ->call('addStoreSection')
        ->assertSet('storeSectionOrder', ['Produce', ''])
        ->set('storeSectionOrder.1', 'Deli')
        ->call('save')
        ->assertHasNoErrors();

    expect(HouseholdSettings::storeSectionOrder())->toBe(['Produce', 'Deli']);
});

it('moves an aisle up and down the walk', function () {
    Livewire::test(Settings::class)
        ->set('storeSectionOrder', ['Produce', 'Meat', 'Dairy'])
        ->call('moveStoreSection', 2, -1)
        ->assertSet('storeSectionOrder', ['Produce', 'Dairy', 'Meat'])
        ->call('moveStoreSection', 0, 1)
        ->assertSet('storeSectionOrder', ['Dairy', 'Produce', 'Meat'])
        // Off either end is nowhere: nothing moves.
        ->call('moveStoreSection', 0, -1)
        ->call('moveStoreSection', 2, 1)
        ->assertSet('storeSectionOrder', ['Dairy', 'Produce', 'Meat']);
});

it('takes an aisle off the walk', function () {
    Livewire::test(Settings::class)
        ->set('storeSectionOrder', ['Produce', 'Meat', 'Dairy'])
        ->call('removeStoreSection', 1)
        ->assertSet('storeSectionOrder', ['Produce', 'Dairy'])
        ->call('save')
        ->assertHasNoErrors();

    expect(HouseholdSettings::storeSectionOrder())->toBe(['Produce', 'Dairy']);
});

it('lets the household empty the walk, which puts the list back to A to Z', function () {
    HouseholdSettings::set(HouseholdSettings::KEY_STORE_SECTION_ORDER, ['Produce']);

    aSettingsForm(['storeSectionOrder' => []])->call('save')->assertHasNoErrors();

    expect(HouseholdSettings::storeSectionOrder())->toBe([]);
});

it('tidies the names and drops blank rows before it saves the walk', function () {
    aSettingsForm(['storeSectionOrder' => ['  Produce ', '', "Dry \t goods", '   ']])
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('storeSectionOrder', ['Produce', 'Dry goods']);

    expect(HouseholdSettings::storeSectionOrder())->toBe(['Produce', 'Dry goods']);
});

it('refuses the same aisle twice, however it was typed', function () {
    aSettingsForm(['storeSectionOrder' => ['Produce', 'Meat', 'produce']])
        ->call('save')
        ->assertHasErrors('storeSectionOrder.2')
        ->assertHasNoErrors('storeSectionOrder.0')
        ->assertSee('“produce” is already on your walk. Keep it once.');
});

it('refuses a section name too long to be a heading', function () {
    aSettingsForm(['storeSectionOrder' => ['Produce', str_repeat('a', 61)]])
        ->call('save')
        ->assertHasErrors('storeSectionOrder.1')
        ->assertSee('Keep a section’s name to 60 characters or fewer.');
});

it('refuses a walk longer than any store', function () {
    aSettingsForm(['storeSectionOrder' => array_map(fn (int $n) => "Aisle {$n}", range(1, 41))])
        ->call('save')
        ->assertHasErrors('storeSectionOrder')
        ->assertSee('That is more sections than a store has. Keep it to 40.');
});

it('hands the grocery list the household’s walk', function () {
    aSettingsForm(['storeSectionOrder' => ['Produce', 'Meat']])->call('save')->assertHasNoErrors();

    expect(GrocerySectionOrder::fromSettings()->sort(['Bakery', 'Meat', 'Produce']))
        ->toBe(['Produce', 'Meat', 'Bakery']);
});

/*
|--------------------------------------------------------------------------
| What the new dials reach, and what they leave alone (MM-22)
|--------------------------------------------------------------------------
*/

it('says, when it saves, what changes on a plan already out', function () {
    // MM-4's promise is "the next plan", and it holds for every dinner. But
    // three things are worked out when a plan is read, not when it is made,
    // and the banner says so rather than promising otherwise: the cooks' names
    // (MM-4), the aisle order (MM-7) and the time a solo night is capped to
    // (MM-20).
    aSettingsForm()
        ->call('save')
        ->assertSee('The next plan uses these settings.')
        ->assertSee('Dinners already planned stay as they are until someone re-plans or re-rolls them.')
        ->assertSee('The cooks’ names, the aisle order and the time beside a solo night’s dinner change on them straight away.');
});

it('leaves the dinners already planned alone when the picker’s dials change', function () {
    theWeekIs();

    $chili = Recipe::factory()->create(['name' => 'Chili']);
    $plan = aPlannedWindowOf($chili);
    $before = $plan->nights->map(fn (PlanNight $night) => [$night->recipe_id, $night->cook, $night->time_budget])->all();

    aSettingsForm([
        'schedule' => aWeekOf(CookAssignment::Together, EffortTier::Workhorse30),
        'varietyLookbackDays' => '0',
        'partnerSoloEffortCap' => EffortTier::Project60->value,
        'freezerMealsOnSoloOrChaosNightsOnly' => false,
    ])->call('save')->assertHasNoErrors();

    expect($plan->refresh()->nights->map(fn (PlanNight $night) => [$night->recipe_id, $night->cook, $night->time_budget])->all())
        ->toBe($before);
});

it('re-sorts the list already out by the new walk, and keeps every tick', function () {
    theWeekIs();

    $tacos = Recipe::factory()->create(['name' => 'Tacos']);
    Ingredient::factory()->for($tacos, 'ingredientable')->named('Lettuce', 1, 'head')->create(['store_section' => 'Produce']);
    Ingredient::factory()->for($tacos, 'ingredientable')->named('Ground beef', 1, 'lb')->create(['store_section' => 'Meat']);

    $plan = aPlannedWindowOf($tacos);
    $builder = new GroceryListBuilder;

    // Alphabetical to start with, and the beef already crossed off.
    expect($builder->listFor($plan)->sectionNames())->toBe(['Meat', 'Produce']);
    $plan->groceryItems()->where('name', 'Ground beef')->firstOrFail()->check();
    $stamped = $plan->refresh()->grocery_list_changed_at;

    aSettingsForm(['storeSectionOrder' => ['Produce', 'Meat']])->call('save')->assertHasNoErrors();

    $list = (new GroceryListBuilder)->listFor($plan->refresh());

    expect($list->sectionNames())->toBe(['Produce', 'Meat'])
        ->and($list->lineFor('Ground beef', 'lb')->checked)->toBeTrue()
        ->and($list->lineFor('Lettuce', 'head')->checked)->toBeFalse()
        // Nothing to buy moved, so the after-the-shop warning has nothing new to say.
        ->and($plan->refresh()->grocery_list_changed_at?->toIso8601String())->toBe($stamped?->toIso8601String());
});

/*
|--------------------------------------------------------------------------
| MM-22 review: shapes the form never sends, and the limits it does
|--------------------------------------------------------------------------
*/

it('refuses a freezer rule that was left empty rather than reading it as yes', function () {
    HouseholdSettings::set(HouseholdSettings::KEY_FREEZER_MEALS_ON_SOLO_OR_CHAOS_NIGHTS_ONLY, false);

    aSettingsForm(['freezerMealsOnSoloOrChaosNightsOnly' => null])
        ->call('save')
        ->assertHasErrors('freezerMealsOnSoloOrChaosNightsOnly')
        ->assertSee('Nothing was saved.');

    expect(HouseholdSettings::freezerMealsOnSoloOrChaosNightsOnly())->toBeFalse();
});

it('keeps the freezer rule a JSON true when the box was never touched', function () {
    $this->seed(HouseholdDefaultsSeeder::class);

    Livewire::test(Settings::class)->call('save')->assertHasNoErrors();

    $stored = DB::table('settings')
        ->where('key', HouseholdSettings::KEY_FREEZER_MEALS_ON_SOLO_OR_CHAOS_NIGHTS_ONLY)
        ->value('value');

    expect(json_decode($stored, flags: JSON_THROW_ON_ERROR))->toBeTrue()
        ->and(Setting::read(HouseholdSettings::KEY_FREEZER_MEALS_ON_SOLO_OR_CHAOS_NIGHTS_ONLY))->toBeTrue();
});

it('turns a walk row that is not a name into an empty row instead of failing to draw', function () {
    // The form only ever posts strings. A hand-built request that posts a list
    // or an object must not reach Blade as one, or the page is a 500.
    Livewire::test(Settings::class)
        ->set('storeSectionOrder', ['Produce', 'Meat'])
        ->set('storeSectionOrder.1', ['Meat', 'Dairy'])
        ->assertOk()
        ->assertSet('storeSectionOrder', ['Produce', ''])
        ->call('save')
        ->assertHasNoErrors();

    expect(HouseholdSettings::storeSectionOrder())->toBe(['Produce']);
});

it('reads a walk posted as a keyed object as the list it should have been', function () {
    Livewire::test(Settings::class)
        ->set('storeSectionOrder', ['first' => 'Produce', 'then' => ['nested' => 'x'], 'last' => 'Dairy'])
        ->assertOk()
        ->assertSet('storeSectionOrder', ['Produce', '', 'Dairy'])
        ->call('save')
        ->assertHasNoErrors();

    expect(HouseholdSettings::storeSectionOrder())->toBe(['Produce', 'Dairy']);
});

it('reads a walk posted as a single string as no walk at all, and still draws', function () {
    Livewire::test(Settings::class)
        ->set('storeSectionOrder', 'Produce')
        ->assertOk()
        ->assertSet('storeSectionOrder', [])
        ->call('save')
        ->assertHasNoErrors();

    expect(HouseholdSettings::storeSectionOrder())->toBe([]);
});

it('ignores an Add for something that is not a name', function () {
    Livewire::test(Settings::class)
        ->set('storeSectionOrder', ['Produce'])
        ->call('addStoreSection', ['Dairy'])
        ->assertOk()
        ->assertSet('storeSectionOrder', ['Produce']);
});

it('adds sections only up to the forty a walk can hold, and says what was left off', function () {
    foreach (range(1, 45) as $n) {
        Ingredient::factory()->create(['store_section' => sprintf('Aisle %02d', $n)]);
    }

    Livewire::test(Settings::class)
        ->set('storeSectionOrder', ['Produce'])
        ->call('addEveryUnplacedSection')
        ->assertCount('storeSectionOrder', 40)
        ->assertSet('storeSectionOrder.39', 'Aisle 39')
        ->assertSee('A walk holds 40 sections, so 6 were left off. They still appear on the list, after your walk, A to Z.')
        // Full: neither kind of Add can push it past what saves.
        ->call('addStoreSection', 'Aisle 44')
        ->call('addStoreSection')
        ->assertCount('storeSectionOrder', 40)
        ->call('save')
        ->assertHasNoErrors();

    expect(HouseholdSettings::storeSectionOrder())->toHaveCount(40);
});

it('moves the time on a solo night with a dinner, and not on one nothing fitted', function () {
    // MM-20: the capped time is worked out on read. A night with a dinner shows
    // the new cap straight away; a night nothing fitted shows the time its
    // stored reason was judged against until a plan run tries it again.
    theWeekIs(cook: CookAssignment::Partner, timeBudget: EffortTier::Project60);
    HouseholdSettings::set(HouseholdSettings::KEY_COOK_NAMES, ['me' => 'Me', 'partner' => 'Milly']);

    // Only an hour-long recipe, so at a 15-minute cap nothing fits.
    $roast = Recipe::factory()->effort(EffortTier::Project60)->create(['name' => 'Roast']);
    $plan = (new MealPlanner)->planWindow();
    (new MealPlanner)->chooseMeal($plan->nights[0], $roast);

    aSettingsForm([
        'schedule' => aWeekOf(CookAssignment::Partner, EffortTier::Project60),
        'partnerSoloEffortCap' => EffortTier::Workhorse30->value,
    ])->call('save')->assertHasNoErrors();

    $picks = (new MealPlanner)->picksFor($plan->refresh());

    expect($picks[0]->mealName)->toBe('Roast')
        ->and($picks[0]->timeAvailable)->toBe(EffortTier::Workhorse30)
        ->and($picks[1]->selection)->toBe(NightSelection::NothingFits)
        ->and($picks[1]->timeAvailable)->toBe(EffortTier::Chaos15);
});

it('says what the low-stash level does now that it moves a project (MM-12)', function () {
    Livewire::test(Settings::class)
        ->assertSee('Flag a freezer meal as low when it drops to this many portions, and put the kitchen project that makes it on the next prep block that is planned. Zero means never.');
});
