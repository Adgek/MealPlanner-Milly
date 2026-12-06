<?php

use App\Slack\SlackBot;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

/*
 * The missed-post alert end to end (MM-10): the scheduled `milly:post-plan` pings the
 * outside dead man's switch once each shop's post has gone out. Slack and the switch
 * are both faked; nothing leaves the test.
 *
 * Sunday 11 January's shop is posted on Saturday 10 January from 7:00 pm, Toronto.
 */

const PING_URL = 'https://hc-ping.com/5f1c0c4e-1111-4a5b-9c3d-2e2f2a2b2c2d';

/**
 * Slack says ok (or what it is told to), and the switch answers with each status in
 * turn, then 200. Returns the bodies of every ping.
 *
 * @return ArrayObject<int, string>
 */
function theSwitchAnswers(array $slack = ['ok' => true, 'ts' => '1768089600.000100'], int ...$statuses): ArrayObject
{
    $pings = new ArrayObject;

    Http::swap((new Factory)->preventStrayRequests());

    Http::fake([
        SlackBot::ENDPOINT => Http::response($slack),
        PING_URL => function (Request $request) use (&$statuses, $pings) {
            $pings[] = $request->body();

            return Http::response('OK', array_shift($statuses) ?? 200);
        },
    ]);

    return $pings;
}

function theSwitchIsUnreachable(): void
{
    Http::swap((new Factory)->preventStrayRequests());

    Http::fake([
        SlackBot::ENDPOINT => Http::response(['ok' => true, 'ts' => '1768089600.000100']),
        PING_URL => fn () => Http::failedConnection('cURL error 6: Could not resolve host: hc-ping.com'),
    ]);
}

beforeEach(function () {
    theWeekIs();
    slackIsSetUp();
    postPlanVault();
    config(['alerts.missed_post_ping_url' => PING_URL]);
});

afterEach(fn () => Carbon::setTestNow());

it('pings the switch once the post has gone out, with a sentence saying which shop', function () {
    $pings = theSwitchAnswers();

    theKitchenClockSays('2026-01-10 19:00:00');
    [$status, $output] = postPlanRun();

    expect($status)->toBe(0)
        ->and($output)->toContain('Posted the plan for the shop on Sun 11 Jan')
        ->and($output)->toContain('Told the missed-post check that the shop on Sun 11 Jan was posted.')
        ->and($pings->getArrayCopy())->toBe(['The plan for the shop on Sun 11 Jan was posted to Slack at 7:00 pm on Sat 10 Jan.'])
        ->and(thePostRecordFor('2026-01-11')->checked_in_at)->not->toBeNull();
});

it('pings once per shop, however often the scheduler runs', function () {
    $pings = theSwitchAnswers();

    foreach (['19:00', '19:01', '23:30'] as $time) {
        theKitchenClockSays("2026-01-10 {$time}:00");
        postPlanRun();
    }

    expect($pings)->toHaveCount(1);
});

it('does not ping when the post did not go out, so the switch raises the alarm', function () {
    $pings = theSwitchAnswers(['ok' => false, 'error' => 'not_in_channel']);

    theKitchenClockSays('2026-01-10 19:00:00');
    [$status] = postPlanRun();

    theKitchenClockSays('2026-01-10 19:01:00');
    postPlanRun();

    expect($status)->toBe(1)
        ->and($pings)->toHaveCount(0)
        ->and(thePostRecordFor('2026-01-11')?->checked_in_at)->toBeNull();
});

it('does not ping for a post Slack never confirmed', function () {
    Http::swap((new Factory)->preventStrayRequests());
    Http::fake([
        SlackBot::ENDPOINT => fn () => Http::failedConnection('cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received'),
        PING_URL => Http::response('OK'),
    ]);

    theKitchenClockSays('2026-01-10 19:00:00');
    postPlanRun();

    Http::assertNotSent(fn (Request $request) => $request->url() === PING_URL);
});

