<?php

namespace App\Planning;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Which nights, in words: "Mon 12 Jan to Wed 14 Jan", or "Mon 12 Jan and
 * Wed 14 Jan" when there is a gap.
 *
 * A plan's stored first and last night bracket the nights it holds; they are not
 * a promise that it holds every night between (docs/decisions.md, "What MM-20
 * added"). When the shopping days change, MM-6 lets the newer plan take nights
 * off an older one, and a night taken from the middle leaves the older plan
 * holding both ends. So anything that tells the household which nights a shop
 * is for says it from the nights themselves, through here — runs of consecutive
 * dates — rather than from the two columns, and a gap is never papered over
 * with "to".
 *
 * Plain values in, a string out, so the wording is unit-tested (AGENTS.md).
 */
final class NightRuns
{
    /**
     * @param  iterable<DateTimeInterface>  $nights  in any order; repeats count once
     */
    public static function label(iterable $nights): string
    {
        $runs = array_map(
            fn (array $run) => count($run) === 1
                ? $run[0]->format('D j M')
                : $run[0]->format('D j M').' to '.$run[count($run) - 1]->format('D j M'),
            self::runs($nights),
        );

        return match (count($runs)) {
            0 => 'no nights',
            1 => $runs[0],
            default => implode(', ', array_slice($runs, 0, -1)).' and '.$runs[count($runs) - 1],
        };
    }

    /**
     * How many different nights there are.
     *
     * @param  iterable<DateTimeInterface>  $nights
     */
    public static function count(iterable $nights): int
    {
        return count(self::sorted($nights));
    }

    /**
     * The nights split wherever one is not the day after the last.
     *
     * @param  iterable<DateTimeInterface>  $nights
     * @return array<int, array<int, CarbonImmutable>>
     */
    private static function runs(iterable $nights): array
    {
        $runs = [];

        foreach (self::sorted($nights) as $night) {
            $last = $runs === [] ? null : end($runs[count($runs) - 1]);

            if ($last !== null && CalendarDate::daysBetween($last, $night) === 1) {
                $runs[count($runs) - 1][] = $night;
            } else {
                $runs[] = [$night];
            }
        }

        return $runs;
    }

    /**
     * @param  iterable<DateTimeInterface>  $nights
     * @return array<int, CarbonImmutable>
     */
    private static function sorted(iterable $nights): array
    {
        $byDate = [];

        foreach ($nights as $night) {
            $date = CalendarDate::of($night);
            $byDate[$date->toDateString()] = $date;
        }

        ksort($byDate);

        return array_values($byDate);
    }
}
