<?php

use App\Enums\CookableBy;
use App\Enums\CookAssignment;
use App\Enums\EffortTier;
use App\Enums\ReminderKind;
use App\Models\BulkIngredient;
use App\Models\FreezerItem;
use App\Models\KitchenProject;
use App\Models\Plan;
use App\Models\PlanNight;
use App\Models\Recipe;
use App\Models\ReminderPost;
use App\Planning\MealPlanner;
use App\Reminders\DailyReminders;
use App\Reminders\Reminder;
use App\Settings\HouseholdSettings;
use App\Slack\SlackBot;
use Carbon\CarbonImmutable;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
 * The Slack reminders end to end (MM-13), with Slack faked: nothing goes to a real
 * channel. The week of Sunday 11 January 2026 in Toronto, with the starting settings:
 * shops Sunday 10:00 and Wednesday 5:30 pm, the prep block Monday 8:00–9:00 pm,
 * dinner at 6:00 pm, the dinner reminder at 3:00 pm, the prep reminder at 8:00 am.
 *
 * Sunday's shop is planned: Beef Bulgogi on Monday, Frozen minestrone (24-hour thaw)
 * on Tuesday, Chili (24-hour bean soak) on Wednesday. Monday's prep reminder carries
 * the thaw, and Tuesday's the soak.
 */

beforeEach(function () {
    theKitchenClockSays('2026-01-11 08:00');
    theWeekIs();
    HouseholdSettings::set(HouseholdSettings::KEY_COOK_NAMES, ['me' => 'Adrian', 'partner' => 'Milly']);

    slackIsSetUp();
    postPlanSlackAnswers(['ok' => true, 'ts' => '1768250000.000100']);
});

afterEach(fn () => Carbon::setTestNow());

/**
 * Sunday's shop planned with the three dinners above, and a soup project that has
 * never been made, which planning puts on Monday's prep block.
 */
function theRemindersWeek(): Plan
{
    $chili = Recipe::factory()->create([
        'name' => 'Chili',
        'cookable_by' => CookableBy::Both,
        'effort_tier' => EffortTier::Workhorse30,
        'kid_off_ramp' => 'Keep a bowl back before the chili powder.',
    ]);
    $chili->prepSteps()->create(['description' => 'Soak the beans', 'lead_time_hours' => 24, 'position' => 0]);
    $chili->prepSteps()->create(['description' => 'Dice the onions', 'lead_time_hours' => 0, 'position' => 1]);

    $bulgogi = Recipe::factory()->create([
        'name' => 'Beef Bulgogi',
        'cookable_by' => CookableBy::Both,
        'effort_tier' => EffortTier::Workhorse30,
        'kid_off_ramp' => 'Plain rice and beef, no sauce.',
    ]);

    $soup = FreezerItem::factory()->create([
        'name' => 'Frozen minestrone',
        'portions_left' => 3,
        'thaw_lead_time_hours' => 24,
        'kid_off_ramp' => 'Strain a portion so it is mostly pasta.',
    ]);

    KitchenProject::factory()->producing($soup, 6)->create([
        'name' => 'Big batch minestrone',
        'every_days' => 21,
        'last_done_on' => null,
    ]);

    return aPlannedWindowOf($bulgogi, $soup, $chili);
}

/**
 * @return array{0: int, 1: string}
 */
function remindRun(array $arguments = []): array
{
    $status = Artisan::call('milly:remind', $arguments);

    return [$status, Artisan::output()];
}

/**
 * @return array<int, string> every text sent to Slack, as sent
 */
function slackTexts(): array
{
    return Http::recorded(fn (Request $request) => $request->url() === SlackBot::ENDPOINT)
        ->map(fn (array $pair) => $pair[0]->data()['text'])
        ->values()
        ->all();
}

