<?php

use App\Enums\ReminderKind;
use App\Models\ReminderPost;
use Carbon\CarbonImmutable;

/*
 * The claim that makes "never the same reminder twice" true (MM-13). It is MM-9's
 * claim (App\Slack\PostClaim) on `reminder_posts`, keyed by kind and kitchen day.
 */

it('lets exactly one caller take a reminder', function () {
    $day = aDate('2026-01-13');

    expect(ReminderPost::claimOn(ReminderKind::Dinner, $day)->take())->toBeTrue()
        ->and(ReminderPost::claimOn(ReminderKind::Dinner, $day)->take())->toBeFalse()
        ->and(ReminderPost::count())->toBe(1);
});

it('keeps each kind and each day apart', function () {
    expect(ReminderPost::claimOn(ReminderKind::Dinner, aDate('2026-01-13'))->take())->toBeTrue()
        ->and(ReminderPost::claimOn(ReminderKind::Prep, aDate('2026-01-13'))->take())->toBeTrue()
        ->and(ReminderPost::claimOn(ReminderKind::Dinner, aDate('2026-01-14'))->take())->toBeTrue();
});

it('lets a reminder be taken again once given back, and never gives back one that went out', function () {
    $claim = ReminderPost::claimOn(ReminderKind::Prep, aDate('2026-01-13'));
    $claim->take();
    $claim->release();

    expect($claim->take())->toBeTrue();

    $claim->markPosted('1768300000.000100');
    $claim->release();

    $record = ReminderPost::for(ReminderKind::Prep, aDate('2026-01-13'));

    expect($record->isPosted())->toBeTrue()
        ->and($record->slack_ts)->toBe('1768300000.000100')
        ->and($record->kind)->toBe(ReminderKind::Prep)
        ->and($claim->take())->toBeFalse()
        ->and($claim->releaseStale(CarbonImmutable::now()->addHour()))->toBeFalse();
});

it('re-arms only a claim older than the cut-off that Slack never confirmed', function () {
    $claim = ReminderPost::claimOn(ReminderKind::Shop, aDate('2026-01-11'));
    $claim->take();

    expect($claim->releaseStale(CarbonImmutable::now()->subMinutes(2)))->toBeFalse()
        ->and($claim->releaseStale(CarbonImmutable::now()->addMinute()))->toBeTrue()
        ->and($claim->take())->toBeTrue();
});

it('has a factory for each state it can be in', function () {
    expect(ReminderPost::factory()->posted()->create()->isPosted())->toBeTrue()
        ->and(ReminderPost::factory()->claimed()->create(['day' => '2026-01-14'])->isPosted())->toBeFalse();
});
