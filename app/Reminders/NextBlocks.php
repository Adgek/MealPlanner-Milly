<?php

namespace App\Reminders;

use App\Enums\Weekday;
use App\Planning\CalendarDate;
use App\Settings\HouseholdSettings;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * When the next shop and the next prep block are, as moments on the kitchen
 * clock (MM-14).
 *
 * Read from the household's shopping times and prep block (MM-4), so there is no
 * weekday or time in here: change the shopping days to Tuesday and Friday and
 * the answers follow. Constructed from plain values and unit-tested with no
 * database; fromSettings() is the household's own. MM-13's "remind us of the
 * shopping and prep blocks" can ask the same questions.
 *
 * Which nights a shop buys for is not decided here: that is ShoppingCalendar's,
 * from the shopping days alone (MM-6).
 */
final class NextBlocks
{
    /**
     * @param  array<int, array{weekday: Weekday, time: string}>  $shoppingTimes
     * @param  array{weekday: Weekday, start: string, end: string}  $prepBlock
     */
    public function __construct(
        private readonly array $shoppingTimes,
        private readonly array $prepBlock,
        private readonly string $timeZone,
    ) {}

    public static function fromSettings(): self
    {
        return new self(
            HouseholdSettings::shoppingTimes(),
            HouseholdSettings::prepBlock(),
            HouseholdSettings::timeZone(),
        );
    }

    /**
     * The next shop: today's until its time has gone by, then the one after.
     *
     * A shop counts for the whole minute it starts in, so at 10:00 the 10:00 shop
     * is still the next one.
     */
    public function nextShop(DateTimeInterface $now): CarbonImmutable
    {
        $now = $this->onTheKitchenClock($now)->startOfMinute();
        $today = CalendarDate::of($now);

        for ($offset = 0; $offset <= 7; $offset++) {
            $shop = $this->shopOn($today->addDays($offset));

            if ($shop !== null && $shop->greaterThanOrEqualTo($now)) {
                return $shop;
            }
        }

        // Unreachable while there is a shopping day, and MM-4 refuses a week without one.
        throw new \LogicException('The household has no shopping day.');
    }

    /**
     * When the shop on a date is, or null when nobody shops that day.
     */
    public function shopOn(DateTimeInterface $date): ?CarbonImmutable
    {
        $weekday = Weekday::fromDate(CalendarDate::of($date));

        foreach ($this->shoppingTimes as $shop) {
            if ($shop['weekday'] === $weekday) {
                return $this->at($shop['time'], $date);
            }
        }

        return null;
    }

    /**
     * The next prep block, as [start, end]: this one while it is under way, the
     * next once it has ended.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function nextPrepBlock(DateTimeInterface $now): array
    {
        $now = $this->onTheKitchenClock($now);
        $today = CalendarDate::of($now);

        for ($offset = 0; $offset <= 7; $offset++) {
            $date = $today->addDays($offset);

            if (Weekday::fromDate($date) !== $this->prepBlock['weekday']) {
                continue;
            }

            $start = $this->at($this->prepBlock['start'], $date);
            $end = $this->at($this->prepBlock['end'], $date);

            if ($end->greaterThan($now)) {
                return [$start, $end];
            }
        }

        throw new \LogicException('The prep block has no weekday.');
    }

    public function isPrepBlockUnderway(DateTimeInterface $now): bool
    {
        [$start] = $this->nextPrepBlock($now);

        return $start->lessThanOrEqualTo($this->onTheKitchenClock($now));
    }

    /**
     * A day, said the way the kitchen says it: "Today", "Tomorrow", "Wed 14 Jan".
     */
    public static function dayWords(DateTimeInterface $date, DateTimeInterface $today): string
    {
        return match (CalendarDate::daysBetween($today, $date)) {
            0 => 'Today',
            1 => 'Tomorrow',
            default => CalendarDate::of($date)->format('D j M'),
        };
    }

    /**
     * A span of the kitchen clock, said so it cannot be misread: "8:00–9:00 pm",
     * and "10:00 am–1:00 pm" when it crosses noon (MM-12 review) — "10:00–1:00 pm"
     * reads as an evening.
     */
    public static function timeRange(DateTimeInterface $start, DateTimeInterface $end): string
    {
        return $start->format('a') === $end->format('a')
            ? $start->format('g:i').'–'.$end->format('g:i a')
            : $start->format('g:i a').'–'.$end->format('g:i a');
    }

    private function at(string $time, DateTimeInterface $date): CarbonImmutable
    {
        [$hour, $minute] = array_pad(explode(':', $time, 2), 2, '0');
        $day = CalendarDate::of($date);

        return CarbonImmutable::create($day->year, $day->month, $day->day, (int) $hour, (int) $minute, 0, $this->timeZone);
    }

    private function onTheKitchenClock(DateTimeInterface $now): CarbonImmutable
    {
        return CarbonImmutable::instance($now)->setTimezone($this->timeZone);
    }
}