it('sends the soak the morning of the day before the chili, and not a minute early', function () {
    theRemindersWeek();

    theKitchenClockSays('2026-01-13 07:59');
    remindRun();
    expect(slackTexts())->toBe([]);

    theKitchenClockSays('2026-01-13 08:00');
    [$status, $output] = remindRun();

    expect($status)->toBe(0)
        ->and($output)->toContain('Sent the prep reminder for Tue 13 Jan to '.POST_CHANNEL)
        ->and(slackTexts())->toBe([
            "Prep to start, Tue 13 Jan\n"
            .'• Soak the beans — Start by 6:00 pm today · for Chili tomorrow',
        ]);
});

it('sends the thaw the day before the freezer meal, by dinner time the night before', function () {
    theRemindersWeek();

    theKitchenClockSays('2026-01-12 08:00');
    remindRun();

    expect(slackTexts())->toBe([
        "Prep to start, Mon 12 Jan\n"
        .'• Move Frozen minestrone from the freezer to the fridge — Start by 6:00 pm today · for dinner tomorrow',
    ]);
});

it('sends nothing for a day with nothing to start, and says why when asked', function () {
    theRemindersWeek();

    // Wednesday: the chili's soak was Tuesday's, and nothing comes after it.
    theKitchenClockSays('2026-01-14 08:00');
    [$status, $output] = remindRun(['-v' => true]);

    expect($status)->toBe(0)
        ->and(slackTexts())->toBe([])
        ->and($output)->toContain('Nothing to send for the prep reminder for Wed 14 Jan: nothing to start between 8:00 am Wed 14 Jan and 8:00 am Thu 15 Jan')
        ->and(ReminderPost::count())->toBe(0);
});

it('sends tonight’s dinner at the reminder time, with the cook, the time and the kid off-ramp', function () {
    theRemindersWeek();

    theKitchenClockSays('2026-01-12 14:59');
    remindRun();
    expect(collect(slackTexts())->filter(fn ($text) => str_starts_with($text, 'Tonight')))->toBeEmpty();

    theKitchenClockSays('2026-01-12 15:00');
    remindRun();

    expect(collect(slackTexts())->last())->toBe(
        "Tonight, Mon 12 Jan: Beef Bulgogi\n"
        ."Cooking: Together · 30-min workhorse\n"
        .'Kids: Plain rice and beef, no sauce.'
    );
});

it('sends each reminder once, however often the scheduler runs', function () {
    theRemindersWeek();

    foreach (['15:00', '15:01', '15:02'] as $time) {
        theKitchenClockSays('2026-01-13 '.$time);
        [$status] = remindRun();
        expect($status)->toBe(0);
    }

    $texts = slackTexts();

    // The prep reminder (due since 8:00 am, sent late at 3:00 pm) and the dinner, once each.
    expect($texts)->toHaveCount(2)
        ->and($texts[0])->toStartWith('Prep to start, Tue 13 Jan')
        ->and($texts[1])->toStartWith('Tonight, Tue 13 Jan: Frozen minestrone (from the freezer)')
        ->and(ReminderPost::query()->whereNotNull('posted_at')->count())->toBe(2);
});

it('refuses a run that finds the reminder claimed by another still on its way', function () {
    theRemindersWeek();
    theKitchenClockSays('2026-01-13 15:00');
    ReminderPost::factory()->create(['kind' => 'dinner', 'day' => '2026-01-13', 'claimed_at' => now()]);
    ReminderPost::factory()->posted()->create(['kind' => 'prep', 'day' => '2026-01-13']);

    [$status, $output] = remindRun();

    expect($status)->toBe(1)
        ->and($output)->toContain('The dinner reminder for Tue 13 Jan is already under way')
        ->and(slackTexts())->toBe([]);
});

it('reads tonight on the kitchen clock, when it is already tomorrow in UTC', function () {
    theRemindersWeek();
    HouseholdSettings::set(HouseholdSettings::KEY_DINNER_TIME, '20:00');
    HouseholdSettings::set(HouseholdSettings::KEY_DAILY_DINNER_REMINDER_TIME, '19:30');
    ReminderPost::factory()->posted()->create(['kind' => 'prep', 'day' => '2026-01-13']);

    // 00:30 UTC on Wednesday is 7:30 pm on Tuesday in Toronto.
    Carbon::setTestNow(Carbon::parse('2026-01-14 00:30', 'UTC'));
    remindRun();

    expect(slackTexts())->toHaveCount(1)
        ->and(slackTexts()[0])->toStartWith('Tonight, Tue 13 Jan: Frozen minestrone (from the freezer)');
});

