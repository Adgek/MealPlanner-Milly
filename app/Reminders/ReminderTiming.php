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
     * How far back a prep reminder ever reaches, in days: the longest lead the editors
     * allow, and a day for a dinner just after midnight and the clocks. A start further
     * back than this belongs to a dinner that has already been eaten.
     */
    public const LOOK_BACK_DAYS = AheadOfDinner::LONGEST_LEAD_HOURS / 24 + 1;

    /**
     * The starts a day's prep reminder lists, as [from, until).
     *
     * **It starts where the last prep reminder sent stopped** (`$lastCoveredUntil`, its
     * `reminder_posts.covers_until`), not at today's setting, and runs to the prep time
     * tomorrow (MM-13 review, B1). So every start lands in one reminder that was sent:
     *
     *   - the time moved later (8:00 am to 8:00 pm): today's begins at 8:00 am, where
     *     yesterday's stopped, and the 6:00 pm soak is in it, late;
     *   - the time moved earlier (8:00 pm to 8:00 am): today's begins at 8:00 pm, where
     *     yesterday's stopped, so nothing is said twice;
     *   - a missed day: today's begins where the last one sent stopped, so a start in the
     *     small hours of the missed day's span is still said.
     *
     * With nothing sent before, it starts at today's prep time. It never reaches back
     * more than LOOK_BACK_DAYS, and is empty when the last one already reaches past
     * tomorrow's prep time.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function prepCovers(DateTimeInterface $day, ?DateTimeInterface $lastCoveredUntil = null): array
    {
        $day = CalendarDate::of($day);
        $until = $this->at($this->prepReminderTime, $day->addDay());
        $floor = $this->at('00:00', $day->subDays((int) self::LOOK_BACK_DAYS));

        $from = $lastCoveredUntil === null
            ? $this->at($this->prepReminderTime, $day)
            : CarbonImmutable::instance($lastCoveredUntil)->setTimezone($this->timeZone);

        $from = $from->lessThan($floor) ? $floor : $from;

        return [$from->greaterThan($until) ? $until : $from, $until];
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
