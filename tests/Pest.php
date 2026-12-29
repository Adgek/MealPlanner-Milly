<?php

use App\Enums\CookableBy;
use App\Enums\CookAssignment;
use App\Enums\EffortTier;
use App\Enums\Healthiness;
use App\Enums\Weekday;
use App\Grocery\GroceryListBuilder;
use App\Grocery\GroceryListUpdate;
use App\Grocery\IngredientNeed;
use App\Models\CookScheduleNight;
use App\Models\FreezerItem;
use App\Models\Plan;
use App\Models\PlanNight;
use App\Models\Recipe;
use App\Models\ShoppingDayPost;
use App\Planning\BulkPack;
use App\Planning\CalendarDate;
use App\Planning\FreezerOption;
use App\Planning\MealPlanner;
use App\Planning\NightBrief;
use App\Planning\NothingFitsReason;
use App\Planning\Pick;
use App\Planning\PlannedMeal;
use App\Planning\PlanningRules;
use App\Planning\RecipeOption;
use App\Planning\ShoppingCalendar;
use App\Planning\UnhealthyNights;
use App\Planning\WeeklyCookSchedule;
use App\Slack\SlackBot;
use Carbon\CarbonImmutable;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Promise\Create;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test suites
|--------------------------------------------------------------------------
|
| Feature tests boot the app and run against the real MySQL test database
| (see phpunit.xml). RefreshDatabase migrates it before each test, so the
| suite also proves the migrations still apply cleanly.
|
| Unit tests get neither the framework nor a database. Planning logic
| (MM-6, MM-7) belongs there: see AGENTS.md.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    // Keeps `test` independent of `build`; the asset manifest is the build's job.
    ->beforeEach(fn () => $this->withoutVite())
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Planning builders (MM-6)
|--------------------------------------------------------------------------
|
| The picker works with plain values rather than models, so its unit tests
| need no factories — just these, to keep each test down to the one rule it
| is about. Defaults are deliberately boring: a both-tagged 30-minute recipe
| on a together night, which every rule then varies one piece of.
|
| None of this touches the database or boots the framework.
|
*/

/**
 * A calendar date, the way the planner carries one.
 */
function aDate(string $date): CarbonImmutable
{
    return CalendarDate::parse($date);
}

function aRecipe(
    int $id,
    CookableBy $cookableBy = CookableBy::Both,
    EffortTier $effort = EffortTier::Workhorse30,
    ?string $lastCookedOn = null,
    ?string $name = null,
    array $packs = [],
    ?Healthiness $healthiness = null,
): RecipeOption {
    return new RecipeOption(
        id: $id,
        name: $name ?? "Recipe {$id}",
        cookableBy: $cookableBy,
        effortTier: $effort,
        lastCookedOn: $lastCookedOn === null ? null : CarbonImmutable::parse($lastCookedOn),
        bulkPacks: $packs,
        healthiness: $healthiness,
    );
}

/**
 * A bulk pack (MM-11): ground beef, keeping two days raw, unless a test says otherwise.
 */
function aPack(int $id = 1, string $name = 'Ground beef', int $fridgeLifeDays = 2): BulkPack
{
    return new BulkPack(id: $id, name: $name, fridgeLifeDays: $fridgeLifeDays);
}

/**
 * A recipe on a night of the window, as the pairing rule reads one (MM-11).
 */
function onNight(string $date, RecipeOption $recipe): PlannedMeal
{
    return new PlannedMeal(CarbonImmutable::parse($date), $recipe);
}

/**
 * The nights that hold an unhealthy dinner (MM-48).
 */
function unhealthyOn(string ...$dates): UnhealthyNights
{
    return new UnhealthyNights(array_map(aDate(...), $dates));
}

/**
 * @param  string|array<int, string>|null  $spentOn  the night, or nights, a portion is held for
 */
function aFreezerMeal(int $id, int $portionsLeft = 2, ?string $name = null, string|array|null $spentOn = null): FreezerOption
{
    return new FreezerOption(
        id: $id,
        name: $name ?? "Freezer meal {$id}",
        portionsLeft: $portionsLeft,
        spentOn: array_map(fn (string $date) => CarbonImmutable::parse($date), (array) ($spentOn ?? [])),
    );
}

function aNight(
    string $date,
    CookAssignment $cook = CookAssignment::Together,
    EffortTier $timeBudget = EffortTier::Workhorse30,
    bool $overridesSchedule = false,
    ?string $note = null,
): NightBrief {
    return new NightBrief(
        date: CarbonImmutable::parse($date),
        cook: $cook,
        timeBudget: $timeBudget,
        overridesSchedule: $overridesSchedule,
        note: $note,
    );
}