it('says when tonight is a night off, when nothing fits, and when nothing is planned', function () {
    $plan = theRemindersWeek();
    $planner = new MealPlanner;
    $planner->setOverride(theNight($plan, 0), cook: CookAssignment::Nobody, note: 'Out for dinner');
    theNight($plan, 1)->forceFill(['selection' => 'nothing_fits', 'freezer_item_id' => null, 'holds_freezer_portion' => false])->save();

    theKitchenClockSays('2026-01-12 15:00');
    remindRun(['--kind' => 'dinner', '--date' => '2026-01-12']);
    remindRun(['--kind' => 'dinner', '--date' => '2026-01-13']);
    // Thursday belongs to Wednesday's shop, which nobody has planned.
    remindRun(['--kind' => 'dinner', '--date' => '2026-01-15']);

    [$nightOff, $nothingFits, $unplanned] = slackTexts();

    expect($nightOff)->toBe('Tonight, Mon 12 Jan: Nobody cooking — Out for dinner')
        ->and($nothingFits)->toStartWith("Tonight, Tue 13 Jan: Nothing fits\nCooking: Together · 30-min workhorse")
        ->and($nothingFits)->toContain('Add something that fits, or put a dinner on by hand: '.POST_LINK)
        ->and($unplanned)->toBe("Tonight, Thu 15 Jan: nothing is planned yet.\nThe plan: ".POST_LINK."\n(Opens on home wifi, not on mobile data.)")
        // Saying so planned nothing.
        ->and(Plan::query()->where('shopping_date', '2026-01-14')->exists())->toBeFalse();
});

it('carries the raw-split note the plan page shows, apart from the household’s reason', function () {
    $beef = BulkIngredient::factory()->create(['name' => 'Ground beef', 'fridge_life_days' => 3]);
    $bulgogi = Recipe::factory()->create(['name' => 'Beef Bulgogi', 'cookable_by' => CookableBy::Both, 'effort_tier' => EffortTier::Workhorse30, 'kid_off_ramp' => null]);
    $tacos = Recipe::factory()->create(['name' => 'White Boy Tacos', 'cookable_by' => CookableBy::Both, 'effort_tier' => EffortTier::Workhorse30, 'kid_off_ramp' => null]);
    $bulgogi->bulkIngredients()->attach($beef);
    $tacos->bulkIngredients()->attach($beef);
    $plan = aPlannedWindowOf($bulgogi, $tacos);
    (new MealPlanner)->setOverride(theNight($plan, 0), cook: CookAssignment::Me, note: 'Milly is at book club');

    remindRun(['--kind' => 'dinner', '--date' => '2026-01-12']);

    expect(slackTexts()[0])->toBe(
        "Tonight, Mon 12 Jan: Beef Bulgogi\n"
        ."Cooking: Adrian · 30-min workhorse\n"
        ."Ground beef: use half, put the rest back raw for White Boy Tacos on Tue 13 Jan.\n"
        .'Just this date: Milly is at book club'
    );
});

it('sends the thaw for the frozen half of a raw split in the prep reminder the day before', function () {
    // MM-27: MM-11's "Thaw it the night before" used to reach Slack only in that
    // night's own dinner reminder, too late to do it.
    $beef = BulkIngredient::factory()->create(['name' => 'Ground beef', 'fridge_life_days' => 2]);
    $bulgogi = Recipe::factory()->create(['name' => 'Beef Bulgogi', 'cookable_by' => CookableBy::Both, 'effort_tier' => EffortTier::Workhorse30]);
    $soup = Recipe::factory()->create(['name' => 'Lentil soup', 'cookable_by' => CookableBy::Both, 'effort_tier' => EffortTier::Workhorse30]);
    $tacos = Recipe::factory()->create(['name' => 'White Boy Tacos', 'cookable_by' => CookableBy::Both, 'effort_tier' => EffortTier::Workhorse30]);
    $bulgogi->bulkIngredients()->attach($beef);
    $tacos->bulkIngredients()->attach($beef);
    aPlannedWindowOf($bulgogi, $soup, $tacos);

    theKitchenClockSays('2026-01-12 08:00');
    remindRun();
    expect(slackTexts())->toBe([]);

    theKitchenClockSays('2026-01-13 08:00');
    remindRun();

    expect(slackTexts())->toBe([
        "Prep to start, Tue 13 Jan\n"
        .'• Ground beef: move the frozen half from the freezer to the fridge — Start by 6:00 pm today · for White Boy Tacos tomorrow',
    ]);
});

