<?php

use App\Kitchen\DoneDay;
use App\Kitchen\ProjectException;

/*
 * Which day "done" records (MM-12 review, B1), and when it is refused.
 *
 * The block is Mon 12 Jan, bought on the Sun 11 Jan shop, in the window Mon 12 –
 * Wed 14. The day recorded is what the next due date counts from, so recording
 * the day of a late tap pushed a weekly project past the next block.
 *
 * Unit tests: no framework, no database (AGENTS.md).
 */

function theDoneDay(string $today): string
{
    return DoneDay::for(
        project: 'Fresh hummus',
        today: aDate($today),
        prepDate: aDate('2026-01-12'),
        shoppingDate: aDate('2026-01-11'),
        lastNight: aDate('2026-01-14'),
    )->toDateString();
}

it('records the prep block’s day when it is tapped on the block or after it', function () {
    expect(theDoneDay('2026-01-12'))->toBe('2026-01-12')
        ->and(theDoneDay('2026-01-13'))->toBe('2026-01-12')
        ->and(theDoneDay('2026-01-14'))->toBe('2026-01-12');
});

it('records the day it was made when that is before the block, from the shop that bought for it', function () {
    expect(theDoneDay('2026-01-11'))->toBe('2026-01-11');
});

it('refuses before the shop that buys for it, in words', function () {
    expect(fn () => theDoneDay('2026-01-10'))->toThrow(
        ProjectException::class,
        'Fresh hummus is on the Mon 12 Jan prep block, and the Sun 11 Jan shop buys for it. Mark it done once it is made.',
    );
});

it('refuses once its window is over, and says where to put it right', function () {
    expect(fn () => theDoneDay('2026-01-15'))->toThrow(
        ProjectException::class,
        'Fresh hummus was on the Mon 12 Jan prep block, and that window is over. Set when it was last made on its page under Kitchen.',
    );
});
