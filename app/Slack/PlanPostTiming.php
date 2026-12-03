<?php

namespace App\Slack;

use App\Enums\Weekday;
use App\Planning\CalendarDate;
use App\Planning\ShoppingCalendar;
use App\Planning\ShoppingWindow;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * When the plan post for a shop is due, and which shops a given moment is about.
 *
 * The plan goes out the evening before each shopping day, at the household's
 * plan-post time (`plan_post_time`, 7:00 pm by default), and stays due until the
 * shop's own time (`shopping_times`, Sunday 10:00 by default). Two things follow:
 *
 *   - the post is **late, never early**: a scheduler that was off at 7:00 pm posts
 *     when it next runs, even on the morning of the shop, as long as the household
 *     has not gone shopping yet. A post time that does not exist on the night the
 *     clocks go forward resolves to the hour after it, never to the hour before;
 *   - **two shops can be due at once** when shops are on consecutive days and the
 *     post time is earlier in the day than the first shop. Both are returned, the
 *     earlier first, so neither waits on the other.
 *
 * Plain values only: the shopping times, the post time and the zone are arguments,
 * and nothing reads the database. That is what lets every edge of the schedule be
 * unit-tested (AGENTS.md).
 */
final class PlanPostTiming
{
    /**
     * The windows whose post is due at this moment, the earliest shop first.
     *
     * Only today's shop and tomorrow's can be due: a shop's post becomes due on the day
     * before it, and stops when the shop starts.
     *
     * @param  array<int, array{weekday: Weekday, time: string}>  $shoppingTimes  as HouseholdSettings::shoppingTimes()
     * @return array<int, ShoppingWindow>
     */
    public static function due(
        DateTimeInterface $now,
        array $shoppingTimes,
        string $postTime,
        string $timeZone,
    ): array {
        $calendar = ShoppingCalendar::fromShoppingTimes($shoppingTimes);
        $at = CarbonImmutable::instance($now)->setTimezone($timeZone);
        $today = CalendarDate::in($now, $timeZone);

        $due = [];

        foreach ([$today, $today->addDay()] as $day) {
            if (! $calendar->isShoppingDay($day)) {
                continue;
            }

            if ($at->greaterThanOrEqualTo(self::postsAt($day, $postTime, $timeZone))
                && $at->lessThan(self::shopStartsAt($day, $shoppingTimes, $timeZone))) {
                $due[] = $calendar->windowFor($day);
            }
        }

        return $due;
    }

    /**
     * The next shop whose post has not come due yet, and when it will.
     *
     * Used to say what the scheduler is waiting for when nothing is due.
     *
     * @param  array<int, array{weekday: Weekday, time: string}>  $shoppingTimes
     * @return array{shop: CarbonImmutable, postsAt: CarbonImmutable}
     */
    public static function nextPost(
        DateTimeInterface $now,
        array $shoppingTimes,
        string $postTime,
        string $timeZone,
    ): array {
        $calendar = ShoppingCalendar::fromShoppingTimes($shoppingTimes);
        $at = CarbonImmutable::instance($now)->setTimezone($timeZone);
        $day = CalendarDate::in($now, $timeZone);

        // Eight days always reaches a shopping day whose evening before is still ahead.
        for ($ahead = 0; $ahead <= 8; $ahead++, $day = $day->addDay()) {
            if ($calendar->isShoppingDay($day) && self::postsAt($day, $postTime, $timeZone)->greaterThan($at)) {
                return ['shop' => $day, 'postsAt' => self::postsAt($day, $postTime, $timeZone)];
            }
        }

        throw new InvalidArgumentException('There is no shopping day in the coming week to post a plan for.');
    }

    /**
     * The moment the plan for a shop is due: the evening before, at the post time,
     * on the household's clock.
     */
    public static function postsAt(DateTimeInterface $shop, string $postTime, string $timeZone): CarbonImmutable
    {
        return self::momentOn(CalendarDate::of($shop)->subDay(), $postTime, $timeZone);
    }

    /**
     * When the shop itself begins: its day at the household's time for that weekday.
     * A post after that would be about a shop the household has already done.
     *
     * @param  array<int, array{weekday: Weekday, time: string}>  $shoppingTimes
     */
    public static function shopStartsAt(DateTimeInterface $shop, array $shoppingTimes, string $timeZone): CarbonImmutable
    {
        $date = CalendarDate::of($shop);
        $weekday = Weekday::fromDate($date);

        foreach ($shoppingTimes as $time) {
            if ($time['weekday'] === $weekday) {
                return self::momentOn($date, $time['time'], $timeZone);
            }
        }

        throw new InvalidArgumentException(sprintf(
            '%s is not a shopping day, so it has no shopping time.',
            $date->format('D j M'),
        ));
    }

    /**
     * A calendar date and an "HH:MM" time, as one moment in a zone.
     *
     * @throws InvalidArgumentException when the time is not written HH:MM
     */
    private static function momentOn(CarbonImmutable $date, string $time, string $timeZone): CarbonImmutable
    {
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time, $parts) !== 1) {
            throw new InvalidArgumentException(sprintf('"%s" is not a time written HH:MM.', $time));
        }

        return CarbonImmutable::create(
            (int) $date->format('Y'),
            (int) $date->format('n'),
            (int) $date->format('j'),
            (int) $parts[1],
            (int) $parts[2],
            0,
            $timeZone,
        );
    }
}
