<?php

namespace App\Alerts;

use App\Enums\Weekday;
use App\Slack\PlanPostTiming;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * The rules of the missed-post alert (MM-10), with no database and no framework.
 *
 * After each shopping-day post goes out, the house pings an outside dead man's switch.
 * The service knows when to expect it, and alerts the household when a ping does not
 * come: the machine was off, offline, or Slack kept refusing the post. That last part
 * is why the alert has to live outside: a machine that is off cannot raise its own.
 *
 * Two rules live here:
 *
 *   - **which shops are owed a ping** (owed()): a shop whose post is due right now,
 *     that Slack has confirmed, and that has not been checked in yet. So each shop is
 *     pinged once, a post Slack never confirmed is never vouched for, and a post that
 *     went out early by hand (`--now`) is checked in when it falls due, which is when
 *     the service is expecting it;
 *   - **the schedule to give the service** (cron(), describe()): the evening before
 *     each shopping day at the plan-post time, on the kitchen clock. It is derived
 *     from the same two settings MM-9's post reads, so when the household changes
 *     them, `milly:doctor` prints the new schedule to paste into the service.
 */
final class PostCheckIn
{
    /**
     * The shops to ping for now, in the order given.
     *
     * @param  array<int, CarbonImmutable>  $dueShops  shopping dates whose post is due now (PlanPostTiming::due())
     * @param  array<string, array{posted: bool, checkedIn: bool}>  $records  by shopping date, "Y-m-d"; a shop with no record has not been posted
     * @return array<int, CarbonImmutable>
     */
    public static function owed(array $dueShops, array $records): array
    {
        return array_values(array_filter($dueShops, function (CarbonImmutable $shop) use ($records): bool {
            $record = $records[$shop->toDateString()] ?? null;

            return $record !== null && $record['posted'] && ! $record['checkedIn'];
        }));
    }

    /**
     * The service's schedule, as a cron expression on the kitchen clock: one ping
     * expected at each moment a post becomes due.
     *
     * Weekdays are cron's own numbers, Sunday 0 to Saturday 6, in order. With the
     * starting settings (shops on Sunday and Wednesday, post at 19:00) that is
     * "0 19 * * 2,6": Tuesday and Saturday at 7:00 pm.
     *
     * @param  array<int, array{weekday: Weekday, time: string}>  $shoppingTimes  as HouseholdSettings::shoppingTimes()
     */
    public static function cron(array $shoppingTimes, string $postTime): string
    {
        $moments = self::postMoments($shoppingTimes, $postTime);
        $days = array_values(array_unique(array_map(fn (CarbonImmutable $moment): int => $moment->dayOfWeek, $moments)));

        sort($days);

        return sprintf('%d %d * * %s', $moments[0]->minute, $moments[0]->hour, implode(',', $days));
    }

    /**
     * The same schedule in words: "7:00 pm on Tuesday and Saturday".
     *
     * @param  array<int, array{weekday: Weekday, time: string}>  $shoppingTimes
     */
    public static function describe(array $shoppingTimes, string $postTime): string
    {
        $moments = self::postMoments($shoppingTimes, $postTime);

        usort($moments, fn (CarbonImmutable $a, CarbonImmutable $b): int => $a->dayOfWeekIso <=> $b->dayOfWeekIso);

        $names = array_values(array_unique(array_map(fn (CarbonImmutable $moment): string => $moment->format('l'), $moments)));
        $last = array_pop($names);

        return sprintf(
            '%s on %s',
            $moments[0]->format('g:i a'),
            $names === [] ? $last : implode(', ', $names).' and '.$last,
        );
    }

    /**
     * When the post for a shop on each shopping weekday falls due, worked out by the
     * post's own rule (PlanPostTiming::postsAt()), so the schedule given to the
     * service cannot drift from when the post really goes out (MM-10 review).
     *
     * Each shopping weekday is placed in one fixed week, and the moment is read on a
     * clock with no daylight saving: only its weekday, hour and minute are used.
     *
     * @param  array<int, array{weekday: Weekday, time: string}>  $shoppingTimes
     * @return array<int, CarbonImmutable>
     */
    private static function postMoments(array $shoppingTimes, string $postTime): array
    {
        if ($shoppingTimes === []) {
            throw new InvalidArgumentException('There are no shopping days, so no post is ever expected.');
        }

        // Monday 5 January 2026: any week would do.
        $monday = CarbonImmutable::create(2026, 1, 5, 0, 0, 0, 'UTC');

        return array_map(
            fn (array $time): CarbonImmutable => PlanPostTiming::postsAt(
                $monday->addDays($time['weekday']->isoNumber() - 1),
                $postTime,
                'UTC',
            ),
            array_values($shoppingTimes),
        );
    }
}
