<?php

namespace App\Settings;

use App\Enums\CookableBy;
use App\Enums\CookAssignment;
use App\Enums\EffortTier;
use App\Enums\Weekday;
use App\Models\Setting;
use App\Planning\PlanningRules;
use App\Slack\SlackChannel;
use Closure;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * Typed access to the household's settings, with the starting defaults from
 * docs/decisions.md.
 *
 * Every household value belongs here rather than in a constant (AGENTS.md), and
 * every reader goes through this class rather than Setting::read, so that the
 * default for a setting lives in exactly one place and a time comes back as a
 * time instead of the string "18:00".
 *
 * The defaults are what a fresh database starts with (SettingsSeeder writes them
 * as real rows) and also what these methods return if a row is ever missing, so
 * a half-seeded database still behaves.
 */
class HouseholdSettings
{
    public const KEY_COOK_NAMES = 'cook_names';

    public const KEY_TIME_ZONE = 'time_zone';

    public const KEY_SHOPPING_TIMES = 'shopping_times';

    public const KEY_PREP_BLOCK = 'prep_block';

    public const KEY_DINNER_TIME = 'dinner_time';

    public const KEY_PLAN_POST_TIME = 'plan_post_time';

    public const KEY_DAILY_DINNER_REMINDER_TIME = 'daily_dinner_reminder_time';

    public const KEY_PREP_REMINDER_TIME = 'prep_reminder_time';

    public const KEY_RAW_SPLIT_FRIDGE_LIFE_DAYS = 'raw_split_fridge_life_days';

    public const KEY_LOW_FREEZER_STASH_PORTIONS = 'low_freezer_stash_portions';

    public const KEY_VARIETY_LOOKBACK_DAYS = 'variety_lookback_days';

    public const KEY_PARTNER_SOLO_EFFORT_CAP = 'partner_solo_effort_cap';

    public const KEY_FREEZER_MEALS_ON_SOLO_OR_CHAOS_NIGHTS_ONLY = 'freezer_meals_on_solo_or_chaos_nights_only';

    public const KEY_STORE_SECTION_ORDER = 'store_section_order';

    public const KEY_DEFAULT_THAW_LEAD_TIME_HOURS = 'default_thaw_lead_time_hours';

    public const KEY_RAW_SPLIT_PREFERENCE = 'raw_split_preference';

    public const KEY_SLACK_CHANNEL = 'slack_channel';

    public const KEY_UNHEALTHY_DINNERS_IN_A_ROW = 'unhealthy_dinners_in_a_row';

