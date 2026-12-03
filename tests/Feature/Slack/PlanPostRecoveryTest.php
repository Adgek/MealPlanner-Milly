<?php

use App\Console\Commands\PostPlanCommand;
use App\Enums\CookableBy;
use App\Enums\EffortTier;
use App\Models\PlanNight;
use App\Models\Recipe;
use App\Models\ShoppingDayPost;
use App\Slack\PlanPostMessage;
use App\Slack\SlackBot;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/*
 * What happens to a shop's post when something goes wrong on the way to Slack, and
 * how the household gets it out again (MM-9, from the review).
 *
 * The rule under all of it: the claim on a shop is given back when nothing can have
 * reached Slack, and kept when the post may be in the channel. A kept claim is only
 * re-armed by a person, with --resend, after looking in the channel.
 *
 * Sunday 11 January's shop is at 10:00 (the default shopping time); its plan is due
 * from 7:00 pm on Saturday. Slack is always faked.
 */

beforeEach(function () {
    theKitchenClockSays('2026-01-10 19:00:00');
    theWeekIs();
    slackIsSetUp();
    postPlanVault();
});

afterEach(fn () => Carbon::setTestNow());

// -------------------------------------------------------------------------
// B1: a connection that fails before the request leaves gives the shop back
// -------------------------------------------------------------------------

it('gives the shop back when Slack cannot even be looked up, and the next minute posts it', function () {
    // The wifi drops at 7:00 pm: DNS fails (cURL error 6) and nothing leaves the house.
    $sent = slackAnswersInTurn(Http::failedConnection());

    [$status, $output] = postPlanRun();

    expect($status)->toBe(1)
        ->and($output)->toContain('Could not reach Slack, so the plan was not posted')
        ->and(thePostRecordFor('2026-01-11')->claimed_at)->toBeNull();

    theKitchenClockSays('2026-01-10 19:01:00');
    [$next] = postPlanRun();

    expect($next)->toBe(0)
        ->and(count($sent))->toBe(2)
        ->and(thePostRecordFor('2026-01-11')->isPosted())->toBeTrue();
});

it('gives the shop back when the connection is refused, and the next minute posts it', function () {
    $sent = slackAnswersInTurn(Http::failedConnection(
        "cURL error 7: Failed to connect to slack.com port 443 after 3 ms: Couldn't connect to server",
    ));

    [$status] = postPlanRun();

    expect($status)->toBe(1)
        ->and(thePostRecordFor('2026-01-11')->claimed_at)->toBeNull();

    theKitchenClockSays('2026-01-10 19:01:00');
    postPlanRun();

    expect(count($sent))->toBe(2)
        ->and(thePostRecordFor('2026-01-11')->isPosted())->toBeTrue();
});

it('gives the shop back when the connection times out before it is made', function () {
    // A connect timeout is still before the request: no byte of the post left.
    $sent = slackAnswersInTurn(aTransportFailure(
        ConnectTimeoutException::class,
        'cURL error 28: Connection timed out after 10002 milliseconds',
    ));

    postPlanRun();

    expect(thePostRecordFor('2026-01-11')->claimed_at)->toBeNull();

    theKitchenClockSays('2026-01-10 19:01:00');
    postPlanRun();

    expect(count($sent))->toBe(2)
        ->and(thePostRecordFor('2026-01-11')->isPosted())->toBeTrue();
});

it('keeps the shop when Slack times out after the post went out, and names the way to send it again', function () {
    $sent = slackAnswersInTurn(aTransportFailure(
        NetworkTimeoutException::class,
        'cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received',
    ));

    [$status, $output] = postPlanRun();

    expect($status)->toBe(1)
        ->and($output)->toContain('Slack did not answer, so the plan may or may not have been posted')
        ->and($output)->toContain('docker compose exec app php artisan milly:post-plan --shopping-date=2026-01-11 --resend')
        ->and(thePostRecordFor('2026-01-11')->claimed_at)->not->toBeNull();

    theKitchenClockSays('2026-01-10 19:05:00');
    postPlanRun();

    expect(count($sent))->toBe(1);
});

it('keeps the shop when the connection is reset after the post went out', function () {
    $sent = slackAnswersInTurn(aTransportFailure(
        NetworkException::class,
        'cURL error 56: Recv failure: Connection reset by peer',
    ));

    postPlanRun();

    theKitchenClockSays('2026-01-10 19:05:00');
    postPlanRun();

    expect(count($sent))->toBe(1)
        ->and(thePostRecordFor('2026-01-11')->claimed_at)->not->toBeNull();
});

// -------------------------------------------------------------------------
// B2: a kept claim, re-armed on purpose
// -------------------------------------------------------------------------

it('names the exact command to send it again when an earlier post was never confirmed', function () {
    ShoppingDayPost::factory()->create([
        'shopping_date' => '2026-01-11',
        'claimed_at' => now()->subMinutes(30),
    ]);
    $sent = slackAnswersInTurn();

    [$status, $output] = postPlanRun('--now');

    expect($status)->toBe(1)
        ->and($output)->toContain('Slack never confirmed it')
        ->and($output)->toContain('Look in the channel')
        ->and($output)->toContain('docker compose exec app php artisan milly:post-plan --shopping-date=2026-01-11 --resend')
        ->and(count($sent))->toBe(0);
});

