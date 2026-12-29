<?php

namespace App\Livewire;

use App\Enums\CookAssignment;
use App\Enums\EffortTier;
use App\Enums\NightSelection;
use App\Enums\Weekday;
use App\Grocery\GrocerySectionOrder;
use App\Grocery\IngredientNeed;
use App\Grocery\MergeKey;
use App\Grocery\StoreWalk;
use App\Models\CookScheduleNight;
use App\Models\Ingredient;
use App\Models\KidBackupFood;
use App\Models\PlanNight;
use App\Models\Recipe;
use App\Planning\BulkPack;
use App\Planning\CalendarDate;
use App\Planning\PlanningRules;
use App\Reminders\AheadOfDinner;
use App\Settings\HouseholdSettings;
use App\Settings\TimeOfDay;
use App\Slack\Exceptions\PlanNotPosted;
use App\Slack\Exceptions\PlanPostUnconfirmed;
use App\Slack\Exceptions\SlackNotConfigured;
use App\Slack\SlackBot;
use App\Slack\SlackChannel;
use App\Slack\SlackConnection;
use Closure;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The settings page: every household value that would otherwise be hard-coded,
 * on one page (AGENTS.md, docs/decisions.md).
 *
 * The page edits two stores at once. Most values are rows in `settings`, read
 * and written through HouseholdSettings so each default lives in one place; the
 * weekly cook schedule is seven rows in `cook_schedule_nights`, because MM-3
 * made each night its own record. Saving writes both in one transaction, so a
 * half-applied week is not a state the household can land in.
 *
 * Changing anything here affects the *next* plan. A plan that is already out
 * copied its cook, its time budget and its grocery list when it was made
 * (MM-3), so its dinners only change when someone re-plans or re-rolls them —
 * which is what lets the household fix next week's schedule while this week's
 * plan is on the fridge.
 *
 * Three things are worked out when a plan is read rather than when it is made,
 * so they reach the plan already out as soon as they are saved, and the page
 * says so (MM-22): the cooks' names (MM-4), the order of the aisles on its list
 * (MM-7), and the time a solo night is capped to (MM-20). None of them changes a
 * dinner, a tick or what there is to buy.
 */
#[Title('Settings')]
class Settings extends Component
{
    /**
     * What the two cooks are called, keyed by CookAssignment value.
     *
     * @var array<string, string>
     */
    public array $cookNames = [];

    public string $timeZone = '';

    /**
     * The normal week, keyed by weekday value: who cooks and how long they have.
     *
     * @var array<string, array{cook: string, time_budget: string}>
     */
    public array $schedule = [];

    /**
     * The shopping trips. They arrive in weekday order, as HouseholdSettings
     * hands them over, and a trip added here lands at the bottom until it is
     * saved and read again.
     *
     * @var array<int, array{weekday: string, time: string}>
     */
    public array $shoppingTimes = [];

    /**
     * @var array{weekday: string, start: string, end: string}
     */
    public array $prepBlock = [];

    public string $dinnerTime = '';

    public string $planPostTime = '';

    public string $dailyDinnerReminderTime = '';

    public string $prepReminderTime = '';

    /**
     * Held as strings, not ints: a cleared number field arrives as "" and has to
     * fail `required` rather than quietly become 0.
     */
    public string $rawSplitFridgeLifeDays = '';

    public string $lowFreezerStashPortions = '';

    /**
     * The thaw time a new freezer meal starts with, in hours (MM-25). A string
     * for the same reason as the two numbers above.
     */
    public string $defaultThawLeadTimeHours = '';

    /**
     * How long before a dinner is back in favour (MM-6's variety lookback).
     * A string for the same reason as the two numbers above.
     */
    public string $varietyLookbackDays = '';

    /**
     * How many times as likely a dinner that splits a bulk pack is (MM-11's
     * preference, a setting since MM-27). A string for the same reason as the
     * numbers above.
     */
    public string $rawSplitPreference = '';

    /**
     * How many unhealthy dinners in a row are fine (MM-48). A string for the same
     * reason as the numbers above.
     */
    public string $unhealthyDinnersInARow = '';

    /**
     * The most time my partner has when she cooks alone, as an EffortTier value.
     */
    public string $partnerSoloEffortCap = '';

    /**
     * Keep the freezer stash for her solo nights and 15-minute nights (MM-18).
     *
     * Typed loosely so a hand-built request that is not a yes or a no reaches
     * the validator instead of a type error. The default is null, not true, on
     * purpose: with `= true`, a null set on the component had come back as
     * `true` by the time save() ran, a quiet "yes" (MM-22 review). mount() fills it from the household's setting.
     */
    public mixed $freezerMealsOnSoloOrChaosNightsOnly = null;

    /**
     * The household's walk round the store: section names in the order they meet
     * them (MM-7's store_section_order). A new row lands at the bottom, empty,
     * until it is typed in.
     *
     * Declared loosely and put back into shape by updated(): a hand-built request
     * that posts the walk as a string would otherwise fail on the property's
     * type before anything could answer it (MM-22 review).
     *
     * @var array<int, string>
     */
    public mixed $storeSectionOrder = [];

    /**
     * Something to say about the walk that is not an error: what "Add them
     * all" could not fit. Cleared by the next edit.
     */
    public ?string $walkNote = null;

    /**
     * The Slack channel saved here (MM-31), as tidied by SlackChannel. Empty means
     * the one in .env, which the field shows as its placeholder; it stays empty on
     * save, so it keeps following .env (MM-31 review, B2).
     */
    public string $slackChannel = '';

