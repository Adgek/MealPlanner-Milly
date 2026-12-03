<?php

use App\Enums\Weekday;
use App\Slack\PlanPostTiming;
use Carbon\CarbonImmutable;

/*
 * Which shops' plans are due at a given moment (MM-9).
 *
 * The household's own shops are Sunday at 10:00 and Wednesday at 5:30 pm, the plan
 * goes out at 7:00 pm the evening before, and the zone is Toronto. A shop's post is
 * due from then until the shop's own time. Everything here is plain values with no
 * database and no framework (AGENTS.md).
 */

const TIMING_POST_TIME = '19:00';
const TIMING_ZONE = 'America/Toronto';

/**
 * @return array<int, array{weekday: Weekday, time: string}>
 */
function theShops(array $shops = ['sunday' => '10:00', 'wednesday' => '17:30']): array
{
    return array_map(
        fn (string $day, string $time) => ['weekday' => Weekday::from($day), 'time' => $time],
        array_keys($shops),
        array_values($shops),
    );
}

/**
 * The shops whose post is due at a moment, as shopping dates.
 *
 * @return array<int, string>
 */
function dueShops(string $moment, string $postTime = TIMING_POST_TIME, ?array $shops = null): array
{
    return array_map(
        fn ($window) => $window->shoppingDate->toDateString(),
        PlanPostTiming::due(
            CarbonImmutable::parse($moment, TIMING_ZONE),
            $shops ?? theShops(),
            $postTime,
            TIMING_ZONE,
        ),
    );
}

it('is due the evening before a shop, at the post time', function () {
    // Tuesday evening is the evening before Wednesday's shop.
    expect(dueShops('2026-01-13 19:00:00'))->toBe(['2026-01-14']);
});

it('is not due a minute before the post time', function () {
    expect(dueShops('2026-01-13 18:59:59'))->toBe([]);
});

it('stays due through the night and the next morning, until the shop’s own time', function () {
    expect(dueShops('2026-01-13 23:59:59'))->toBe(['2026-01-14'])
        ->and(dueShops('2026-01-14 08:00:00'))->toBe(['2026-01-14'])
        ->and(dueShops('2026-01-14 17:29:59'))->toBe(['2026-01-14']);
});

it('is no longer due once the shop’s own time has come', function () {
    expect(dueShops('2026-01-14 17:30:00'))->toBe([])
        ->and(dueShops('2026-01-14 21:00:00'))->toBe([]);
});

it('follows each shop’s own time, not one cut-off for every shop', function () {
    // Sunday's shop is at 10:00, so its post is not due on Sunday at 10:00 or after.
    expect(dueShops('2026-01-11 09:59:59'))->toBe(['2026-01-11'])
        ->and(dueShops('2026-01-11 10:00:00'))->toBe([]);
});

it('is not due on a day with no shop the next day', function () {
    // Monday evening: Wednesday's shop is still two days off.
    expect(dueShops('2026-01-12 19:00:00'))->toBe([]);
});

it('posts the Sunday window on Saturday evening', function () {
    expect(dueShops('2026-01-10 19:00:00'))->toBe(['2026-01-11']);
});

it('reads the moment on the kitchen clock, not in UTC', function () {
    // 7:00 pm on Tuesday 13 January in Toronto is midnight UTC on Wednesday 14 January.
    $utc = CarbonImmutable::parse('2026-01-14 00:00:00', 'UTC');

    $windows = PlanPostTiming::due($utc, theShops(), TIMING_POST_TIME, TIMING_ZONE);

    expect(array_map(fn ($w) => $w->shoppingDate->toDateString(), $windows))->toBe(['2026-01-14']);
});

it('follows a changed post time', function () {
    expect(dueShops('2026-01-13 18:30:00', '18:30'))->toBe(['2026-01-14'])
        ->and(dueShops('2026-01-13 18:29:59', '18:30'))->toBe([])
        ->and(dueShops('2026-01-13 20:00:00', '20:00'))->toBe(['2026-01-14']);
});

it('gives both shops when two are due at once, the earlier first', function () {
    // Monday and Tuesday shops at 10:00, and an 8:00 am post time: from 8:00 to 10:00 on
    // Monday, Monday's shop has not begun and Tuesday's post is already due.
    $shops = theShops(['monday' => '10:00', 'tuesday' => '10:00']);

    expect(dueShops('2026-01-12 08:30:00', '08:00', $shops))->toBe(['2026-01-12', '2026-01-13'])
        ->and(dueShops('2026-01-12 10:00:00', '08:00', $shops))->toBe(['2026-01-13']);
});

it('gives each back-to-back shop its own evening', function () {
    $shops = theShops(['monday' => '10:00', 'tuesday' => '10:00']);

    expect(dueShops('2026-01-12 19:00:00', TIMING_POST_TIME, $shops))->toBe(['2026-01-13'])
        // Tuesday evening: the next shop is Monday the 19th, due on the Sunday evening.
        ->and(dueShops('2026-01-13 19:00:00', TIMING_POST_TIME, $shops))->toBe([]);
});

it('posts late, never early, when the post time falls in the spring-forward gap', function () {
    // Toronto skips 2:00 to 3:00 am on Sunday 8 March 2026. A 2:30 am post time for
    // Monday's shop does not exist that night, and resolves to 3:30 am: an hour late.
    $shops = theShops(['monday' => '10:00']);

    expect(dueShops('2026-03-08 01:59:59', '02:30', $shops))->toBe([])
        ->and(dueShops('2026-03-08 03:29:59', '02:30', $shops))->toBe([])
        ->and(dueShops('2026-03-08 03:30:00', '02:30', $shops))->toBe(['2026-03-09']);
});

it('posts at the first of the two 1:30 ams when the clocks go back', function () {
    // Sunday 1 November 2026 has 1:30 am twice. The post is due from the first, and a
    // post that went out then is not repeated by the second (the record sees to that).
    $shops = theShops(['monday' => '10:00']);

    expect(dueShops('2026-11-01 01:29:59 EDT', '01:30', $shops))->toBe([])
        ->and(dueShops('2026-11-01 01:30:00 EDT', '01:30', $shops))->toBe(['2026-11-02'])
        ->and(dueShops('2026-11-01 01:30:00 EST', '01:30', $shops))->toBe(['2026-11-02']);
});

it('says when the next post is due and for which shop, when none is', function () {
    $next = PlanPostTiming::nextPost(
        CarbonImmutable::parse('2026-01-12 10:00:00', TIMING_ZONE),
        theShops(),
        TIMING_POST_TIME,
        TIMING_ZONE,
    );

    expect($next['shop']->toDateString())->toBe('2026-01-14')
        ->and($next['postsAt']->format('Y-m-d H:i T'))->toBe('2026-01-13 19:00 EST');
});

it('refuses a post time that is not written HH:MM', function () {
    PlanPostTiming::due(
        CarbonImmutable::parse('2026-01-13 19:00:00', TIMING_ZONE),
        theShops(),
        '7pm',
        TIMING_ZONE,
    );
})->throws(InvalidArgumentException::class, '"7pm" is not a time written HH:MM.');