    /**
     * The starting settings from docs/decisions.md, with their defaults.
     *
     * The weekly cook schedule is deliberately not here: it is seven rows in
     * cook_schedule_nights, seeded by CookScheduleSeeder.
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            // What the two cooks are called, keyed by the CookAssignment they
            // answer to. Placeholders until the household puts its own names in
            // (MM-4), because "Partner is cooking" reads fine and a wrong name
            // does not.
            self::KEY_COOK_NAMES => [
                CookAssignment::Me->value => 'Me',
                CookAssignment::Partner->value => 'Partner',
            ],

            self::KEY_TIME_ZONE => 'America/Toronto',

            // Sunday 10:00 am and Wednesday 5:30 pm. A shopping day covers every
            // night from the next day through the next shopping day, so this list
            // is what the plan's windows are derived from (MM-6).
            self::KEY_SHOPPING_TIMES => [
                ['weekday' => Weekday::Sunday->value, 'time' => '10:00'],
                ['weekday' => Weekday::Wednesday->value, 'time' => '17:30'],
            ],

            // Monday 8:00-9:00 pm.
            self::KEY_PREP_BLOCK => [
                'weekday' => Weekday::Monday->value,
                'start' => '20:00',
                'end' => '21:00',
            ],

            self::KEY_DINNER_TIME => '18:00',

            // 7:00 pm the evening before each shopping day. Only the time is
            // stored; which evening is derived from the shopping days.
            self::KEY_PLAN_POST_TIME => '19:00',

            self::KEY_DAILY_DINNER_REMINDER_TIME => '15:00',

            // 8:00 am: the Slack reminder of what to start ahead (MM-13). It lists
            // every soak, marinade and thaw that starts from then until the same
            // time tomorrow, so "soak the beans by 6:00 pm for tomorrow's chili"
            // arrives in the morning of the day it has to be done.
            self::KEY_PREP_REMINDER_TIME => '08:00',

            // How long the raw second half of a bulk pack keeps, for a bulk
            // ingredient that doesn't record its own fridge life.
            self::KEY_RAW_SPLIT_FRIDGE_LIFE_DAYS => 2,

            self::KEY_LOW_FREEZER_STASH_PORTIONS => 2,

            // How far back the picker looks when it favours meals we haven't had
            // recently (MM-6). Three weeks: long enough that a window's worth of
            // dinners isn't "recent", short enough that the whole vault doesn't
            // count as stale at once.
            self::KEY_VARIETY_LOOKBACK_DAYS => 21,

            // The most cooking my partner wants to take on when she cooks alone:
            // "only her 15-min recipes ... or a freezer meal" (docs/decisions.md).
            // Her solo nights are capped at this however much time the weekly
            // schedule says there is.
            self::KEY_PARTNER_SOLO_EFFORT_CAP => EffortTier::Chaos15->value,

            // Keep the 80%-prepped stash for the nights that need it: a freezer
            // portion is only spent on my partner's solo nights (whatever the cap)
            // and on 15-minute chaos nights (AppPlan.md). Turn this off to let a
            // freezer meal come up on any night. MM-18 renamed it from
            // freezer_meals_on_chaos_nights_only, which could not say solo nights.
            self::KEY_FREEZER_MEALS_ON_SOLO_OR_CHAOS_NIGHTS_ONLY => true,

            // The order the grocery list's sections come out in (MM-7): the
            // household's own walk round their store, as a list of section names.
            // Empty to begin with, because nobody can guess a store's layout —
            // then the list is alphabetical, with the odds and ends last.
            self::KEY_STORE_SECTION_ORDER => [],

            // The thaw time a new freezer meal starts with on the Kitchen page,
            // in hours (MM-25; it was a 24 written into the page). A day: out of
            // the freezer the evening before, which is the thaw reminder MM-13
            // sends. Each freezer meal keeps its own `thaw_lead_time_hours`, so
            // this only pre-fills a row that does not exist yet.
            self::KEY_DEFAULT_THAW_LEAD_TIME_HOURS => 24,

            // How strongly the picker prefers a dinner that splits a bulk pack with
            // one already on the window, inside its fridge life (MM-11): that many
            // times its tickets. Ten was MM-11's constant, measured there: a pair
            // about 77% of the time against three dinners never cooked, while a
            // partner eaten last night still loses to variety. 1 means no
            // preference (MM-27). The fridge life is not this dial: a second half
            // past it is left out while anything else fits, whatever this says.
            self::KEY_RAW_SPLIT_PREFERENCE => PlanningRules::STARTING_RAW_SPLIT_PREFERENCE,

            // The Slack channel the plan and the reminders go to (MM-31). Empty
            // means the one in .env, SLACK_BOT_USER_DEFAULT_CHANNEL, for as long as
            // it stays empty: a household already posting keeps posting where it did
            // until it names another here. The bot token is not a setting: it stays
            // in .env.
            self::KEY_SLACK_CHANNEL => '',

            // How many unhealthy dinners in a row are fine before the picker looks for
            // something else (MM-48, decided in MM-43). 0 turns the rule off.
            self::KEY_UNHEALTHY_DINNERS_IN_A_ROW => PlanningRules::STARTING_UNHEALTHY_DINNERS_IN_A_ROW,
        ];
    }

    /**
     * Every setting, read in one query, while a read-only page is drawn (MM-14).
     *
     * @var array<string, mixed>|null
     */
    private static ?array $readOnce = null;

    public static function get(string $key): mixed
    {
        if (self::$readOnce !== null) {
            return self::$readOnce[$key] ?? self::defaults()[$key] ?? null;
        }

        return Setting::read($key, self::defaults()[$key] ?? null);
    }

    public static function set(string $key, mixed $value): void
    {
        Setting::write($key, $value);

        if (self::$readOnce !== null) {
            self::$readOnce[$key] = $value;
        }
    }

    /**
     * Run $read with every setting read once, up front, in a single query.
     *
     * Each accessor here is otherwise a query of its own, which is right for a
     * page that saves and re-reads, and wasteful for one that draws a dozen
     * cooks' names on a timer. The kitchen dashboard (MM-14) polls, so it draws
     * inside this and asks the database one question about settings per refresh
     * however many nights it shows. MM-13's reminders can do the same.
     *
     * Only for the length of the call, so nothing outside it can read a stale
     * value; a set() inside it is seen by the reads after it. Nested calls share
     * the outer read.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    public static function readingOnce(Closure $read): mixed
    {
        if (self::$readOnce !== null) {
            return $read();
        }

        self::$readOnce = Setting::map()->all();

        try {
            return $read();
        } finally {
            self::$readOnce = null;
        }
    }

    /**
     * The household's time zone: the one every displayed time is rendered in,
     * and the one the scheduler fires on.
     */
    public static function timeZone(): string
    {
        return (string) self::get(self::KEY_TIME_ZONE);
    }