    /**
     * Whether Slack is working, as SlackConnection::toArray(). Null until it is
     * known: a token that cannot work is said on opening, with no call; a token
     * that might is checked by Slack once the page has drawn (wire:init), so the
     * page never waits on Slack.
     *
     * Locked: only Slack's answer, on the server, may say Slack is connected.
     *
     * @var array<string, mixed>|null
     */
    #[Locked]
    public ?array $slackStatus = null;

    /**
     * What the last test post did: ['ok' => bool, 'message' => string].
     *
     * @var array{ok: bool, message: string}|null
     */
    #[Locked]
    public ?array $slackTestPost = null;

    /**
     * Whether the last action saved. Drives the confirmation banner, and is
     * cleared again the moment anything is edited.
     */
    public bool $saved = false;

    /**
     * Fill the form from what the household has now.
     *
     * Every value falls back to its default (HouseholdSettings for the settings
     * rows, CookScheduleNight for a missing night), so the page still works on a
     * database that has not been seeded.
     */
    public function mount(): void
    {
        $this->cookNames = HouseholdSettings::cookNames();
        $this->timeZone = HouseholdSettings::timeZone();

        $week = CookScheduleNight::week();

        foreach (Weekday::week() as $weekday) {
            $night = $week->get($weekday->value);

            $this->schedule[$weekday->value] = [
                'cook' => ($night?->cook ?? CookScheduleNight::DEFAULT_COOK)->value,
                'time_budget' => ($night?->time_budget ?? CookScheduleNight::DEFAULT_TIME_BUDGET)->value,
            ];
        }

        $this->shoppingTimes = array_map(fn (array $window): array => [
            'weekday' => $window['weekday']->value,
            'time' => $window['time'],
        ], HouseholdSettings::shoppingTimes());

        $prepBlock = HouseholdSettings::prepBlock();

        $this->prepBlock = [
            'weekday' => $prepBlock['weekday']->value,
            'start' => $prepBlock['start'],
            'end' => $prepBlock['end'],
        ];

        $this->dinnerTime = HouseholdSettings::dinnerTime();
        $this->planPostTime = HouseholdSettings::planPostTime();
        $this->dailyDinnerReminderTime = HouseholdSettings::dailyDinnerReminderTime();
        $this->prepReminderTime = HouseholdSettings::prepReminderTime();
        $this->rawSplitFridgeLifeDays = (string) HouseholdSettings::rawSplitFridgeLifeDays();
        $this->lowFreezerStashPortions = (string) HouseholdSettings::lowFreezerStashPortions();
        $this->defaultThawLeadTimeHours = (string) HouseholdSettings::defaultThawLeadTimeHours();
        $this->varietyLookbackDays = (string) HouseholdSettings::varietyLookbackDays();
        $this->rawSplitPreference = (string) HouseholdSettings::rawSplitPreference();
        $this->unhealthyDinnersInARow = (string) HouseholdSettings::unhealthyDinnersInARow();
        $this->partnerSoloEffortCap = HouseholdSettings::partnerSoloEffortCap()->value;
        $this->freezerMealsOnSoloOrChaosNightsOnly = HouseholdSettings::freezerMealsOnSoloOrChaosNightsOnly();
        $this->storeSectionOrder = HouseholdSettings::storeSectionOrder();
        $this->slackChannel = HouseholdSettings::savedSlackChannel();
        $this->slackStatus = SlackBot::setUpProblem()?->toArray();
    }