/**
 * Everything a pick has to say, rendered with the enums' own labels.
 *
 * A unit test has no Settings to read the household's cook names out of, which is
 * exactly the point: Pick::explain() asks its caller what to call the cook, so
 * here the caller answers with the enum. Anything a person reads passes
 * HouseholdSettings::cookLabel(...) instead.
 */
function theReasonFor(Pick $pick): ?string
{
    return $pick->explain(fn (CookAssignment $cook) => $cook->label());
}

/**
 * A "nothing fits" reason, for the tests that only care that there is one.
 */
function aNothingFitsReason(
    CookAssignment $cook = CookAssignment::Together,
    EffortTier $timeAvailable = EffortTier::Workhorse30,
): NothingFitsReason {
    return new NothingFitsReason(
        cook: $cook,
        timeAvailable: $timeAvailable,
        cappedFrom: null,
        recipesInVault: 0,
        ruledOutByCook: 0,
        ruledOutByTime: 0,
        recipesTaken: 0,
        freezerInStash: 0,
        freezerAllowed: false,
        freezerEmpty: 0,
        freezerTaken: 0,
    );
}

/**
 * The household's starting rules, with any of them changed for one test.
 */
function theRules(
    EffortTier $partnerSoloEffortCap = EffortTier::Chaos15,
    int $varietyLookbackDays = 21,
    bool $freezerMealsOnSoloOrChaosNightsOnly = true,
    int $rawSplitPreference = 10,
    int $unhealthyDinnersInARow = 1,
): PlanningRules {
    return new PlanningRules(
        partnerSoloEffortCap: $partnerSoloEffortCap,
        varietyLookbackDays: $varietyLookbackDays,
        freezerMealsOnSoloOrChaosNightsOnly: $freezerMealsOnSoloOrChaosNightsOnly,
        rawSplitPreference: $rawSplitPreference,
        unhealthyDinnersInARow: $unhealthyDinnersInARow,
    );
}

/**
 * A whole week of the same night, with named weekdays changed.
 *
 * @param  array<string, array{0: CookAssignment, 1: EffortTier}>  $changed  keyed by weekday value
 */
function aWeek(
    array $changed = [],
    CookAssignment $cook = CookAssignment::Together,
    EffortTier $timeBudget = EffortTier::Workhorse30,
): WeeklyCookSchedule {
    return new WeeklyCookSchedule(array_map(fn (Weekday $weekday) => [
        'weekday' => $weekday,
        'cook' => $changed[$weekday->value][0] ?? $cook,
        'timeBudget' => $changed[$weekday->value][1] ?? $timeBudget,
    ], Weekday::week()));
}

function aShoppingCalendar(Weekday ...$days): ShoppingCalendar
{
    return new ShoppingCalendar($days === [] ? [Weekday::Sunday, Weekday::Wednesday] : $days);
}

/*
|--------------------------------------------------------------------------
| Grocery builders (MM-7)
|--------------------------------------------------------------------------
|
| The merge works with plain values too, so its unit tests need one thing a
| recipe's ingredient row: a need. Defaults to the awkward end of the range
| — no amount, no unit, no section — so a test says only what it is about.
|
*/

function aNeed(
    string $name,
    ?float $quantity = null,
    ?string $unit = null,
    ?string $section = null,
    bool $pantryBasic = false,
    ?string $meal = null,
): IngredientNeed {
    return new IngredientNeed(
        name: $name,
        quantity: $quantity,
        unit: $unit,
        storeSection: $section,
        pantryBasic: $pantryBasic,
        meal: $meal,
    );
}

/*
|--------------------------------------------------------------------------
| Household fixtures (feature tests only)
|--------------------------------------------------------------------------
|
| RefreshDatabase leaves an empty database, and the planner reads the weekly
| cook schedule out of it. This writes a week the way the Settings page would.
|
*/

/**
 * The next window planned, with the dinners named put on its nights in order and
 * nobody cooking on the nights left over.
 *
 * Every night is said, deliberately. planWindow() rolls unseeded, so a test that
 * pins only the nights it is about is a test whose other nights are whatever the
 * draw felt like — and a second dinner nobody asked for quietly doubles an
 * amount. A night off adds no ingredients, so the list is exactly the dinners
 * named here.
 */