it('says a post that has only just started is on its way, and does not offer a re-send', function () {
    ShoppingDayPost::factory()->create([
        'shopping_date' => '2026-01-11',
        'claimed_at' => now()->subSeconds(20),
    ]);
    $sent = slackAnswersInTurn();

    [$status, $output] = postPlanRun('--shopping-date=2026-01-11 --resend');

    expect($status)->toBe(1)
        ->and($output)->toContain('already under way')
        ->and($output)->toContain('Wait two minutes')
        ->and(count($sent))->toBe(0)
        ->and(thePostRecordFor('2026-01-11')->claimed_at)->not->toBeNull();
});

it('re-sends a post Slack never confirmed, once the household says it is not in the channel', function () {
    ShoppingDayPost::factory()->create([
        'shopping_date' => '2026-01-11',
        'claimed_at' => now()->subMinutes(30),
    ]);
    $sent = slackAnswersInTurn(['ok' => true, 'ts' => '1768150000.000100']);

    $this->artisan('milly:post-plan', ['--shopping-date' => '2026-01-11', '--resend' => true])
        ->expectsOutputToContain('Look in the channel first')
        ->expectsConfirmation(PostPlanCommand::RESEND_QUESTION, 'yes')
        ->expectsOutputToContain('Posted the plan for the shop on Sun 11 Jan')
        ->assertExitCode(0);

    expect(count($sent))->toBe(1)
        ->and(thePostRecordFor('2026-01-11')->isPosted())->toBeTrue()
        ->and(thePostRecordFor('2026-01-11')->slack_ts)->toBe('1768150000.000100');
});

it('sends nothing and keeps the claim when the household says the post is there after all', function () {
    $claimedAt = now()->subMinutes(30)->startOfSecond();
    ShoppingDayPost::factory()->create(['shopping_date' => '2026-01-11', 'claimed_at' => $claimedAt]);
    $sent = slackAnswersInTurn();

    $this->artisan('milly:post-plan', ['--shopping-date' => '2026-01-11', '--resend' => true])
        ->expectsConfirmation(PostPlanCommand::RESEND_QUESTION, 'no')
        ->expectsOutputToContain('Nothing was sent')
        ->assertExitCode(0);

    expect(count($sent))->toBe(0)
        ->and(thePostRecordFor('2026-01-11')->claimed_at->equalTo($claimedAt))->toBeTrue();
});

it('sends nothing on a re-send nobody could answer the question for', function () {
    ShoppingDayPost::factory()->create([
        'shopping_date' => '2026-01-11',
        'claimed_at' => now()->subMinutes(30),
    ]);
    $sent = slackAnswersInTurn();

    // Artisan::call has no terminal, so the question takes its default: no.
    [, $output] = postPlanRun('--shopping-date=2026-01-11 --resend');

    expect($output)->toContain('Nothing was sent')
        ->and(count($sent))->toBe(0);
});

it('never re-sends a post Slack confirmed, even with --resend', function () {
    ShoppingDayPost::factory()->posted()->create(['shopping_date' => '2026-01-11']);
    $sent = slackAnswersInTurn();

    [$status, $output] = postPlanRun('--shopping-date=2026-01-11 --resend');

    expect($status)->toBe(1)
        ->and($output)->toContain('Slack confirmed it')
        ->and($output)->toContain('so it is not sent again')
        ->and(count($sent))->toBe(0)
        ->and(thePostRecordFor('2026-01-11')->slack_ts)->toBe('1768344001.000100');
});

it('asks which shop a re-send is for', function () {
    [$status, $output] = postPlanRun('--now --resend');

    expect($status)->toBe(1)
        ->and($output)->toContain('--resend needs the shop it is for: add --shopping-date=YYYY-MM-DD');
});

// -------------------------------------------------------------------------
// The rest of the review
// -------------------------------------------------------------------------

it('does not let a second scheduler run start while one is still going', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains((string) $event->command, 'milly:post-plan'));

    expect($event->withoutOverlapping)->toBeTrue()
        // Short, so a run killed halfway does not hold the lock for a day.
        ->and($event->expiresAt)->toBe(5);
});

it('keeps the shop when Slack answers 200 with a body nobody can read', function () {
    $sent = slackAnswersInTurn(Http::response('<html>upstream reset</html>', 200));

    [$status, $output] = postPlanRun();

    expect($status)->toBe(1)
        ->and($output)->toContain('may or may not have been posted')
        ->and(thePostRecordFor('2026-01-11')->claimed_at)->not->toBeNull();

    theKitchenClockSays('2026-01-10 19:05:00');
    postPlanRun();

    expect(count($sent))->toBe(1);
});