    /**
     * The two cooks' names, keyed by CookAssignment value.
     *
     * @return array{me: string, partner: string}
     */
    public static function cookNames(): array
    {
        $names = (array) self::get(self::KEY_COOK_NAMES);
        $defaults = self::defaults()[self::KEY_COOK_NAMES];

        return [
            CookAssignment::Me->value => trim((string) ($names[CookAssignment::Me->value] ?? '')) ?:
                $defaults[CookAssignment::Me->value],
            CookAssignment::Partner->value => trim((string) ($names[CookAssignment::Partner->value] ?? '')) ?:
                $defaults[CookAssignment::Partner->value],
        ];
    }

    /**
     * What to call a night's cook on a page or in a Slack post: the household's
     * own name for the two people, and the enum's label for "together" and
     * "nobody", which are not people.
     *
     * Every reader that shows a cook to a human goes through here, so renaming a
     * cook in Settings renames them everywhere.
     */
    public static function cookLabel(CookAssignment $cook): string
    {
        return self::cookNames()[$cook->value] ?? $cook->label();
    }

    /**
     * What to call the people a recipe is tagged for (MM-15).
     *
     * CookableBy is a property of a recipe rather than of a night, but two of its
     * three cases are the same two people, so they are called by the household's
     * own names here as well — the rule is that anything showing a cook to a
     * person goes through this class. "Both" is not a person and keeps the tag's
     * own label.
     */
    public static function cookableByLabel(CookableBy $cookableBy): string
    {
        return match ($cookableBy) {
            CookableBy::Me => self::cookLabel(CookAssignment::Me),
            CookableBy::Partner => self::cookLabel(CookAssignment::Partner),
            CookableBy::Both => $cookableBy->label(),
        };
    }

    /**
     * When dinner is, as "HH:MM".
     */
    public static function dinnerTime(): string
    {
        return (string) self::get(self::KEY_DINNER_TIME);
    }

    /**
     * When the plan goes out, the evening before a shopping day, as "HH:MM".
     */
    public static function planPostTime(): string
    {
        return (string) self::get(self::KEY_PLAN_POST_TIME);
    }

    /**
     * When the daily "here's tonight's dinner" reminder goes out, as "HH:MM".
     */
    public static function dailyDinnerReminderTime(): string
    {
        return (string) self::get(self::KEY_DAILY_DINNER_REMINDER_TIME);
    }

    /**
     * When the daily "what to start ahead" reminder goes out, as "HH:MM" (MM-13).
     */
    public static function prepReminderTime(): string
    {
        return (string) self::get(self::KEY_PREP_REMINDER_TIME);
    }

    /**
     * The shopping windows, as a list of ['weekday' => Weekday, 'time' => 'HH:MM'],
     * in weekday order: Monday first, Sunday last.
     *
     * The order is settled here, on read, rather than on save. A new trip is
     * appended on the Settings page where the household added it, and the rows
     * already in the database were written unsorted — the starting defaults
     * themselves are stored Sunday-then-Wednesday — so sorting here puts what is
     * stored today in order too, and the stored shape needs no migration.
     *
     * Sorted by Weekday::isoNumber(), which is the order CookScheduleNight::week()
     * comes back in, so the app has one notion of week order. Every reader can
     * rely on it: MM-6 derives each window from this list, MM-9 and MM-13 the
     * evening before the shop.
     *
     * @return array<int, array{weekday: Weekday, time: string}>
     */
    public static function shoppingTimes(): array
    {
        $times = (array) self::get(self::KEY_SHOPPING_TIMES);

        $windows = array_map(fn (array $window) => [
            'weekday' => Weekday::from($window['weekday']),
            'time' => (string) $window['time'],
        ], $times);

        usort(
            $windows,
            fn (array $a, array $b) => $a['weekday']->isoNumber() <=> $b['weekday']->isoNumber(),
        );

        return $windows;
    }

    /**
     * The weekly prep block, as ['weekday' => Weekday, 'start' => 'HH:MM', 'end' => 'HH:MM'].
     *
     * @return array{weekday: Weekday, start: string, end: string}
     */
    public static function prepBlock(): array
    {
        $block = (array) self::get(self::KEY_PREP_BLOCK);

        return [
            'weekday' => Weekday::from($block['weekday']),
            'start' => (string) $block['start'],
            'end' => (string) $block['end'],
        ];
    }