it('reminds at the shop’s time what the list buys for, projects included', function () {
    theRemindersWeek();

    theKitchenClockSays('2026-01-11 09:59');
    remindRun();
    expect(collect(slackTexts())->filter(fn ($text) => str_starts_with($text, 'Shopping')))->toBeEmpty();

    theKitchenClockSays('2026-01-11 10:00');
    remindRun();

    expect(collect(slackTexts())->last())->toBe(
        "Shopping now, 10:00 am: the list for Mon 12 Jan to Wed 14 Jan, 3 nights\n"
        ."It also buys for the prep block on Mon 12 Jan: Big batch minestrone\n"
        .'The list and its ticks: '.POST_LINK."\n"
        .'(Opens on home wifi, not on mobile data.)'
    );
});

it('reminds at the prep block what is on it, and the freezer meal running low', function () {
    theRemindersWeek();
    FreezerItem::query()->where('name', 'Frozen minestrone')->update(['portions_left' => 1]);

    theKitchenClockSays('2026-01-12 19:59');
    remindRun();
    expect(collect(slackTexts())->filter(fn ($text) => str_starts_with($text, 'Prep block')))->toBeEmpty();

    theKitchenClockSays('2026-01-12 20:00');
    remindRun();

    expect(collect(slackTexts())->last())->toBe(
        "Prep block now, 8:00–9:00 pm\n"
        ."On it:\n"
        ."• Big batch minestrone — Never done before. Makes 6 portions of Frozen minestrone\n"
        .'Mark each one done on the plan once it is made: '.POST_LINK."\n"
        ."(Opens on home wifi, not on mobile data.)\n"
        ."Freezer stash running low:\n"
        .'• Frozen minestrone — 1 portion. Big batch minestrone is on this block.'
    );

    // After the block it is no use, so a run that was off sends nothing.
    ReminderPost::query()->where('kind', 'prep_block')->delete();
    theKitchenClockSays('2026-01-12 21:00');
    $before = count(slackTexts());
    remindRun();
    expect(collect(slackTexts())->slice($before)->filter(fn ($text) => str_starts_with($text, 'Prep block')))->toBeEmpty();
});

it('gives the reminder back when Slack refuses it, and the next minute sends it', function () {
    theRemindersWeek();
    $sent = slackAnswersInTurn(['ok' => false, 'error' => 'not_in_channel']);

    theKitchenClockSays('2026-01-13 08:00');
    [$status, $output] = remindRun();

    expect($status)->toBe(1)
        ->and($output)->toContain('The bot is not in that channel')
        ->and(ReminderPost::for(ReminderKind::Prep, aDate('2026-01-13'))->claimed_at)->toBeNull();

    theKitchenClockSays('2026-01-13 08:01');
    [$status] = remindRun();

    expect($status)->toBe(0)
        ->and(iterator_to_array($sent))->toHaveCount(2)
        ->and(ReminderPost::for(ReminderKind::Prep, aDate('2026-01-13'))->isPosted())->toBeTrue();
});

it('gives the reminder back when the connection was never made', function () {
    theRemindersWeek();
    slackAnswersInTurn(aTransportFailure(ConnectException::class, 'cURL error 6: Could not resolve host: slack.com'));

    theKitchenClockSays('2026-01-13 08:00');
    [, $output] = remindRun();

    expect($output)->toContain('Could not reach Slack, so the prep reminder for Tue 13 Jan was not posted')
        ->and(ReminderPost::for(ReminderKind::Prep, aDate('2026-01-13'))->claimed_at)->toBeNull();
});

