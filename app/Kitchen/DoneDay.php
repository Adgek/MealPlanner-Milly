<?php

namespace App\Kitchen;

use App\Planning\CalendarDate;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * The day "done" records on a kitchen project, and when "done" is refused (MM-12
 * review). Plain values, unit-tested (tests/Unit/Kitchen/DoneDayTest.php).
 *
 * The day recorded is what the next due date counts from (ProjectCadence), so it
 * has to be the day the batch belongs to, not the day somebody remembered to tap:
 *
 *   - **on the block's day or after it, the block's day.** A weekly hummus made on
 *     Monday night's block and tapped on Tuesday morning was otherwise due next
 *     Tuesday, missed next Monday's block and landed a fortnight out;
 *   - **before the block, the day it was made** (today): made early, it is due
 *     early, which can only bring its next block nearer;
 *   - **refused before the shop that buys for it**: the ingredients are not in the
 *     house, so it is a mis-tap — and a plan's block can be a week ahead;
 *   - **refused once the window is over**: the plan page no longer shows it, and the
 *     project's editor is where a late record is put right.
 */
final class DoneDay
{
    public static function for(
        string $project,
        DateTimeInterface $today,
        DateTimeInterface $prepDate,
        DateTimeInterface $shoppingDate,
        DateTimeInterface $lastNight,
    ): CarbonImmutable {
        $today = CalendarDate::of($today);
        $prepDate = CalendarDate::of($prepDate);

        if ($today->lessThan(CalendarDate::of($shoppingDate))) {
            throw ProjectException::notYet($project, $prepDate, $shoppingDate);
        }

        if ($today->greaterThan(CalendarDate::of($lastNight))) {
            throw ProjectException::windowOver($project, $prepDate);
        }

        return $today->lessThan($prepDate) ? $today : $prepDate;
    }

    /**
     * Can "done" be marked today? The same rule, asked before a button is shown.
     */
    public static function allows(
        DateTimeInterface $today,
        DateTimeInterface $shoppingDate,
        DateTimeInterface $lastNight,
    ): bool {
        $today = CalendarDate::of($today);

        return ! $today->lessThan(CalendarDate::of($shoppingDate))
            && ! $today->greaterThan(CalendarDate::of($lastNight));
    }
}
