<?php

namespace App\Slack;

use App\Planning\CalendarDate;
use App\Planning\ShoppingCalendar;
use App\Planning\ShoppingWindow;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * When the plan post for a shop is due, and which shop a given moment is about.
 *
 * The plan goes out the evening before each shopping day, at the household's
 * plan-post time (`plan_post_time`, 7:00 pm by default). So a shop on day S is
 * due from S-1 at that time until S begins. Two things follow:
 *
 *   - the post is **late, never early**: a scheduler that was off at 7:00 pm
 *     posts when it next runs, as long as the shop has not started yet;
 *   - the due ranges of two shops never overlap, because each one ends where
 *     its own shop begins. Consecutive shopping days (Mon and Tue) give Monday's
 *     evening to Tuesday's window, and Monday's window is due the evening before.
 *
 * Plain values only: the calendar is handed in, the zone and the post time are
 * arguments, and nothing reads the database. That is what lets every edge of
 * the schedule be unit-tested (AGENTS.md).
 */
final class PlanPostTiming
{
    /**
     * The window whose post is due at this moment, or null when none is.
     *
     * Only the next shop after today can be due: a shop's post is due from the
     * evening before it, so the shop today has already started and the one after
     * it is not yet due on any day before its own evening.
     */
    public static function dueAt(
        DateTimeInterface $now,
        ShoppingCalendar $calendar,
        string $postTime,
        string $timeZone,
    ): ?ShoppingWindow {
        $shop = self::nextShopAfter($now, $calendar, $timeZone);
        $at = CarbonImmutable::instance($now)->setTimezone($timeZone);

        if ($at->lessThan(self::postsAt($shop, $postTime, $timeZone))
            || $at->greaterThanOrEqualTo(self::shopStarts($shop, $timeZone))) {
            return null;
        }

        return $calendar->windowFor($shop);
    }

    /**
     * The next shop the household has not yet reached, and when its post is due.
     *
     * Used to say what the scheduler is waiting for when nothing is due.
     *
     * @return array{shop: CarbonImmutable, postsAt: CarbonImmutable}
     */
    public static function nextPost(
        DateTimeInterface $now,
        ShoppingCalendar $calendar,
        string $postTime,
        string $timeZone,
    ): array {
        $shop = self::nextShopAfter($now, $calendar, $timeZone);

        return [
            'shop' => $shop,
            'postsAt' => self::postsAt($shop, $postTime, $timeZone),
        ];
    }

    /**
     * The moment the plan for a shop is due: the evening before, at the post time,
     * on the household's clock.
     */
    public static function postsAt(DateTimeInterface $shop, string $postTime, string $timeZone): CarbonImmutable
    {
        return self::momentOn(
            CalendarDate::of($shop)->subDay(),
            $postTime,
            $timeZone,
        );
    }

    /**
     * The next shopping day strictly after the kitchen's date today.
     *
     * Strictly: on a shopping day the shop is already under way, so the question
     * is about the next one (ShoppingCalendar::nextShoppingDateAfter()).
     */
    private static function nextShopAfter(
        DateTimeInterface $now,
        ShoppingCalendar $calendar,
        string $timeZone,
    ): CarbonImmutable {
        return $calendar->nextShoppingDateAfter(CalendarDate::in($now, $timeZone));
    }

    /**
     * When the shop itself begins: midnight at the start of its day. A post due
     * after that would be about a shop already under way.
     */
    private static function shopStarts(DateTimeInterface $shop, string $timeZone): CarbonImmutable
    {
        return self::momentOn(CalendarDate::of($shop), '00:00', $timeZone);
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