it('gives the shop back on an HTTP 5xx, and the next minute posts it', function () {
    $sent = slackAnswersInTurn(Http::response('Service Unavailable', 503));

    [$status, $output] = postPlanRun();

    expect($status)->toBe(1)
        ->and($output)->toContain('Slack answered HTTP 503, so the plan was not posted')
        ->and(thePostRecordFor('2026-01-11')->claimed_at)->toBeNull();

    theKitchenClockSays('2026-01-10 19:01:00');
    postPlanRun();

    expect(count($sent))->toBe(2)
        ->and(thePostRecordFor('2026-01-11')->isPosted())->toBeTrue();
});

it('gives the shop back when the plan cannot be made, and calls Slack for nothing', function () {
    $sent = slackAnswersInTurn();
    PlanNight::creating(fn () => throw new RuntimeException('The plan could not be saved.'));

    [$status, $output] = postPlanRun();

    expect($status)->toBe(1)
        ->and($output)->toContain('The plan could not be saved.')
        ->and(thePostRecordFor('2026-01-11')->claimed_at)->toBeNull()
        ->and(count($sent))->toBe(0);

    PlanNight::flushEventListeners();
    theKitchenClockSays('2026-01-10 19:01:00');
    postPlanRun();

    expect(count($sent))->toBe(1)
        ->and(thePostRecordFor('2026-01-11')->isPosted())->toBeTrue();
});

it('cannot ping the whole channel from a dish name or a kid off-ramp', function () {
    Recipe::query()->delete();
    Recipe::factory()->count(5)->sequence(fn ($sequence) => ['name' => 'Tacos '.($sequence->index + 1).' for @channel'])->create([
        'kid_off_ramp' => '<!here> plain rice, @everyone',
        'cookable_by' => CookableBy::Both,
        'effort_tier' => EffortTier::Workhorse30,
    ]);
    $sent = slackAnswersInTurn();

    postPlanRun();

    expect($sent[0])->not->toContain('@channel')
        ->and($sent[0])->not->toContain('@everyone')
        ->and($sent[0])->not->toContain('<!here>')
        ->and($sent[0])->toContain("@\u{2060}channel")
        ->and($sent[0])->toContain('&lt;!here&gt;');
});

it('cuts a post too long for one Slack message, and points at the plan for the rest', function () {
    Recipe::query()->delete();
    Recipe::factory()->count(5)->create([
        'cookable_by' => CookableBy::Both,
        'effort_tier' => EffortTier::Workhorse30,
    ])->each(function (Recipe $recipe) {
        // Three of these are planned: 3 × 200 lines of about 110 characters is well
        // over one Slack message.
        foreach (range(1, 200) as $line) {
            $recipe->ingredients()->create([
                'name' => sprintf('%s ingredient %03d with a very long name so the aisle line is long', $recipe->name, $line),
                'quantity' => 1,
                'unit' => 'packet',
                'store_section' => 'Produce',
            ]);
        }
    });
    $sent = slackAnswersInTurn();

    [$status] = postPlanRun();

    expect($status)->toBe(0)
        ->and(mb_strlen($sent[0]))->toBeLessThanOrEqual(SlackBot::TEXT_LIMIT)
        ->and($sent[0])->toStartWith('Groceries for Sun 11 Jan')
        ->and($sent[0])->toContain(PlanPostMessage::TOO_LONG)
        ->and($sent[0])->toEndWith(POST_LINK."\n".PlanPostMessage::HOME_WIFI)
        ->and(thePostRecordFor('2026-01-11')->list_posted)->toBeFalse();
});

it('sends the short form once when Slack still says the post is too long, rather than retrying every minute', function () {
    $sent = slackAnswersInTurn(['ok' => false, 'error' => 'msg_too_long'], ['ok' => true, 'ts' => '1768150100.000100']);

    [$status, $output] = postPlanRun();

    expect($status)->toBe(0)
        ->and($output)->toContain('too long for one Slack message')
        ->and(count($sent))->toBe(2)
        ->and($sent[1])->toStartWith("Groceries for Sun 11 Jan\nMon 12 Jan to Wed 14 Jan, 3 nights")
        ->and($sent[1])->toContain(PlanPostMessage::TOO_LONG)
        ->and($sent[1])->toContain(POST_LINK)
        ->and(thePostRecordFor('2026-01-11')->isPosted())->toBeTrue()
        ->and(thePostRecordFor('2026-01-11')->list_posted)->toBeFalse();

    theKitchenClockSays('2026-01-10 19:01:00');
    postPlanRun();

    expect(count($sent))->toBe(2);
});

// -------------------------------------------------------------------------
// The cut-off is the shop's own time
// -------------------------------------------------------------------------

it('still posts on the morning of the shop, until the shop’s own time', function () {
    // Off all evening, back at 9:59 am on Sunday: the 10:00 shop has not begun.
    theKitchenClockSays('2026-01-11 09:59:00');
    $sent = slackAnswersInTurn();

    postPlanRun();

    expect(count($sent))->toBe(1)
        ->and($sent[0])->toStartWith('Groceries for Sun 11 Jan');
});

it('does not post a shop once its own time has come', function () {
    theKitchenClockSays('2026-01-11 10:00:00');
    $sent = slackAnswersInTurn();

    postPlanRun();

    expect(count($sent))->toBe(0);
});
