<?php

use App\Planning\NightRuns;

/*
 * The nights a plan holds, in words (MM-20).
 *
 * A plan's stored first and last night bracket the nights it holds; they do not
 * promise every night between (docs/decisions.md, "What MM-20 added"). Whatever
 * says which nights a shop is for says it from the nights themselves, through
 * here, so a gap is never papered over with "to".
 *
 * Unit tests: no framework, no database (AGENTS.md).
 */

it('reads consecutive nights as a span', function () {
    expect(NightRuns::label([aDate('2026-01-12'), aDate('2026-01-13'), aDate('2026-01-14')]))
        ->toBe('Mon 12 Jan to Wed 14 Jan');
});

it('names the nights either side of a gap', function () {
    expect(NightRuns::label([aDate('2026-01-12'), aDate('2026-01-14')]))
        ->toBe('Mon 12 Jan and Wed 14 Jan');
});

it('keeps the runs that are runs', function () {
    expect(NightRuns::label([
        aDate('2026-01-15'),
        aDate('2026-01-16'),
        aDate('2026-01-18'),
        aDate('2026-01-20'),
        aDate('2026-01-21'),
    ]))->toBe('Thu 15 Jan to Fri 16 Jan, Sun 18 Jan and Tue 20 Jan to Wed 21 Jan');
});

it('reads one night as that night', function () {
    expect(NightRuns::label([aDate('2026-01-12')]))->toBe('Mon 12 Jan');
});

it('puts the nights in order and counts each once', function () {
    $nights = [aDate('2026-01-14'), aDate('2026-01-12'), aDate('2026-01-13'), aDate('2026-01-12')];

    expect(NightRuns::label($nights))->toBe('Mon 12 Jan to Wed 14 Jan')
        ->and(NightRuns::count($nights))->toBe(3);
});

it('says so when there are no nights', function () {
    expect(NightRuns::label([]))->toBe('no nights')
        ->and(NightRuns::count([]))->toBe(0);
});
