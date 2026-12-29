<?php

use App\Planning\UnhealthyRow;

/*
 * How the plan page says that unhealthy dinners land in a row (MM-49). Plain values in,
 * a line out. The counting is UnhealthyNights'.
 */

it('says which in the row it is, and which dinner came before it', function (int $place, string $opening) {
    expect(UnhealthyRow::warning($place, 'Quick Pasta', aDate('2026-12-07')))
        ->toBe($opening.' unhealthy dinner in a row, after Quick Pasta on Mon 7 Dec.');
})->with([
    [2, 'Second'],
    [3, 'Third'],
    [4, 'Fourth'],
    [5, 'Fifth'],
    [6, 'Sixth'],
    [7, 'Seventh'],
]);

it('stops counting out loud where the nights read may not reach the start of the row', function (int $place) {
    expect(UnhealthyRow::warning($place, 'Quick Pasta', aDate('2026-12-07')))
        ->toBe('More than 7 unhealthy dinners in a row, after Quick Pasta on Mon 7 Dec.')
        ->and(UnhealthyRow::mark($place))->toBe('makes more than 7 unhealthy in a row');
})->with([8, 9, 15]);

it('says how many in a row a choice would make', function () {
    expect(UnhealthyRow::mark(2))->toBe('makes 2 unhealthy in a row')
        ->and(UnhealthyRow::mark(7))->toBe('makes 7 unhealthy in a row');
});