function aPlannedWindowOf(Recipe|FreezerItem ...$dinners): Plan
{
    $planner = new MealPlanner;
    $plan = $planner->planWindow();

    foreach ($plan->nights as $index => $night) {
        isset($dinners[$index])
            ? $planner->chooseMeal($night, $dinners[$index])
            : $planner->setOverride($night, cook: CookAssignment::Nobody, note: 'Nobody cooking');
    }

    return $plan->refresh();
}

/**
 * A grocery list builder whose list cannot be made: the stand-in for any
 * exception while the list is written (MM-24).
 */
function aListThatCannotBeMade(): GroceryListBuilder
{
    return new class extends GroceryListBuilder
    {
        public function rebuild(Plan $plan): GroceryListUpdate
        {
            throw new RuntimeException('The grocery list could not be written.');
        }
    };
}

/**
 * A MySQL error the way PDO hands it over: SQLSTATE and the driver's own number in
 * errorInfo, wrapped by a QueryException the way Laravel wraps it (MM-24 review).
 */
function aMysqlError(int $number, string $sqlState, string $message): QueryException
{
    $driver = new PDOException($message);
    $driver->errorInfo = [$sqlState, $number, $message];

    return new QueryException(
        'mysql',
        'update `plan_grocery_items` set `quantity` = ? where `id` = ?',
        [1, 1],
        $driver,
    );
}

/**
 * A grocery list whose write throws the given error from inside its own
 * transaction, the way MySQL's errors arrive from a real rebuild. Nested in a
 * caller's transaction, Laravel classes some of them as a DeadlockException.
 */
function aListWhoseWriteFails(Throwable $error): GroceryListBuilder
{
    return new class($error) extends GroceryListBuilder
    {
        public function __construct(private readonly Throwable $error)
        {
            parent::__construct();
        }

        public function rebuild(Plan $plan): GroceryListUpdate
        {
            return DB::transaction(function () {
                throw $this->error;
            });
        }
    };
}

/**
 * One night of a planned window, fresh from the database.
 */
function theNight(Plan $plan, int $index): PlanNight
{
    return $plan->refresh()->nights[$index];
}

/**
 * Set the whole weekly cook schedule, with named weekdays changed.
 *
 * @param  array<string, array{0: CookAssignment, 1: EffortTier}>  $changed  keyed by weekday value
 */
function theWeekIs(
    array $changed = [],
    CookAssignment $cook = CookAssignment::Together,
    EffortTier $timeBudget = EffortTier::Workhorse30,
): void {
    foreach (Weekday::week() as $weekday) {
        CookScheduleNight::query()->updateOrCreate(
            ['weekday' => $weekday->value],
            [
                'cook' => $changed[$weekday->value][0] ?? $cook,
                'time_budget' => $changed[$weekday->value][1] ?? $timeBudget,
            ],
        );
    }
}

/*
|--------------------------------------------------------------------------
| The shopping-day post (MM-9)
|--------------------------------------------------------------------------
|
| Slack is always faked: nothing in the suite posts to a real channel. These
| are shared by the post's feature tests, so they live here rather than in
| one file that the other would have to be loaded after.
|
*/

const POST_CHANNEL = '#meal-plan-test';
const POST_LINK = 'http://192.168.1.50:8000/plan';

/**
 * The Slack settings and the LAN address the post's tests run with.
 */
function slackIsSetUp(): void
{
    config([
        'services.slack.notifications.bot_user_oauth_token' => 'xoxb-test-token',
        'services.slack.notifications.channel' => POST_CHANNEL,
        'app.url' => 'http://192.168.1.50:8000',
    ]);
}

/**
 * Slack's answer to every post in the test.
 */
function postPlanSlackAnswers(array $body, int $status = 200): void
{
    // Fakes stack, and the first one that matches wins, so start from a clean factory.
    Http::swap((new Factory)->preventStrayRequests());

    Http::fake([
        SlackBot::ENDPOINT => Http::response($body, $status),
    ]);
}

/**
 * Slack's answers, one per call, in order; once they run out, Slack says ok.
 *
 * An array is a JSON reply with HTTP 200. A Closure is called with the request and
 * returns what the fake should (Http::failedConnection(), aTransportFailure()). Anything
 * else is returned as it is (Http::response(...)).
 *
 * Returns every text Slack was asked to post, including the calls that failed, which
 * Http::recorded() does not always see.
 *
 * @return ArrayObject<int, string>
 */