it('tries the ping again on the next run when the switch could not be reached', function () {
    theSwitchIsUnreachable();

    theKitchenClockSays('2026-01-10 19:00:00');
    [$status, $output] = postPlanRun();

    // The post went out, so the run is not a failure; it says the ping did not land.
    expect($status)->toBe(0)
        ->and($output)->toContain('Posted the plan')
        ->and($output)->toContain('The outside check (MISSED_POST_PING_URL) could not be reached')
        ->and($output)->toContain('the next run tells the check again')
        ->and(thePostRecordFor('2026-01-11')->checked_in_at)->toBeNull();

    $pings = theSwitchAnswers();

    theKitchenClockSays('2026-01-10 19:01:00');
    postPlanRun();

    expect($pings)->toHaveCount(1)
        ->and(thePostRecordFor('2026-01-11')->checked_in_at)->not->toBeNull()
        ->and(Http::recorded(fn (Request $request) => $request->url() === SlackBot::ENDPOINT))->toHaveCount(0);
});

it('says so when the switch does not know the check, and tries again', function () {
    $pings = theSwitchAnswers(['ok' => true, 'ts' => '1768089600.000100'], 404);

    theKitchenClockSays('2026-01-10 19:00:00');
    [, $output] = postPlanRun();

    expect($output)->toContain('answered HTTP 404, which means it does not know that check')
        ->and(thePostRecordFor('2026-01-11')->checked_in_at)->toBeNull();

    theKitchenClockSays('2026-01-10 19:01:00');
    postPlanRun();

    expect($pings)->toHaveCount(2)
        ->and(thePostRecordFor('2026-01-11')->checked_in_at)->not->toBeNull();
});

it('vouches for a post sent early by hand when it falls due, not before', function () {
    $pings = theSwitchAnswers();

    // Thursday: someone sends Sunday's plan by hand. The switch expects Saturday's ping.
    theKitchenClockSays('2026-01-08 12:00:00');
    postPlanRun('--shopping-date=2026-01-11');

    expect($pings)->toHaveCount(0);

    theKitchenClockSays('2026-01-10 19:00:00');
    [, $output] = postPlanRun();

    expect($output)->not->toContain('Posted the plan')
        ->and($output)->toContain('Told the missed-post check that the shop on Sun 11 Jan was posted.')
        ->and($pings)->toHaveCount(1);
});

it('sends nothing to the switch when it is not set up', function () {
    config(['alerts.missed_post_ping_url' => null]);
    theSwitchAnswers();

    theKitchenClockSays('2026-01-10 19:00:00');
    $status = Artisan::call('milly:post-plan', ['-v' => true]);
    $output = Artisan::output();

    expect($status)->toBe(0)
        ->and($output)->toContain('The missed-post check is not set up (MISSED_POST_PING_URL)');

    Http::assertNotSent(fn (Request $request) => $request->url() === PING_URL);
});

it('refuses a placeholder ping URL in a sentence, and the post still goes out', function () {
    config(['alerts.missed_post_ping_url' => 'https://hc-ping.com/replace-with-your-check']);
    theSwitchAnswers();

    theKitchenClockSays('2026-01-10 19:00:00');
    [$status, $output] = postPlanRun();

    expect($status)->toBe(0)
        ->and($output)->toContain('Posted the plan')
        ->and($output)->toContain('MISSED_POST_PING_URL in .env is still the placeholder');
});

it('never writes the secret ping URL into the log when the check cannot be reached', function () {
    Http::swap((new Factory)->preventStrayRequests());
    Http::fake([
        SlackBot::ENDPOINT => Http::response(['ok' => true, 'ts' => '1768089600.000100']),
        PING_URL => fn () => Http::failedConnection('cURL error 28: Connection timed out after 10001 milliseconds (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for '.PING_URL),
    ]);

    theKitchenClockSays('2026-01-10 19:00:00');
    [, $output] = postPlanRun();

    expect($output)->toContain('could not be reached: cURL error 28')
        ->and($output)->toContain('for <MISSED_POST_PING_URL>')
        ->and($output)->not->toContain('5f1c0c4e-1111-4a5b-9c3d-2e2f2a2b2c2d')
        ->and($output)->not->toContain('hc-ping.com/');
});
