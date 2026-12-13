<?php

use App\Enums\ProjectDueReason;
use App\Kitchen\ProjectCard;
use App\Kitchen\ProjectDone;
use App\Kitchen\StashLine;

/*
 * How a project on the prep block and a stash count read, on /plan, the dashboard
 * and in milly:plan (MM-12). Plain values; no database (AGENTS.md).
 */

function aProjectCard(ProjectDueReason $reason, ?string $dueOn = null, ?string $doneOn = null, ?string $item = 'Frozen minestrone', int $makes = 6): ProjectCard
{
    return new ProjectCard(
        id: 1,
        name: 'Big batch minestrone',
        prepDate: aDate('2026-01-12'),
        reason: $reason,
        doneOn: $doneOn === null ? null : aDate($doneOn),
        dueOn: $dueOn === null ? null : aDate($dueOn),
        freezerItem: $item,
        makes: $makes,
    );
}

it('says why a project is on the block', function () {
    expect(aProjectCard(ProjectDueReason::NeverDone)->status())->toBe('Never done before')
        ->and(aProjectCard(ProjectDueReason::Due, dueOn: '2026-01-12')->status())->toBe('Due Mon 12 Jan')
        ->and(aProjectCard(ProjectDueReason::Due, dueOn: '2026-01-09')->status())->toBe('Due since Fri 9 Jan')
        ->and(aProjectCard(ProjectDueReason::StashLow, dueOn: '2026-02-02')->status())->toBe('On early: Frozen minestrone is running low')
        ->and(aProjectCard(ProjectDueReason::Due, dueOn: '2026-02-02', doneOn: '2026-01-12')->status())->toBe('Done Mon 12 Jan');
});

it('says what a project makes, and what tapping done will do', function () {
    expect(aProjectCard(ProjectDueReason::Due)->makesLabel())->toBe('Makes 6 portions of Frozen minestrone')
        ->and(aProjectCard(ProjectDueReason::Due, item: null, makes: 0)->makesLabel())->toBe('Stocks the fridge')
        ->and(aProjectCard(ProjectDueReason::Due)->confirmation(aDate('2026-01-11')))
        ->toBe('Mark Big batch minestrone done today, ahead of its Mon 12 Jan prep block? It adds 6 portions of Frozen minestrone to the freezer count.')
        ->and(aProjectCard(ProjectDueReason::Due, item: null, makes: 0)->confirmation(aDate('2026-01-13')))
        ->toBe('Mark Big batch minestrone done for the Mon 12 Jan prep block? It counts from that day.');
});

it('says what a finished batch did to the count', function () {
    $done = new ProjectDone(
        project: 'Big batch minestrone',
        doneOn: aDate('2026-01-12'),
        prepDate: aDate('2026-01-12'),
        nextDue: aDate('2026-02-02'),
        freezerItem: 'Frozen minestrone',
        portionsAdded: 1,
        portionsNow: 1,
    );
    $early = new ProjectDone('Fresh hummus', doneOn: aDate('2026-01-11'), prepDate: aDate('2026-01-12'), nextDue: aDate('2026-01-18'));

    expect($done->sentence())
        ->toBe('Big batch minestrone is done, on the Mon 12 Jan prep block. 1 portion of Frozen minestrone went in the freezer, so there is 1 now. Next due Mon 2 Feb.')
        ->and($early->sentence())->toBe('Fresh hummus is done, made Sun 11 Jan, ahead of its prep block. Next due Sun 18 Jan.');
});

it('flags a low count with what to do about it', function () {
    expect((new StashLine('Pupusas', 1, true))->lowNote())
        ->toBe('Running low, and no kitchen project makes it. Add one on the Kitchen page.')
        ->and((new StashLine('Frozen minestrone', 2, true, ['Big batch minestrone']))->lowNote())
        ->toBe('Running low: Big batch minestrone goes on the next prep block that is planned.')
        ->and((new StashLine('Frozen minestrone', 5, false, ['Big batch minestrone']))->lowNote())->toBeNull()
        ->and((new StashLine('Pupusas', 0, true))->countLabel())->toBe('none left');
});