function slackAnswersInTurn(mixed ...$answers): ArrayObject
{
    $sent = new ArrayObject;
    $answers = array_values($answers);

    Http::swap((new Factory)->preventStrayRequests());

    Http::fake([
        SlackBot::ENDPOINT => function (Request $request) use (&$answers, $sent) {
            $sent[] = (string) ($request->data()['text'] ?? '');
            $answer = array_shift($answers) ?? ['ok' => true, 'ts' => '1768147999.000999'];

            return match (true) {
                $answer instanceof Closure => $answer($request),
                is_array($answer) => Http::response($answer),
                default => $answer,
            };
        },
    ]);

    return $sent;
}

/**
 * A transport failure the way Guzzle raises it: the class says the phase (connecting,
 * or after the request left) and the message carries cURL's own number.
 *
 * @param  class-string<TransferException>  $class
 */
function aTransportFailure(string $class, string $message): Closure
{
    return fn (Request $request) => Create::rejectionFor(
        new $class($message, $request->toPsrRequest()),
    );
}

/**
 * Five recipes with a shopping line each, so the plan and the list both have something
 * to say.
 */
function postPlanVault(): void
{
    Recipe::factory()->count(5)->create([
        'cookable_by' => CookableBy::Both,
        'effort_tier' => EffortTier::Workhorse30,
    ])->each(fn (Recipe $recipe) => $recipe->ingredients()->create([
        'name' => 'Ground beef',
        'quantity' => 1,
        'unit' => 'lb',
        'store_section' => 'Meat',
    ]));
}

/**
 * @return array{0: int, 1: string} the exit code and everything it printed
 */
function postPlanRun(string $arguments = ''): array
{
    $status = Artisan::call(trim('milly:post-plan '.$arguments));

    return [$status, Artisan::output()];
}

function postPlanSentCount(): int
{
    return Http::recorded(
        fn (Request $request) => $request->url() === SlackBot::ENDPOINT,
    )->count();
}

function postPlanLastText(): string
{
    return Http::recorded(
        fn (Request $request) => $request->url() === SlackBot::ENDPOINT,
    )->last()[0]->data()['text'];
}

/**
 * The kitchen clock, set to a moment in Toronto.
 */
function theKitchenClockSays(string $moment): void
{
    Carbon::setTestNow(Carbon::parse($moment, 'America/Toronto'));
}

/**
 * The record of a shop's post, read fresh.
 */
function thePostRecordFor(string $shoppingDate): ?ShoppingDayPost
{
    return ShoppingDayPost::forShop(CarbonImmutable::parse($shoppingDate));
}

/**
 * A photo made here, never one from the web (MM-35): a picture of the given size,
 * red in its top-left quarter and green elsewhere, so a test can tell which way up
 * it came out. Optionally with an EXIF orientation, as a phone writes it.
 */
function aPhoto(int $width = 800, int $height = 600, string $format = 'jpeg', ?int $orientation = null): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, (int) imagecolorallocate($image, 40, 160, 60));
    imagefilledrectangle($image, 0, 0, intdiv($width, 2) - 1, intdiv($height, 2) - 1, (int) imagecolorallocate($image, 220, 30, 30));

    ob_start();
    match ($format) {
        'png' => imagepng($image),
        'gif' => imagegif($image),
        'webp' => imagewebp($image),
        default => imagejpeg($image, null, 90),
    };
    $bytes = (string) ob_get_clean();

    if ($orientation === null) {
        return $bytes;
    }

    // An APP1 "Exif" segment holding one tag, Orientation (0x0112), in big-endian TIFF.
    $tiff = 'MM'.pack('n', 42).pack('N', 8)
        .pack('n', 1).pack('nnN', 0x0112, 3, 1).pack('n', $orientation)."\0\0"
        .pack('N', 0);
    $segment = "Exif\0\0".$tiff;

    return "\xFF\xD8\xFF\xE1".pack('n', strlen($segment) + 2).$segment.substr($bytes, 2);
}

/**
 * What colour a picture is near one of its corners: "red", "green" or "other".
 */
function cornerColourOf(string $bytes, string $corner = 'top-left'): string
{
    $image = imagecreatefromstring($bytes);
    $x = str_ends_with($corner, 'left') ? 3 : imagesx($image) - 4;
    $y = str_starts_with($corner, 'top') ? 3 : imagesy($image) - 4;
    $rgb = imagecolorat($image, $x, $y);
    [$red, $green] = [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF];

    return match (true) {
        $red > 150 && $green < 100 => 'red',
        $green > 120 && $red < 100 => 'green',
        default => 'other',
    };
}