it('keeps a reminder Slack never answered, names --resend, and sends it again only after a yes', function () {
    theRemindersWeek();
    slackAnswersInTurn(aTransportFailure(RequestException::class, 'cURL error 28: Operation timed out after 15000 milliseconds'));

    theKitchenClockSays('2026-01-13 08:00');
    [$status, $output] = remindRun();

    expect($status)->toBe(1)
        ->and($output)->toContain('may or may not have been posted')
        ->and($output)->toContain('milly:remind --kind=prep --date=2026-01-13 --resend (it asks before it sends)');

    // The next minutes do not send it on a guess.
    theKitchenClockSays('2026-01-13 08:05');
    [$status, $output] = remindRun();
    expect($status)->toBe(1)
        ->and($output)->toContain('Slack never confirmed it');

    $this->artisan('milly:remind', ['--kind' => 'prep', '--date' => '2026-01-13', '--resend' => true])
        ->expectsConfirmation('Is the reminder missing from the channel, so it should be sent again?', 'no')
        ->expectsOutputToContain('Nothing was sent.')
        ->assertExitCode(0);

    $this->artisan('milly:remind', ['--kind' => 'prep', '--date' => '2026-01-13', '--resend' => true])
        ->expectsConfirmation('Is the reminder missing from the channel, so it should be sent again?', 'yes')
        ->expectsOutputToContain('Sent the prep reminder for Tue 13 Jan')
        ->assertExitCode(0);

    // A confirmed reminder is never re-sent.
    $this->artisan('milly:remind', ['--kind' => 'prep', '--date' => '2026-01-13', '--resend' => true])
        ->expectsOutputToContain('Slack confirmed it, so it is not sent again')
        ->assertExitCode(1);
});

it('claims and sends nothing while Slack is not set up', function () {
    theRemindersWeek();
    config(['services.slack.notifications.bot_user_oauth_token' => 'xoxb-replace-with-real-bot-token']);

    theKitchenClockSays('2026-01-13 08:00');
    [$status, $output] = remindRun();

    expect($status)->toBe(1)
        ->and($output)->toContain('still the placeholder')
        ->and(ReminderPost::count())->toBe(0)
        ->and(slackTexts())->toBe([]);
});

it('refuses a --kind or a --date it cannot read, and a reminder the day does not have', function () {
    [$status, $output] = remindRun(['--kind' => 'lunch', '--date' => '2026-01-13']);
    expect($status)->toBe(1)->and($output)->toContain('--kind is one of prep, shop, prep_block, dinner. "lunch" is not one.');

    [$status, $output] = remindRun(['--kind' => 'dinner', '--date' => 'tomorrow']);
    expect($status)->toBe(1)->and($output)->toContain('--date takes a date written YYYY-MM-DD');

    [$status, $output] = remindRun(['--kind' => 'shop', '--date' => '2026-01-13']);
    expect($status)->toBe(1)->and($output)->toContain('There is no shopping reminder on Tue 13 Jan: it is not a shopping day.');

    [$status, $output] = remindRun(['--resend' => true]);
    expect($status)->toBe(1)->and($output)->toContain('--resend needs the reminder it is for');

    expect(slackTexts())->toBe([]);
});

it('prints what is due with --dry-run, and claims and sends nothing', function () {
    theRemindersWeek();
    config(['services.slack.notifications.bot_user_oauth_token' => '']);

    theKitchenClockSays('2026-01-13 15:00');
    [$status, $output] = remindRun(['--dry-run' => true]);

    expect($status)->toBe(0)
        ->and($output)->toContain('Preview. Nothing was sent and nothing was claimed.')
        ->and($output)->toContain('• Soak the beans — Start by 6:00 pm today · for Chili tomorrow')
        ->and($output)->toContain('Tonight, Tue 13 Jan: Frozen minestrone (from the freezer)')
        ->and(ReminderPost::count())->toBe(0)
        ->and(slackTexts())->toBe([]);
});

