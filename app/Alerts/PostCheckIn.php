<?php

namespace App\Alerts;

use App\Enums\Weekday;
use App\Settings\TimeOfDay;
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
     * expected at the post time on the day before each shopping day.
     *
     * Weekdays are cron's own numbers, Sunday 0 to Saturday 6, in order. With the
     * starting settings (shops on Sunday and Wednesday, post at 19:00) that is
     * "0 19 * * 2,6": Tuesday and Saturday at 7:00 pm.
     *
     * @param  array<int, array{weekday: Weekday, time: string}>  $shoppingTimes  as HouseholdSettings::shoppingTimes()
     */
    public static function cron(array $shoppingTimes, string $postTime): string
    {
        [$hour, $minute] = self::hourAndMinute($postTime);

        $days = array_map(
            fn (Weekday $weekday): int => $weekday->carbonDayOfWeek(),
            self::postDays($shoppingTimes),
        );

        sort($days);

        return sprintf('%d %d * * %s', $minute, $hour, implode(',', $days));
    }

    /**
     * The same schedule in words: "7:00 pm on Tuesday and Saturday".
     *
     * @param  array<int, array{weekday: Weekday, time: string}>  $shoppingTimes
     */
    public static function describe(array $shoppingTimes, string $postTime): string
    {
        self::hourAndMinute($postTime);

        $days = self::postDays($shoppingTimes);

        usort($days, fn (Weekday $a, Weekday $b): int => $a->isoNumber() <=> $b->isoNumber());

        $names = array_map(fn (Weekday $weekday): string => $weekday->label(), $days);
        $last = array_pop($names);

        return sprintf(
            '%s on %s',
            TimeOfDay::label($postTime),
            $names === [] ? $last : implode(', ', $names).' and '.$last,
        );
    }

    /**
     * The days a post goes out: the day before each shopping day, each once.
     *
     * @param  array<int, array{weekday: Weekday, time: string}>  $shoppingTimes
     * @return array<int, Weekday>
     */
    private static function postDays(array $shoppingTimes): array
    {
        if ($shoppingTimes === []) {
            throw new InvalidArgumentException('There are no shopping days, so no post is ever expected.');
        }

        $days = [];

        foreach ($shoppingTimes as $time) {
            $before = $time['weekday']->isoNumber() === 1 ? 7 : $time['weekday']->isoNumber() - 1;

            foreach (Weekday::cases() as $weekday) {
                if ($weekday->isoNumber() === $before) {
                    $days[$weekday->value] = $weekday;
                }
            }
        }

        return array_values($days);
    }

    /**
     * @return array{0: int, 1: int}
     */
    private static function hourAndMinute(string $time): array
    {
        $normalized = TimeOfDay::normalize($time);

        if ($normalized === null) {
            throw new InvalidArgumentException(sprintf('"%s" is not a time written HH:MM.', $time));
        }

        [$hour, $minute] = array_map('intval', explode(':', $normalized));

        return [$hour, $minute];
    }
}
