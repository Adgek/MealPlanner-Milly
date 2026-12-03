<?php

use App\Enums\Weekday;
use App\Slack\PlanPostTiming;
use Carbon\CarbonImmutable;

/*
 * Which shop's plan is due at a given moment (MM-9).
 *
 * The household's own shops are Sunday and Wednesday, the plan goes out at 7:00 pm
 * the evening before, and the zone is Toronto. Everything here is plain values with
 * no database and no framework (AGENTS.md): the calendar is built by hand, and the
 * moment is a string the zone is applied to.
 */

const TIMING_POST_TIME = '19:00';
const TIMING_ZONE = 'America/Toronto';

/**
 * The shop a moment is about, as its shopping date, or null when nothing is due.
 */
function dueShop(string $moment, string $postTime = TIMING_POST_TIME): ?string
{
    $window = PlanPostTiming::dueAt(
        CarbonImmutable::parse($moment, TIMING_ZONE),
        aShoppingCalendar(Weekday::Sunday, Weekday::Wednesday),
        $postTime,
        TIMING_ZONE,
    );

    return $window?->shoppingDate->toDateString();
}

it('is due the evening before a shop, at the post time', function () {
    // Tuesday evening is the evening before Wednesday's shop.
    expect(dueShop('2026-01-13 19:00:00'))->toBe('2026-01-14');
});

it('is not due a minute before the post time', function () {
    expect(dueShop('2026-01-13 18:59:59'))->toBeNull();
});

it('stays due for the rest of the evening, and until the shop begins', function () {
    expect(dueShop('2026-01-13 23:59:59'))->toBe('2026-01-14');
});

it('is no longer due once the shop has begun', function () {
    // Wednesday's shop is under way: its plan has had its chance.
    expect(dueShop('2026-01-14 00:00:00'))->toBeNull()
        ->and(dueShop('2026-01-14 05:00:00'))->toBeNull();
});

it('is not due on a day with no shop the next morning', function () {
    // Monday evening: Wednesday's shop is still two days off.
    expect(dueShop('2026-01-12 19:00:00'))->toBeNull();
});

it('posts the Sunday window on Saturday evening, not on Sunday', function () {
    expect(dueShop('2026-01-10 19:00:00'))->toBe('2026-01-11')
        ->and(dueShop('2026-01-11 19:00:00'))->toBeNull();
});

it('is not due on the shopping day itself, even in the evening', function () {
    // Sunday evening's post is for Wednesday's shop, which is two days on, so it
    // is not due until Tuesday.
    expect(dueShop('2026-01-11 19:00:00'))->toBeNull()
        ->and(dueShop('2026-01-13 19:00:00'))->toBe('2026-01-14');
});

it('reads the moment on the kitchen clock, not in UTC', function () {
    // 7:00 pm on Tuesday 13 January in Toronto is 00:00 UTC on Wednesday 14 January.
    // In UTC it is already the shopping day, and the post would be missed.
    $utc = CarbonImmutable::parse('2026-01-14 00:00:00', 'UTC');

    $window = PlanPostTiming::dueAt($utc, aShoppingCalendar(Weekday::Sunday, Weekday::Wednesday), TIMING_POST_TIME, TIMING_ZONE);

    expect($window?->shoppingDate->toDateString())->toBe('2026-01-14');
});

it('follows a changed post time', function () {
    expect(dueShop('2026-01-13 18:30:00', '18:30'))->toBe('2026-01-14')
        ->and(dueShop('2026-01-13 18:29:59', '18:30'))->toBeNull()
        ->and(dueShop('2026-01-13 20:00:00', '20:00'))->toBe('2026-01-14');
});

it('handles back-to-back shopping days: each shop is due the evening before it', function () {
    $calendar = aShoppingCalendar(Weekday::Monday, Weekday::Tuesday);

    // Monday's evening posts Tuesday's window, and Tuesday's shop starts after it.
    $window = PlanPostTiming::dueAt(
        CarbonImmutable::parse('2026-01-12 19:00:00', TIMING_ZONE),
        $calendar,
        TIMING_POST_TIME,
        TIMING_ZONE,
    );

    expect($window?->shoppingDate->toDateString())->toBe('2026-01-13')
        // On Tuesday that shop is under way. The next one is Monday the 19th, whose
        // post is due on the Sunday evening, so nothing is due on Tuesday night.
        ->and(PlanPostTiming::dueAt(
            CarbonImmutable::parse('2026-01-13 19:00:00', TIMING_ZONE),
            $calendar,
            TIMING_POST_TIME,
            TIMING_ZONE,
        ))->toBeNull();
});

it('says when the next post is due and for which shop, when none is', function () {
    $next = PlanPostTiming::nextPost(
        CarbonImmutable::parse('2026-01-12 10:00:00', TIMING_ZONE),
        aShoppingCalendar(Weekday::Sunday, Weekday::Wednesday),
        TIMING_POST_TIME,
        TIMING_ZONE,
    );

    expect($next['shop']->toDateString())->toBe('2026-01-14')
        ->and($next['postsAt']->format('Y-m-d H:i T'))->toBe('2026-01-13 19:00 EST');
});

it('refuses a post time that is not written HH:MM', function () {
    PlanPostTiming::dueAt(
        CarbonImmutable::parse('2026-01-13 19:00:00', TIMING_ZONE),
        aShoppingCalendar(Weekday::Sunday, Weekday::Wednesday),
        '7pm',
        TIMING_ZONE,
    );
})->throws(InvalidArgumentException::class, '"7pm" is not a time written HH:MM.');