it('sends the reminders to the channel saved on the Settings page (MM-31)', function () {
    theRemindersWeek();
    HouseholdSettings::set(HouseholdSettings::KEY_SLACK_CHANNEL, '#dinner-crew');

    theKitchenClockSays('2026-01-12 15:00');
    [$status, $output] = remindRun(['--kind' => 'dinner', '--date' => '2026-01-12']);

    expect($status)->toBe(0)
        ->and($output)->toContain('to #dinner-crew');

    Http::assertSent(fn (Request $request) => $request->url() === SlackBot::ENDPOINT
        && $request['channel'] === '#dinner-crew'
        && str_starts_with($request['text'], 'Tonight, Mon 12 Jan'));
    Http::assertNotSent(fn (Request $request) => $request['channel'] === POST_CHANNEL);
});

it('reads the reminder times from Settings', function () {
    theRemindersWeek();
    HouseholdSettings::set(HouseholdSettings::KEY_PREP_REMINDER_TIME, '06:30');

    theKitchenClockSays('2026-01-13 06:29');
    remindRun();
    expect(slackTexts())->toBe([]);

    theKitchenClockSays('2026-01-13 06:30');
    remindRun();
    expect(slackTexts())->toHaveCount(1);
});

it('is scheduled every minute, apart from the post, so the times are read live', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains((string) $event->command, 'milly:remind'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('* * * * *')
        ->and($events->first()->withoutOverlapping)->toBeTrue()
        ->and($events->first()->expiresAt)->toBe(5);

    Artisan::call('schedule:list');

    expect(Artisan::output())->toContain('milly:remind');
});

/*
 * The seven-day preview (milly:reminders).
 */

it('lists the next 7 days of reminders, with the soak and the thaw, and sends nothing', function () {
    theRemindersWeek();
    $plans = Plan::count();
    $nights = PlanNight::count();

    theKitchenClockSays('2026-01-11 09:00');
    $status = Artisan::call('milly:reminders');
    $output = Artisan::output();

    expect($status)->toBe(0)
        ->and($output)->toContain('Reminders for Sun 11 Jan to Sat 17 Jan')
        ->and($output)->toContain('Nothing was sent, claimed or planned.')
        ->and($output)->toContain('Monday 12 January')
        ->and($output)->toContain('• Move Frozen minestrone from the freezer to the fridge — Start by 6:00 pm today · for dinner tomorrow')
        ->and($output)->toContain('• Soak the beans — Start by 6:00 pm today · for Chili tomorrow')
        ->and($output)->toContain('Tonight, Wed 14 Jan: Chili')
        ->and($output)->toContain('Prep block now, 8:00–9:00 pm')
        ->and($output)->toContain('Shopping now, 5:30 pm')
        ->and($output)->toContain('Saturday 17 January')
        ->and($output)->not->toContain('Sunday 18 January')
        // 8:00 am today has gone by with nothing to send; 10:00 is still ahead.
        ->and($output)->toContain('8:00 am  Prep reminder — not sent: nothing to start')
        ->and($output)->toContain('10:00 am  Shopping reminder — goes out then, or late until midnight');

    // Read only: nothing sent, claimed or planned.
    expect(slackTexts())->toBe([])
        ->and(ReminderPost::count())->toBe(0)
        ->and(Plan::count())->toBe($plans)
        ->and(PlanNight::count())->toBe($nights);
});

it('says the same all week whether or not a recipe says how to cook it (MM-50)', function () {
    theRemindersWeek();
    theKitchenClockSays('2026-01-11 09:00');
    Artisan::call('milly:reminders');
    $before = Artisan::output();

    Recipe::query()->where('name', 'Chili')->sole()->update(['cook_steps' => ['Simmer it overnight.', 'Thaw the stock 24 hours ahead.']]);
    Artisan::call('milly:reminders');

    expect($before)->toContain('Soak the beans')
        ->and(Artisan::output())->toBe($before);
});

