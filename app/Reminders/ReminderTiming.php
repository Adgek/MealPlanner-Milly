<?php

namespace App\Reminders;

use App\Enums\ReminderKind;
use App\Enums\Weekday;
use App\Planning\CalendarDate;
use App\Settings\HouseholdSettings;
use App\Settings\TimeOfDay;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * When each Slack reminder is due (MM-13).
 *
 * Every reminder is **late, never early**, like MM-9's post: due from its own time
 * on the kitchen clock until it stops being any use, so a scheduler that was off at
 * the time sends it when it is next up. The record of what was sent
 * (`reminder_posts`) keeps it to once. The spans:
 *
 *   - **prep**: from `prep_reminder_time` until midnight. It lists everything that
 *     has to be started from its time on this day until the same time tomorrow
 *     (prepCovers()), so every start is in exactly one prep reminder, before it;
 *   - **dinner**: from `daily_dinner_reminder_time` until `dinner_time`, because
 *     after dinner it is no use. A reminder set at or after dinner time is due
 *     until midnight instead, rather than never;
 *   - **shop**: on a shopping day, from the shop's own time until midnight;
 *   - **prep block**: on its weekday, from the block's start until its end.
 *
 * None of them runs past midnight, so the only day a moment can be due for is the
 * kitchen's own date — `CalendarDate::in($now, $timeZone)`: at 7:30 pm in Toronto,
 * already tomorrow in UTC, it is still today.
 *
 * Plain values only, so every edge is unit-tested with no database (AGENTS.md);
 * fromSettings() reads the household's. No weekday or time is written here.
 */
final class ReminderTiming
{
    /**
     * @param  array<int, array{weekday: Weekday, time: string}>  $shoppingTimes  as HouseholdSettings::shoppingTimes()
     * @param  array{weekday: Weekday, start: string, end: string}  $prepBlock  as HouseholdSettings::prepBlock()
     */
    public function __construct(
        public readonly string $dinnerTime,
        public readonly string $dinnerReminderTime,
        public readonly string $prepReminderTime,
        public readonly array $shoppingTimes,
        public readonly array $prepBlock,
        public readonly string $timeZone,
    ) {}

    public static function fromSettings(): self
    {
        return new self(
            dinnerTime: HouseholdSettings::dinnerTime(),
            dinnerReminderTime: HouseholdSettings::dailyDinnerReminderTime(),
            prepReminderTime: HouseholdSettings::prepReminderTime(),
            shoppingTimes: HouseholdSettings::shoppingTimes(),
            prepBlock: HouseholdSettings::prepBlock(),
            timeZone: HouseholdSettings::timeZone(),
        );
    }

    /**
     * Every reminder a kitchen day has, in the order they go out.
     *
     * @return array<int, ReminderSlot>
     */
    public function slotsOn(DateTimeInterface $day): array
    {
        $day = CalendarDate::of($day);
        $midnight = $this->at('00:00', $day->addDay());
        $weekday = Weekday::fromDate($day);

        $slots = [new ReminderSlot(ReminderKind::Prep, $day, $this->at($this->prepReminderTime, $day), $midnight)];

        foreach ($this->shoppingTimes as $shop) {
            if ($shop['weekday'] === $weekday) {
                $slots[] = new ReminderSlot(ReminderKind::Shop, $day, $this->at($shop['time'], $day), $midnight);
            }
        }

        if ($this->prepBlock['weekday'] === $weekday) {
            $slots[] = new ReminderSlot(
                ReminderKind::PrepBlock,
                $day,
                $this->at($this->prepBlock['start'], $day),
                $this->at($this->prepBlock['end'], $day),
            );
        }

        $reminder = $this->at($this->dinnerReminderTime, $day);
        $dinner = $this->at($this->dinnerTime, $day);
        $slots[] = new ReminderSlot(ReminderKind::Dinner, $day, $reminder, $reminder->lessThan($dinner) ? $dinner : $midnight);

        // In the order they go out; two at the same minute in the enum's order.
        $order = array_flip(ReminderKind::values());
        usort($slots, fn (ReminderSlot $a, ReminderSlot $b) => [$a->from->getTimestamp(), $order[$a->kind->value]]
            <=> [$b->from->getTimestamp(), $order[$b->kind->value]]);

        return $slots;
    }

    /**
     * The one slot of this kind on this day, or null when the day has none (no
     * shop, no prep block).
     */
    public function slot(ReminderKind $kind, DateTimeInterface $day): ?ReminderSlot
    {
        foreach ($this->slotsOn($day) as $slot) {
            if ($slot->kind === $kind) {
                return $slot;
            }
        }

        return null;
    }

    /**
     * The reminders due at this moment, in the order they go out.
     *
     * @return array<int, ReminderSlot>
     */
    public function due(DateTimeInterface $now): array
    {
        return array_values(array_filter(
            $this->slotsOn($this->today($now)),
            fn (ReminderSlot $slot) => $slot->isDueAt($now),
        ));
    }

    /**
     * The starts a day's prep reminder lists: from its own time that day up to,
     * not including, the same time the next day, when the next one takes over.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function prepCovers(DateTimeInterface $day): array
    {
        $day = CalendarDate::of($day);

        return [$this->at($this->prepReminderTime, $day), $this->at($this->prepReminderTime, $day->addDay())];
    }

    /** The kitchen's date at this moment. */
    public function today(DateTimeInterface $now): CarbonImmutable
    {
        return CalendarDate::in($now, $this->timeZone);
    }

    private function at(string $time, CarbonImmutable $day): CarbonImmutable
    {
        return TimeOfDay::on($time, $day, $this->timeZone);
    }
}
