<?php

use App\Grocery\AmountLimits;
use Illuminate\Support\Facades\DB;

/*
 * AmountLimits says how big a stored amount can be, and the database says how big
 * a column can hold. These two must agree, or a later migration could widen or
 * narrow a column and leave the limits (and the editors that read them) behind
 * (MM-24 review).
 */

/**
 * The largest value a decimal(precision, scale) column holds, read from the
 * schema rather than written down.
 */
function largestDecimalOf(string $table, string $column): float
{
    $row = DB::selectOne(
        'select numeric_precision as digits, numeric_scale as places from information_schema.columns '
        .'where table_schema = database() and table_name = ? and column_name = ?',
        [$table, $column],
    );

    $places = (int) $row->places;

    return round((10 ** ((int) $row->digits - $places)) - (10 ** -$places), $places);
}

it('holds the list’s quantity to exactly what AmountLimits::LISTED_MAX says', function () {
    expect(largestDecimalOf('plan_grocery_items', 'quantity'))->toBe(AmountLimits::LISTED_MAX);
});

it('holds an ingredient amount to exactly what the editors cap it at', function () {
    expect(largestDecimalOf('ingredients', 'quantity'))->toBe(AmountLimits::ENTERED_MAX);
});