it('writes nothing at all while it lists the week', function () {
    theRemindersWeek();
    $writes = [];
    DB::listen(function ($query) use (&$writes) {
        if (preg_match('/^\s*(insert|update|delete|replace)/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });

    Artisan::call('milly:reminders');

    expect($writes)->toBe([]);
});

it('says in the preview what has been sent, and what Slack never confirmed', function () {
    theRemindersWeek();
    theKitchenClockSays('2026-01-13 15:30');
    ReminderPost::factory()->create(['kind' => 'prep', 'day' => '2026-01-13', 'claimed_at' => now()->subHours(7), 'posted_at' => now()->subHours(7)]);
    ReminderPost::factory()->create(['kind' => 'dinner', 'day' => '2026-01-13', 'claimed_at' => now()->subMinutes(30)]);

    Artisan::call('milly:reminders');
    $output = Artisan::output();

    expect($output)->toContain('8:00 am  Prep reminder — sent at 8:30 am')
        // Its text is in the channel; the preview does not compose it again.
        ->and($output)->not->toContain('Prep to start, Tue 13 Jan')
        ->and($output)->toContain('3:00 pm  Dinner reminder — started, and Slack never confirmed it; after looking in the channel: docker compose exec app php artisan milly:remind --kind=dinner --date=2026-01-13 --resend');
});

it('sends at each time exactly what the preview listed for it', function () {
    theRemindersWeek();
    theKitchenClockSays('2026-01-11 07:00');

    // What the preview says, from the code it calls, for the whole week.
    $week = DailyReminders::fromSettings()->week(CarbonImmutable::now());
    expect(collect($week)->reject->isSkipped())->not->toBeEmpty();

    foreach ($week as $reminder) {
        /** @var Reminder $reminder */
        $before = count(slackTexts());

        // A minute early: nothing.
        Carbon::setTestNow(Carbon::instance($reminder->slot->from->subMinute()));
        remindRun();

        // Its own time: exactly the preview's text, or nothing when it was skipped.
        Carbon::setTestNow(Carbon::instance($reminder->slot->from));
        remindRun();

        $sentNow = array_slice(slackTexts(), $before);

        expect($sentNow)->toBe($reminder->isSkipped() ? [] : [SlackBot::prepare($reminder->text)], $reminder->slot->key());
    }

    expect(ReminderPost::query()->whereNotNull('posted_at')->count())
        ->toBe(collect($week)->reject->isSkipped()->count());
});

/*
 * MM-13 review, B1: every start lands in a prep reminder that was sent, across a
 * changed prep reminder time and a missed day. Each sent prep reminder records how
 * far it covered (`reminder_posts.covers_until`), and the next one starts there.
 */

it('still sends the 6:00 pm soak when the prep reminder moves from 8:00 am to 8:00 pm after a send', function () {
    theRemindersWeek();

    // Monday 8:00 am covers Monday 8:00 am to Tuesday 8:00 am: the thaw.
    theKitchenClockSays('2026-01-12 08:00');
    remindRun();
    expect(slackTexts())->toHaveCount(1);

    // Then the household moves the reminder to the evening.
    HouseholdSettings::set(HouseholdSettings::KEY_PREP_REMINDER_TIME, '20:00');

    theKitchenClockSays('2026-01-13 08:00');
    remindRun();
    expect(slackTexts())->toHaveCount(1);

    // Tuesday's starts from where Monday's stopped, so the soak (Tuesday 6:00 pm) is in
    // it, and it says the soak is already late.
    theKitchenClockSays('2026-01-13 20:00');
    remindRun();

    expect(slackTexts())->toHaveCount(2)
        ->and(slackTexts()[1])->toBe(
            "Prep to start, Tue 13 Jan\n"
            .'• Soak the beans — Overdue: it should have started by 6:00 pm today · for Chili tomorrow'
        );
});

it('does not send the soak twice when the prep reminder moves from 8:00 pm to 8:00 am', function () {
    theRemindersWeek();
    HouseholdSettings::set(HouseholdSettings::KEY_PREP_REMINDER_TIME, '20:00');

    // Monday 8:00 pm covers Monday 8:00 pm to Tuesday 8:00 pm: the soak.
    theKitchenClockSays('2026-01-12 20:00');
    remindRun();

    HouseholdSettings::set(HouseholdSettings::KEY_PREP_REMINDER_TIME, '08:00');

    // Tuesday 8:00 am starts at Tuesday 8:00 pm, where Monday's stopped: nothing new.
    theKitchenClockSays('2026-01-13 08:00');
    [, $output] = remindRun(['-v' => true]);

    $soaks = collect(slackTexts())->filter(fn ($text) => str_contains($text, 'Soak the beans'));

    expect($soaks)->toHaveCount(1)
        ->and($output)->toContain('Nothing to send for the prep reminder for Tue 13 Jan: nothing to start between 8:00 pm Tue 13 Jan and 8:00 am Wed 14 Jan');
});

it('still sends an early-morning start after a missed day', function () {
    theRemindersWeek();
    // A 12-hour soak: Wednesday's 6:00 pm chili needs it started at 6:00 am Wednesday,
    // which is Tuesday's prep reminder's to say.
    Recipe::query()->firstWhere('name', 'Chili')->prepSteps()->where('lead_time_hours', 24)->update(['lead_time_hours' => 12]);

    theKitchenClockSays('2026-01-12 08:00');
    remindRun();

    // The machine is off all Tuesday. Wednesday's reminder starts where Monday's
    // stopped, so the 6:00 am start is in it, late.
    theKitchenClockSays('2026-01-14 08:00');
    remindRun();

    expect(slackTexts())->toHaveCount(2)
        ->and(slackTexts()[1])->toBe(
            "Prep to start, Wed 14 Jan\n"
            .'• Soak the beans — Overdue: it should have started by 6:00 am today · for Chili tonight'
        );
});

it('leaves out a start whose dinner has gone by, however long the machine was off', function () {
    theRemindersWeek();

    theKitchenClockSays('2026-01-11 08:00');
    remindRun();

    // Off from Sunday until Thursday: the thaw (Tuesday's dinner) and the soak
    // (Wednesday's) are for dinners already eaten, so Thursday says nothing about them.
    theKitchenClockSays('2026-01-15 08:00');
    remindRun();

    expect(collect(slackTexts())->filter(fn ($text) => str_starts_with($text, 'Prep to start, Thu')))->toBeEmpty();
});

it('records how far each sent prep reminder covered', function () {
    theRemindersWeek();

    theKitchenClockSays('2026-01-12 08:00');
    remindRun();

    $record = ReminderPost::for(ReminderKind::Prep, aDate('2026-01-12'));

    expect($record->covers_until->setTimezone('America/Toronto')->format('D j M H:i'))->toBe('Tue 13 Jan 08:00');
});

it('says so when the shopping reminder goes out late', function () {
    theRemindersWeek();

    // The machine was off at 10:00 and comes back in the evening.
    theKitchenClockSays('2026-01-11 22:00');
    remindRun();

    $shop = collect(slackTexts())->first(fn ($text) => str_starts_with($text, 'Shopping'));

    expect($shop)->toStartWith('Shopping today, 10:00 am — this reminder is late: the list for Mon 12 Jan to Wed 14 Jan, 3 nights');
});

it('sends the short form once when Slack says a reminder is too long, rather than retrying every minute', function () {
    theRemindersWeek();
    $sent = slackAnswersInTurn(['ok' => false, 'error' => 'msg_too_long']);

    theKitchenClockSays('2026-01-13 08:00');
    [$status] = remindRun();

    expect($status)->toBe(0)
        ->and(iterator_to_array($sent))->toHaveCount(2)
        ->and($sent[1])->toBe(
            "Prep to start, Tue 13 Jan\n\n"
            .'The rest of this post did not fit in one Slack message. Everything is on the plan: '.POST_LINK."\n"
            .'(Opens on home wifi, not on mobile data.)'
        )
        ->and(ReminderPost::for(ReminderKind::Prep, aDate('2026-01-13'))->isPosted())->toBeTrue();

    theKitchenClockSays('2026-01-13 08:01');
    remindRun();

    expect(iterator_to_array($sent))->toHaveCount(2);
});