    /**
     * Any edit retires the "Saved" banner, so it always refers to what is in the
     * database rather than to what is on screen.
     */
    public function updated(string $property): void
    {
        $this->saved = false;
        $this->walkNote = null;

        if ($property === 'storeSectionOrder' || str_starts_with($property, 'storeSectionOrder.')) {
            $this->storeSectionOrder = StoreWalk::rows($this->storeSectionOrder);
        }

        if ($property === 'slackChannel') {
            $this->slackTestPost = null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        return [
            'cookNames.'.CookAssignment::Me->value => ['required', 'string', 'max:40'],
            'cookNames.'.CookAssignment::Partner->value => ['required', 'string', 'max:40'],

            'timeZone' => ['required', 'string', 'timezone'],

            // Exactly the seven weekdays, no more and no fewer: the schedule is
            // a whole week or it is broken.
            'schedule' => ['required', 'array:'.implode(',', $this->valuesOf(Weekday::class)), 'size:7'],
            'schedule.*.cook' => ['required', Rule::in($this->valuesOf(CookAssignment::class))],
            'schedule.*.time_budget' => ['required', Rule::in($this->valuesOf(EffortTier::class))],

            // At least one shopping day, because every window in the plan is
            // derived from a shop. At most seven, because a day can only be
            // listed once.
            'shoppingTimes' => ['required', 'array', 'min:1', 'max:7'],
            'shoppingTimes.*.weekday' => ['required', 'distinct', Rule::in($this->valuesOf(Weekday::class))],
            'shoppingTimes.*.time' => $this->timeRules(),

            'prepBlock.weekday' => ['required', Rule::in($this->valuesOf(Weekday::class))],
            'prepBlock.start' => $this->timeRules(),
            'prepBlock.end' => [...$this->timeRules(), $this->endsAfterItStarts()],

            'dinnerTime' => $this->timeRules(),
            'planPostTime' => $this->timeRules(),
            'dailyDinnerReminderTime' => $this->timeRules(),
            'prepReminderTime' => $this->timeRules(),

            // A raw split that has to keep for a fortnight is not a raw split.
            // The range is BulkPack's, which the bulk-ingredient editor and the
            // pairing read too (MM-25).
            'rawSplitFridgeLifeDays' => [
                'required',
                'integer',
                'min:'.BulkPack::SHORTEST_FRIDGE_LIFE_DAYS,
                'max:'.BulkPack::LONGEST_FRIDGE_LIFE_DAYS,
            ],
            // Zero is allowed: it means "never warn me about the freezer".
            'lowFreezerStashPortions' => ['required', 'integer', 'min:0', 'max:99'],
            // The same range a freezer meal's own thaw time has on the Kitchen
            // page, from the same place: 0 (straight in the pot) to a week.
            'defaultThawLeadTimeHours' => ['required', 'integer', 'min:0', 'max:'.AheadOfDinner::LONGEST_LEAD_HOURS],

            // Zero is allowed too, and means "don't care how recently we had it":
            // every dinner that fits gets the same one ticket in the draw, and
            // nothing repeats inside a window either way (MM-22). Past three
            // months the dial stops meaning anything for a weekly vault: every
            // recipe would still be "recent" by the time it came round again.
            'varietyLookbackDays' => ['required', 'integer', 'min:0', 'max:90'],

            // A multiple of a dinner's tickets (MM-27). 1 is no preference, and
            // there is nothing lower: 0 would make a pair less likely than any
            // other dinner, which nobody asked for. Past 50 a pair is all but
            // certain whenever one fits.
            'rawSplitPreference' => [
                'required',
                'integer',
                'min:'.PlanningRules::LEAST_RAW_SPLIT_PREFERENCE,
                'max:'.PlanningRules::MOST_RAW_SPLIT_PREFERENCE,
            ],
            // The limit can span several shops. Zero turns the rule off (MM-48).
            'unhealthyDinnersInARow' => [
                'required',
                'integer',
                'min:'.PlanningRules::LEAST_UNHEALTHY_DINNERS_IN_A_ROW,
                'max:'.PlanningRules::MOST_UNHEALTHY_DINNERS_IN_A_ROW,
            ],
            'partnerSoloEffortCap' => ['required', Rule::in($this->valuesOf(EffortTier::class))],
            // Required, so a posted null is refused rather than read as yes.
            'freezerMealsOnSoloOrChaosNightsOnly' => ['required', 'boolean'],

            // Blank rows are dropped before this runs, so every name here is a
            // real one. StoreWalk::MOST_SECTIONS (40) is more aisles than any
            // store the household walks.
            'storeSectionOrder' => ['array', 'max:'.StoreWalk::MOST_SECTIONS],
            // Every row is a string by now (StoreWalk::rows() on each update), so
            // a `string` rule here could never fail; MM-27 took it out.
            'storeSectionOrder.*' => ['max:60', $this->walkedOnce()],

            // Empty is allowed: it means the channel in .env (MM-31). Like the walk's
            // rows, the property is a string, so only its shape is checked.
            'slackChannel' => [$this->aSlackChannel()],
        ];
    }

    /**
     * Messages the household can act on, in the household's own words. The
     * defaults ("The shopping times.0.time field must match the format H:i")
     * name the array path, which means nothing to someone holding a phone.
     *
     * @return array<string, string>
     */
    protected function messages(): array
    {
        $atLeastOneShoppingDay = 'Keep at least one shopping day: every plan is built around a shop.';
        $notATime = 'Use a 24-hour time, like 17:30.';

        return [
            'cookNames.*.required' => 'Both cooks need a name.',
            'cookNames.*.max' => 'Keep a cook’s name to 40 characters or fewer.',

            'timeZone.required' => 'Pick the household’s time zone.',
            'timeZone.timezone' => 'That is not a time zone the app knows. Pick one from the list.',

            'schedule.*' => 'The week needs all seven nights.',
            'schedule.*.cook.*' => 'Pick who cooks on every night of the week.',
            'schedule.*.time_budget.*' => 'Pick how much time there is on every night of the week.',

            'shoppingTimes.required' => $atLeastOneShoppingDay,
            'shoppingTimes.min' => $atLeastOneShoppingDay,
            'shoppingTimes.max' => 'There are only seven days in a week.',
            'shoppingTimes.*.weekday.required' => 'Pick a day for every shopping trip.',
            'shoppingTimes.*.weekday.distinct' => 'Each shopping day can only be listed once.',
            'shoppingTimes.*.weekday.in' => 'Pick a day for every shopping trip.',
            'shoppingTimes.*.time.required' => 'Give every shopping trip a time.',
            'shoppingTimes.*.time.date_format' => $notATime,

            'prepBlock.weekday.*' => 'Pick the day of the prep block.',
            'prepBlock.start.required' => 'Give the prep block a start time.',
            'prepBlock.end.required' => 'Give the prep block an end time.',
            'prepBlock.*.date_format' => $notATime,

            'dinnerTime.required' => 'Give dinner a time.',
            'planPostTime.required' => 'Give the plan post a time.',
            'dailyDinnerReminderTime.required' => 'Give the daily reminder a time.',
            'prepReminderTime.required' => 'Give the prep reminder a time.',
            'dinnerTime.date_format' => $notATime,
            'planPostTime.date_format' => $notATime,
            'dailyDinnerReminderTime.date_format' => $notATime,
            'prepReminderTime.date_format' => $notATime,

            'rawSplitFridgeLifeDays.required' => 'Say how long a raw split keeps, in days.',
            'rawSplitFridgeLifeDays.integer' => 'Give the fridge life as a whole number of days.',
            'rawSplitFridgeLifeDays.min' => 'A raw split has to keep for at least a day.',
            'rawSplitFridgeLifeDays.max' => 'Two weeks in the fridge is not a raw split. Use '.BulkPack::LONGEST_FRIDGE_LIFE_DAYS.' days or fewer.',

            'lowFreezerStashPortions.required' => 'Say how few portions counts as low.',
            'lowFreezerStashPortions.integer' => 'Give the warning level as a whole number of portions.',
            'lowFreezerStashPortions.min' => 'The warning level cannot be negative.',
            'lowFreezerStashPortions.max' => 'That is more portions than the freezer holds. Use 99 or fewer.',

            'defaultThawLeadTimeHours.required' => 'Say how long a new freezer meal needs out of the freezer. Use 0 if it goes straight in the pot.',
            'defaultThawLeadTimeHours.integer' => 'Give the thaw time as a whole number of hours.',
            'defaultThawLeadTimeHours.min' => 'A thaw time cannot be negative.',
            'defaultThawLeadTimeHours.max' => 'A week out of the freezer is not thawing. Use '.AheadOfDinner::LONGEST_LEAD_HOURS.' hours or fewer.',

            'varietyLookbackDays.required' => 'Say how many days before a favourite comes back round.',
            'varietyLookbackDays.integer' => 'Give it as a whole number of days.',
            'varietyLookbackDays.min' => 'That cannot be negative. Use 0 to stop caring how recently a dinner was cooked.',
            'varietyLookbackDays.max' => 'Past three months nothing is recent any more. Use 90 days or fewer.',

            'rawSplitPreference.required' => 'Say how strongly to prefer dinners that share a bulk pack. Use 1 for no preference.',
            'rawSplitPreference.integer' => 'Give it as a whole number of times.',
            'rawSplitPreference.min' => '1 means no preference; there is nothing lower. Use 1 to stop preferring a pair.',
            'rawSplitPreference.max' => 'Past '.PlanningRules::MOST_RAW_SPLIT_PREFERENCE.' a pair is all but certain anyway. Use '.PlanningRules::MOST_RAW_SPLIT_PREFERENCE.' or fewer.',

            'unhealthyDinnersInARow.required' => 'Say how many unhealthy dinners in a row are fine. Use 0 if you don’t mind.',
            'unhealthyDinnersInARow.integer' => 'Give it as a whole number of dinners.',
            'unhealthyDinnersInARow.min' => 'That cannot be negative. Use 0 if you don’t mind how many.',
            'unhealthyDinnersInARow.max' => 'That is more than a week of them. Use '.PlanningRules::MOST_UNHEALTHY_DINNERS_IN_A_ROW.' or fewer, or 0 if you don’t mind how many.',

            'partnerSoloEffortCap.*' => 'Pick how much time '.$this->partnerName().' has on her own.',

            'freezerMealsOnSoloOrChaosNightsOnly.*' => 'Say whether the freezer is kept for solo and 15-minute nights.',

            'storeSectionOrder.array' => 'The walk round the store is a list of sections.',
            'storeSectionOrder.max' => 'That is more sections than a store has. Keep it to '.StoreWalk::MOST_SECTIONS.'.',
            'storeSectionOrder.*.max' => 'Keep a section’s name to 60 characters or fewer.',
        ];
    }

    /**
     * Save every setting, or none of them.
     *
     * Times are tidied before they are validated, so "9:00" is stored as the
     * "09:00" the rest of the app expects, and anything that is not a time at
     * all stays as it was typed and fails validation with it on screen.
     */
    public function save(): void
    {
        $this->saved = false;

        $this->tidyInput();
        $this->validate();

        $channelBefore = HouseholdSettings::slackChannel();

        DB::transaction(function (): void {
            HouseholdSettings::set(HouseholdSettings::KEY_COOK_NAMES, [
                CookAssignment::Me->value => $this->cookNames[CookAssignment::Me->value],
                CookAssignment::Partner->value => $this->cookNames[CookAssignment::Partner->value],
            ]);

            HouseholdSettings::set(HouseholdSettings::KEY_TIME_ZONE, $this->timeZone);

            HouseholdSettings::set(HouseholdSettings::KEY_SHOPPING_TIMES, array_values(array_map(
                fn (array $window): array => [
                    'weekday' => $window['weekday'],
                    'time' => $window['time'],
                ],
                $this->shoppingTimes,
            )));

            HouseholdSettings::set(HouseholdSettings::KEY_PREP_BLOCK, [
                'weekday' => $this->prepBlock['weekday'],
                'start' => $this->prepBlock['start'],
                'end' => $this->prepBlock['end'],
            ]);

            HouseholdSettings::set(HouseholdSettings::KEY_DINNER_TIME, $this->dinnerTime);
            HouseholdSettings::set(HouseholdSettings::KEY_PLAN_POST_TIME, $this->planPostTime);
            HouseholdSettings::set(HouseholdSettings::KEY_DAILY_DINNER_REMINDER_TIME, $this->dailyDinnerReminderTime);
            HouseholdSettings::set(HouseholdSettings::KEY_PREP_REMINDER_TIME, $this->prepReminderTime);
            HouseholdSettings::set(HouseholdSettings::KEY_RAW_SPLIT_FRIDGE_LIFE_DAYS, (int) $this->rawSplitFridgeLifeDays);
            HouseholdSettings::set(HouseholdSettings::KEY_LOW_FREEZER_STASH_PORTIONS, (int) $this->lowFreezerStashPortions);
            HouseholdSettings::set(HouseholdSettings::KEY_DEFAULT_THAW_LEAD_TIME_HOURS, (int) $this->defaultThawLeadTimeHours);
            HouseholdSettings::set(HouseholdSettings::KEY_VARIETY_LOOKBACK_DAYS, (int) $this->varietyLookbackDays);
            HouseholdSettings::set(HouseholdSettings::KEY_RAW_SPLIT_PREFERENCE, (int) $this->rawSplitPreference);
            HouseholdSettings::set(HouseholdSettings::KEY_UNHEALTHY_DINNERS_IN_A_ROW, (int) $this->unhealthyDinnersInARow);
            HouseholdSettings::set(HouseholdSettings::KEY_PARTNER_SOLO_EFFORT_CAP, $this->partnerSoloEffortCap);
            HouseholdSettings::set(
                HouseholdSettings::KEY_FREEZER_MEALS_ON_SOLO_OR_CHAOS_NIGHTS_ONLY,
                (bool) $this->freezerMealsOnSoloOrChaosNightsOnly,
            );
            HouseholdSettings::set(HouseholdSettings::KEY_STORE_SECTION_ORDER, array_values($this->storeSectionOrder));
            HouseholdSettings::set(HouseholdSettings::KEY_SLACK_CHANNEL, $this->slackChannel);

            $this->saveTheWeek();
        });

        $this->staleSlackStatusFor($channelBefore);

        $this->saved = true;
    }

    /**
     * Add a shopping trip, on the first day that is not already a shopping day.
     */
    public function addShoppingTime(): void
    {
        $taken = array_column($this->shoppingTimes, 'weekday');

        $free = collect(Weekday::week())
            ->first(fn (Weekday $weekday): bool => ! in_array($weekday->value, $taken, true));

        if ($free === null) {
            return;
        }

        $this->saved = false;

        $this->shoppingTimes[] = [
            'weekday' => $free->value,
            'time' => $this->aShoppingTime(),
        ];
    }

    /**
     * Drop a shopping trip. Dropping the last one is allowed — the household
     * finds out it has to keep one when it tries to save, rather than wrestling
     * with a button that will not click.
     */
    public function removeShoppingTime(int $index): void
    {
        unset($this->shoppingTimes[$index]);

        $this->shoppingTimes = array_values($this->shoppingTimes);
        $this->saved = false;

        $this->resetValidation();
    }

    /**
     * Put a section on the walk, at the end: one the recipes already use, from
     * its "Add" button, or an empty row to type a new one into.
     *
     * An aisle already on the walk is not added twice, however it is spelled.
     */
    public function addStoreSection(mixed $name = ''): void
    {
        // Only the page's own buttons call this, with a name or with nothing;
        // anything else is a hand-built request and is ignored.
        if (! is_string($name)) {
            return;
        }

        $name = MergeKey::tidy($name);

        if ($name !== '' && StoreWalk::contains($this->storeSectionOrder, $name)) {
            return;
        }

        // A walk past the limit cannot be saved, so the page will not build one.
        if (count($this->storeSectionOrder) >= StoreWalk::MOST_SECTIONS) {
            $this->walkNote = 'A walk holds '.StoreWalk::MOST_SECTIONS.' sections, and this one is full.';

            return;
        }

        $this->saved = false;
        $this->storeSectionOrder[] = $name;
    }

    /**
     * Put every section in use that the walk leaves out at the end of it, A to Z
     * — which is where the list puts them today, so nothing moves until the
     * household starts rearranging. The quick way to start a walk from nothing.
     */
    public function addEveryUnplacedSection(): void
    {
        $unplaced = $this->unplacedSections();
        $room = max(0, StoreWalk::MOST_SECTIONS - count($this->storeSectionOrder));

        foreach (array_slice($unplaced, 0, $room) as $section) {
            $this->addStoreSection($section);
        }

        $leftOff = count($unplaced) - min($room, count($unplaced));

        $this->walkNote = $leftOff > 0
            ? 'A walk holds '.StoreWalk::MOST_SECTIONS.' sections, so '.$leftOff.' '
                .($leftOff === 1 ? 'was' : 'were').' left off. They still appear on the list, after your walk, A to Z.'
            : null;
    }

    /**
     * Move a section one place up the walk ($by = -1) or down it ($by = 1).
     * Off either end is nowhere, so nothing moves.
     */
    public function moveStoreSection(int $index, int $by): void
    {
        $to = $index + ($by < 0 ? -1 : 1);

        if (! isset($this->storeSectionOrder[$index], $this->storeSectionOrder[$to])) {
            return;
        }

        [$this->storeSectionOrder[$index], $this->storeSectionOrder[$to]] =
            [$this->storeSectionOrder[$to], $this->storeSectionOrder[$index]];

        $this->saved = false;
        $this->walkNote = null;

        // A message would now point at the wrong row.
        $this->resetValidation();
    }

    /**
     * Take a section off the walk. The list still shows it, after the walk.
     */
    public function removeStoreSection(int $index): void
    {
        unset($this->storeSectionOrder[$index]);

        $this->storeSectionOrder = array_values($this->storeSectionOrder);
        $this->saved = false;

        $this->resetValidation();
    }

    /**
     * Every section the grocery list can show, as the household's recipes and
     * kitchen projects spell them (MM-12 put a project's ingredients on the
     * list): what they would otherwise have to remember. Kid backup is the
     * section the off-ramp foods go under (MM-7), and they are on every list.
     *
     * A pantry basic is listed under "Check you have" at the end, whatever its
     * section says, so a section only pantry basics use is never walked to and
     * is not offered. Nor is one only a retired recipe uses, unless a night still to
     * come holds that recipe (a lock keeps a retired dinner, MM-15): otherwise it is
     * never planned again, so its aisle never reaches a list (MM-27 and its review).
     *
     * Distinct byte for byte, not under the column's collation: MySQL's
     * `utf8mb4_unicode_ci` calls "Épicerie" and "Epicerie" one value, and the list
     * (MergeKey) calls them two headings. GrocerySectionOrder::unnamed() then
     * folds them the list's way (MM-27).
     *
     * @return array<int, string>
     */
    #[Computed]
    public function sectionsInUse(): array
    {
        $sections = Ingredient::query()
            ->where('pantry_basic', false)
            ->whereNotNull('store_section')
            ->where('store_section', '!=', '')
            ->where(fn ($query) => $query
                ->where('ingredientable_type', '!=', (new Recipe)->getMorphClass())
                ->orWhereIn('ingredientable_id', Recipe::query()->inTheVault()->select('id'))
                ->orWhereIn('ingredientable_id', PlanNight::query()
                    ->where('date', '>=', CalendarDate::today(HouseholdSettings::timeZone())->toDateString())
                    ->where('selection', NightSelection::Recipe)
                    ->whereNotNull('recipe_id')
                    ->select('recipe_id')))
            ->selectRaw('distinct store_section collate utf8mb4_bin as store_section')
            ->pluck('store_section')
            ->all();

        if (KidBackupFood::query()->exists()) {
            $sections[] = IngredientNeed::KID_BACKUP;
        }

        return $sections;
    }

    /**
     * The sections in use that are not on the walk, in the order the list will
     * put them: after the walk, A to Z.
     *
     * @return array<int, string>
     */
    public function unplacedSections(): array
    {
        return (new GrocerySectionOrder($this->storeSectionOrder))->unnamed($this->sectionsInUse);
    }

    /**
     * The walk as one line, so the household can read back the order the list
     * will come out in without reading down the rows.
     */
    public function storeWalkSummary(): string
    {
        $walk = StoreWalk::tidy($this->storeSectionOrder);

        if ($walk === []) {
            return 'every section A to Z, because no walk is written down yet.';
        }

        return implode(' → ', $walk).', then every other section A to Z.';
    }

    /**
     * The picker's four dials as one line, in the household's words, read off
     * the form so it changes as they type.
     */
    public function pickerSummary(): string
    {
        $partner = $this->partnerName();

        $lookback = filter_var($this->varietyLookbackDays, FILTER_VALIDATE_INT);
        $cap = EffortTier::tryFrom($this->partnerSoloEffortCap);

        $parts = [];

        if ($lookback !== false && $lookback >= 0) {
            $parts[] = $lookback === 0
                ? 'Any dinner can come back round straight away'
                : 'Favourites come back round after about '.$lookback.' '.($lookback === 1 ? 'day' : 'days');
        }

        if ($cap !== null) {
            $parts[] = $partner.' has '.$cap->minutes().($cap === EffortTier::Project60 ? '+' : '').' minutes on her own';
        }

        $parts[] = filter_var($this->freezerMealsOnSoloOrChaosNightsOnly, FILTER_VALIDATE_BOOL)
            ? 'Freezer meals are kept for '.$partner.'’s solo nights and 15-minute nights'
            : 'A freezer meal can come up on any night';

        $preference = filter_var($this->rawSplitPreference, FILTER_VALIDATE_INT);

        if ($preference !== false && $preference >= PlanningRules::LEAST_RAW_SPLIT_PREFERENCE) {
            $parts[] = $preference === 1
                ? 'A dinner that shares a bulk pack draws like any other'
                : 'A dinner that shares a bulk pack with another is '.$preference.' times as likely';
        }

        return implode(' · ', $parts);
    }

    /**
     * What my partner is called on the form right now, so the dials read
     * "Milly" the moment it is typed, as the week's pickers do.
     */
    public function partnerName(): string
    {
        return $this->cookOptions()[CookAssignment::Partner->value];
    }

    /**
     * The nights of the week, for the cook-schedule grid.
     *
     * @return array<int, Weekday>
     */
    public function nights(): array
    {
        return Weekday::week();
    }

    /**
     * Who can be on for a night, labelled with the names in the form — so the
     * picker says "Milly" the moment the household types it, without saving.
     *
     * @return array<string, string>
     */
    public function cookOptions(): array
    {
        $fallback = HouseholdSettings::defaults()[HouseholdSettings::KEY_COOK_NAMES];

        return [
            CookAssignment::Me->value => $this->cookName(CookAssignment::Me, $fallback),
            CookAssignment::Partner->value => $this->cookName(CookAssignment::Partner, $fallback),
            CookAssignment::Together->value => CookAssignment::Together->label(),
            CookAssignment::Nobody->value => CookAssignment::Nobody->label(),
        ];
    }

    /**
     * How much time a night can have. The same tiers a recipe is tagged with,
     * which is what lets the picker (MM-6) match the two.
     *
     * @return array<string, string>
     */
    public function timeBudgetOptions(): array
    {
        return $this->labelled(EffortTier::cases());
    }

    /**
     * The same tiers for the week's time chip, said in minutes ("30 min"), so a
     * night fits on one line of a phone (MM-38). The values are the tiers'.
     *
     * @return array<string, string>
     */
    public function weekTimeOptions(): array
    {
        $options = [];

        foreach (EffortTier::cases() as $tier) {
            $options[$tier->value] = $tier->shortLabel();
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    public function weekdayOptions(): array
    {
        return $this->labelled(Weekday::week());
    }

    /**
     * Every time zone PHP knows, grouped by region so the phone's picker is
     * navigable.
     *
     * @return array<string, array<string, string>>
     */
    public function timeZoneOptions(): array
    {
        $groups = [];

        foreach (DateTimeZone::listIdentifiers() as $identifier) {
            [$region, $place] = array_pad(explode('/', $identifier, 2), 2, null);

            $group = $place === null ? 'Other' : $region;

            $groups[$group][$identifier] = str_replace('_', ' ', $place ?? $identifier);
        }

        ksort($groups);

        return $groups;
    }

    /**
     * The shopping trips as one line — "Wednesday 5:30 pm · Sunday 10:00 am" —
     * so the household can read back what it has without decoding time inputs.
     *
     * In weekday order, like HouseholdSettings::shoppingTimes(), whatever order
     * the rows are in: a trip just added sits at the bottom of the form until it
     * is saved, and this line is meant to read as the week does. The rows stay
     * where they are — inputs that reshuffle under a thumb are worse than a list
     * out of order.
     */
    public function shoppingSummary(): string
    {
        $trips = [];

        foreach ($this->shoppingTimes as $window) {
            $weekday = Weekday::tryFrom($window['weekday'] ?? '');

            if ($weekday === null) {
                continue;
            }

            $trips[] = [
                'order' => $weekday->isoNumber(),
                'trip' => $weekday->label().' '.TimeOfDay::label($window['time'] ?? ''),
            ];
        }

        usort($trips, fn (array $a, array $b) => $a['order'] <=> $b['order']);

        return implode(' · ', array_column($trips, 'trip'));
    }

    /**
     * Ask Slack whether the token works and the bot is in the channel (MM-31).
     * Runs once the page has drawn, and again from "Check connection". A token
     * that cannot work is not sent anywhere.
     */
    public function checkSlack(SlackBot $slack): void
    {
        $this->slackStatus = $slack->check()->toArray();
    }

    /**
     * Post a short message to the channel the plan goes to, through SlackBot like
     * every post, and say what happened (MM-31).
     *
     * It goes to the saved channel, because that is the one being tested. One
     * typed and not saved yet waits for Save rather than being tried on the side.
     */
    public function sendSlackTestPost(SlackBot $slack): void
    {
        $this->slackTestPost = null;

        $notSetUp = SlackBot::setUpProblem();

        if ($notSetUp !== null) {
            $this->slackTestPost = ['ok' => false, 'message' => 'No test post was sent. '.$notSetUp->headline];

            return;
        }

        $typed = SlackChannel::tidy($this->slackChannel);
        $saved = HouseholdSettings::slackChannel();

        if (($typed === '' ? HouseholdSettings::slackChannelFromEnv() : $typed) !== $saved) {
            $this->slackTestPost = [
                'ok' => false,
                'message' => 'Save the settings first. The test post goes where the plan goes, and that is '
                    .($saved === '' ? 'nowhere yet' : $saved).' until the new channel is saved.',
            ];

            return;
        }

        try {
            $slack->testPost(
                'This is a test post from MealPlanner Milly’s Settings page. '
                .'The plan comes to this channel the evening before each shop, and the reminders through the day.'
            );
        } catch (SlackNotConfigured|PlanNotPosted|PlanPostUnconfirmed $failure) {
            $this->slackTestPost = ['ok' => false, 'message' => $failure->getMessage()];

            return;
        }

        $this->slackTestPost = [
            'ok' => true,
            'message' => 'Sent. Look in '.$saved.' for the test post: if it is there, the plan and the reminders will land there too.',
        ];
    }

    /**
     * What the status said about the bot and the channel was about the old one, once
     * another is saved. Say so rather than calling Slack from Save, which must work
     * with Slack down.
     */
    private function staleSlackStatusFor(string $channelBefore): void
    {
        $channel = HouseholdSettings::slackChannel();
        $status = $this->slackConnection();

        if ($channel === $channelBefore || $status === null || ! $status->connected()) {
            return;
        }

        $this->slackStatus = $status->withChannel(null, $channel === ''
            ? 'No channel is set now: name it below.'
            : 'The channel is now '.$channel.'. Press Check connection to see whether the bot is in it.')->toArray();
    }

    /**
     * The status, as the page draws it, or null before Slack has answered.
     */
    public function slackConnection(): ?SlackConnection
    {
        return $this->slackStatus === null ? null : SlackConnection::fromArray($this->slackStatus);
    }

    /**
     * What the channel field is, and what clearing it does: the .env channel is the
     * fallback only (MM-31).
     */
    public function slackChannelHint(): string
    {
        $fromEnv = HouseholdSettings::slackChannelFromEnv();

        return 'Where the plan and the reminders go: the name as Slack shows it, like #meal-plan, or the channel’s ID. '
            .'The bot has to be in it: in Slack, open the channel and type /invite @ and the bot’s name. '
            .'Left empty, they go to SLACK_BOT_USER_DEFAULT_CHANNEL in .env, '
            .($fromEnv !== ''
                ? 'which is '.$fromEnv.'.'
                : 'which is empty. (Quote it there, as in "#meal-plan": an unquoted # starts a comment in .env.)');
    }

    /**
     * The field's placeholder: the .env channel it falls back to, or an example.
     */
    public function slackChannelPlaceholder(): string
    {
        return HouseholdSettings::slackChannelFromEnv() ?: '#meal-plan';
    }

    /**
     * When Slack hears from the app, read off the form so it follows the times as
     * they are typed. A pointer to "When things happen", not a second copy of it.
     */
    public function slackTimings(): string
    {
        $parts = [];

        if (TimeOfDay::isValid($this->planPostTime)) {
            $parts[] = 'the plan at '.TimeOfDay::label($this->planPostTime).' the evening before each shop';
        }

        if (TimeOfDay::isValid($this->prepReminderTime)) {
            $parts[] = 'what to start ahead at '.TimeOfDay::label($this->prepReminderTime);
        }

        if (TimeOfDay::isValid($this->dailyDinnerReminderTime)) {
            $parts[] = 'tonight’s dinner at '.TimeOfDay::label($this->dailyDinnerReminderTime);
        }

        $parts[] = 'and the shop and the prep block at their own times';

        return ucfirst(implode(', ', $parts)).'.';
    }

    public function render(): View
    {
        return view('livewire.settings');
    }

    /**
     * Write the seven nights of the normal week.
     *
     * Only the real weekdays are written, and each one is matched on its weekday
     * column, so the table keeps exactly seven rows however the form arrives.
     */
    private function saveTheWeek(): void
    {
        foreach (Weekday::week() as $weekday) {
            $night = $this->schedule[$weekday->value] ?? null;

            if ($night === null) {
                continue;
            }

            CookScheduleNight::query()->updateOrCreate(
                ['weekday' => $weekday->value],
                [
                    'cook' => $night['cook'],
                    'time_budget' => $night['time_budget'],
                ],
            );
        }
    }

    /**
     * Trim the names and put every time into "HH:MM" before validation runs.
     */
    private function tidyInput(): void
    {
        foreach ([CookAssignment::Me, CookAssignment::Partner] as $cook) {
            $this->cookNames[$cook->value] = trim((string) ($this->cookNames[$cook->value] ?? ''));
        }

        $this->timeZone = trim($this->timeZone);

        $this->dinnerTime = $this->tidyTime($this->dinnerTime);
        $this->planPostTime = $this->tidyTime($this->planPostTime);
        $this->dailyDinnerReminderTime = $this->tidyTime($this->dailyDinnerReminderTime);
        $this->prepReminderTime = $this->tidyTime($this->prepReminderTime);

        $this->prepBlock['start'] = $this->tidyTime($this->prepBlock['start'] ?? '');
        $this->prepBlock['end'] = $this->tidyTime($this->prepBlock['end'] ?? '');

        foreach ($this->shoppingTimes as $index => $window) {
            $this->shoppingTimes[$index]['time'] = $this->tidyTime($window['time'] ?? '');
        }

        $this->rawSplitFridgeLifeDays = trim($this->rawSplitFridgeLifeDays);
        $this->lowFreezerStashPortions = trim($this->lowFreezerStashPortions);
        $this->defaultThawLeadTimeHours = trim($this->defaultThawLeadTimeHours);
        $this->varietyLookbackDays = trim($this->varietyLookbackDays);
        $this->rawSplitPreference = trim($this->rawSplitPreference);
        $this->unhealthyDinnersInARow = trim($this->unhealthyDinnersInARow);

        $this->storeSectionOrder = StoreWalk::tidy(StoreWalk::rows($this->storeSectionOrder));

        $this->slackChannel = SlackChannel::tidy($this->slackChannel);
    }

    /**
     * "9:00" becomes "09:00"; anything that is not a time is handed back as it
     * was typed, for the validator to reject and the field to show.
     */
    private function tidyTime(?string $value): string
    {
        return TimeOfDay::normalize($value) ?? trim((string) $value);
    }

    /**
     * @return array<int, string>
     */
    private function timeRules(): array
    {
        return ['required', 'date_format:'.TimeOfDay::FORMAT];
    }

    /**
     * A prep block that ends before it starts would silently plan no prep at
     * all, so it is a validation error rather than an empty block.
     */
    private function endsAfterItStarts(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $start = TimeOfDay::minutes($this->prepBlock['start'] ?? null);
            $end = TimeOfDay::minutes(is_string($value) ? $value : null);

            if ($start !== null && $end !== null && $end <= $start) {
                $fail('The prep block has to end after it starts.');
            }
        };
    }

    /**
     * One aisle, one place on the walk. Only the later copy is marked, so the
     * first stays where the household put it and the message points at the row
     * to take out.
     */
    private function walkedOnce(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $index = (int) substr($attribute, strrpos($attribute, '.') + 1);

            // The pantry basics' heading is always last (MM-7), so naming it on the
            // walk would change nothing (MM-27).
            if (StoreWalk::hasAFixedPlace((string) $value)) {
                $fail('“'.$value.'” is always last on the list: it is what to look for at home, not an aisle.');

                return;
            }

            if (array_key_exists($index, StoreWalk::repeats($this->storeSectionOrder))) {
                $fail('“'.$value.'” is already on your walk. Keep it once.');
            }
        };
    }

    /**
     * A channel Slack could have (MM-31): one word, or a channel id.
     */
    private function aSlackChannel(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $problem = SlackChannel::problemWith(SlackChannel::tidy(is_string($value) ? $value : ''));

            if ($problem !== null) {
                $fail($problem);
            }
        };
    }

    /**
     * A sensible time for a new shopping trip: the one the household already
     * shops at, or the starting default.
     */
    private function aShoppingTime(): string
    {
        $last = end($this->shoppingTimes);

        if (is_array($last) && TimeOfDay::isValid($last['time'] ?? null)) {
            return (string) $last['time'];
        }

        return HouseholdSettings::defaults()[HouseholdSettings::KEY_SHOPPING_TIMES][0]['time'];
    }

    /**
     * @param  array{me: string, partner: string}  $fallback
     */
    private function cookName(CookAssignment $cook, array $fallback): string
    {
        return trim($this->cookNames[$cook->value] ?? '') ?: $fallback[$cook->value];
    }

    /**
     * Turn a list of labelled enum cases into select options.
     *
     * @param  array<int, Weekday|EffortTier>  $cases
     * @return array<string, string>
     */
    private function labelled(array $cases): array
    {
        $options = [];

        foreach ($cases as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }

    /**
     * Every value of a backed enum, for an `in` rule.
     *
     * @param  class-string<\BackedEnum>  $enum
     * @return array<int, string>
     */
    private function valuesOf(string $enum): array
    {
        return array_column($enum::cases(), 'value');
    }
}
