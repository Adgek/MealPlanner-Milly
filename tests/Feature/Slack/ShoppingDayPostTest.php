<?php

use App\Models\ShoppingDayPost;
use Carbon\CarbonImmutable;

/*
 * The claim that makes "never post a shop twice" true (MM-9). Only one caller can
 * take a shop; a claim Slack never took is given back; a post that went out is never
 * given back.
 */

function theShopOf(string $date): CarbonImmutable
{
    return CarbonImmutable::parse($date);
}

it('lets exactly one caller take a shop', function () {
    expect(ShoppingDayPost::claim(theShopOf('2026-01-14')))->toBeTrue()
        ->and(ShoppingDayPost::claim(theShopOf('2026-01-14')))->toBeFalse()
        ->and(ShoppingDayPost::claim(theShopOf('2026-01-14')))->toBeFalse();

    expect(ShoppingDayPost::count())->toBe(1);
});

it('keeps different shops independent', function () {
    expect(ShoppingDayPost::claim(theShopOf('2026-01-11')))->toBeTrue()
        ->and(ShoppingDayPost::claim(theShopOf('2026-01-14')))->toBeTrue();
});

it('lets a shop be taken again once its claim has been given back', function () {
    ShoppingDayPost::claim(theShopOf('2026-01-14'));
    ShoppingDayPost::release(theShopOf('2026-01-14'));

    expect(ShoppingDayPost::claim(theShopOf('2026-01-14')))->toBeTrue();
});

it('never gives back a post that went out', function () {
    ShoppingDayPost::claim(theShopOf('2026-01-14'));
    ShoppingDayPost::markPosted(theShopOf('2026-01-14'), '1768347000.000100', true);

    ShoppingDayPost::release(theShopOf('2026-01-14'));

    $record = ShoppingDayPost::forShop(theShopOf('2026-01-14'));

    expect($record->isPosted())->toBeTrue()
        ->and($record->claimed_at)->not->toBeNull()
        ->and(ShoppingDayPost::claim(theShopOf('2026-01-14')))->toBeFalse();
});

it('records Slack’s timestamp and whether the list was in the post', function () {
    ShoppingDayPost::claim(theShopOf('2026-01-14'));
    ShoppingDayPost::markPosted(theShopOf('2026-01-14'), '1768347000.000100', false);

    $record = ShoppingDayPost::forShop(theShopOf('2026-01-14'));

    expect($record->slack_ts)->toBe('1768347000.000100')
        ->and($record->list_posted)->toBeFalse()
        ->and($record->posted_at)->not->toBeNull();
});

it('has a factory for each state it can be in', function () {
    expect(ShoppingDayPost::factory()->posted()->create()->isPosted())->toBeTrue()
        ->and(ShoppingDayPost::factory()->claimed()->create(['shopping_date' => '2026-01-21'])->isPosted())->toBeFalse();
});