    /**
     * The fallback fridge life for a raw split, in days.
     */
    public static function rawSplitFridgeLifeDays(): int
    {
        return (int) self::get(self::KEY_RAW_SPLIT_FRIDGE_LIFE_DAYS);
    }

    /**
     * The portion count at or below which the freezer stash counts as low (MM-12).
     */
    public static function lowFreezerStashPortions(): int
    {
        return (int) self::get(self::KEY_LOW_FREEZER_STASH_PORTIONS);
    }

    /**
     * The thaw time, in hours, a new freezer meal starts with (MM-25). Only a
     * pre-fill: a freezer meal's own thaw time is what the reminders read.
     */
    public static function defaultThawLeadTimeHours(): int
    {
        return (int) self::get(self::KEY_DEFAULT_THAW_LEAD_TIME_HOURS);
    }

    /**
     * How many times its tickets the picker gives a dinner that would split a bulk
     * pack inside its fridge life (MM-11, a setting since MM-27). 1 is no preference.
     */
    public static function rawSplitPreference(): int
    {
        return (int) self::get(self::KEY_RAW_SPLIT_PREFERENCE);
    }

    /**
     * How many unhealthy dinners in a row the household is fine with (MM-48). 0 means
     * they don't mind.
     */
    public static function unhealthyDinnersInARow(): int
    {
        return (int) self::get(self::KEY_UNHEALTHY_DINNERS_IN_A_ROW);
    }

    /**
     * How many days back "cooked recently" reaches, for the picker's variety rule.
     */
    public static function varietyLookbackDays(): int
    {
        return (int) self::get(self::KEY_VARIETY_LOOKBACK_DAYS);
    }

    /**
     * The most effort a recipe may demand on a night my partner cooks alone.
     */
    public static function partnerSoloEffortCap(): EffortTier
    {
        return EffortTier::from((string) self::get(self::KEY_PARTNER_SOLO_EFFORT_CAP));
    }

    /**
     * Is a freezer portion only spent on my partner's solo nights and on 15-minute
     * chaos nights? (MM-18)
     */
    public static function freezerMealsOnSoloOrChaosNightsOnly(): bool
    {
        return (bool) self::get(self::KEY_FREEZER_MEALS_ON_SOLO_OR_CHAOS_NIGHTS_ONLY);
    }

    /**
     * The store sections in the order the household walks them, for the grocery
     * list (MM-7).
     *
     * Anything not named here follows what is, alphabetically. Blanks are dropped
     * rather than becoming a section nothing matches.
     *
     * @return array<int, string>
     */
    public static function storeSectionOrder(): array
    {
        $sections = array_map(
            fn ($name) => is_string($name) ? trim($name) : '',
            (array) self::get(self::KEY_STORE_SECTION_ORDER),
        );

        return array_values(array_filter($sections, fn (string $name) => $name !== ''));
    }

    /**
     * The Slack channel every post goes to (MM-31): the one saved on the Settings
     * page, or, while none is, SLACK_BOT_USER_DEFAULT_CHANNEL from .env. Empty when
     * neither names one, which SlackBot refuses in words.
     */
    public static function slackChannel(): string
    {
        return self::savedSlackChannel() ?: self::slackChannelFromEnv();
    }

    /**
     * The channel saved on the Settings page, or "" when none is, which means the
     * one in .env. The page shows this, so an empty field stays empty and keeps
     * following .env however often the page is saved (MM-31 review, B2).
     */
    public static function savedSlackChannel(): string
    {
        $stored = self::get(self::KEY_SLACK_CHANNEL);

        return SlackChannel::tidy(is_string($stored) ? $stored : '');
    }

    /**
     * The channel in .env, which is only the starting point now (MM-31).
     */
    public static function slackChannelFromEnv(): string
    {
        $fromEnv = config('services.slack.notifications.channel');

        return SlackChannel::tidy(is_string($fromEnv) ? $fromEnv : '');
    }

    /**
     * Turn one of the stored "HH:MM" settings into an instant on a given date,
     * in the household time zone.
     *
     * This is the bridge between a stored wall-clock time and an absolute moment:
     * reminders and plan posts need "6:00 pm in the kitchen on this date", which
     * is a different instant in summer than in winter. The result is a Carbon in
     * the household zone — call ->utc() before storing it.
     *
     * $date is read as a calendar date: only its year, month and day are used,
     * and any time or time zone on it is ignored. That is deliberate. Converting
     * the instant instead would move the date — midnight UTC on the 14th is the
     * evening of the 13th in Toronto — and dinner would be announced a day early.
     */
    public static function at(string $time, DateTimeInterface $date): Carbon
    {
        return Carbon::instance(TimeOfDay::on($time, $date, self::timeZone()));
    }
}
