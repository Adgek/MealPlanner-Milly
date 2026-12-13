<?php

use App\Kitchen\ProjectException;
use App\Models\FreezerItem;
use App\Models\PlanNight;
use App\Planning\Exceptions\PlanningException;
use App\Review\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;

/*
 * What the plan page says when a change did not happen.
 *
 * The household is at the fridge with a phone; a stack trace is no use to them
 * and a silent nothing is worse. These pin which failures become a sentence and
 * which are left to be a 500 — an error nobody can see is how a bug lives for
 * months (MM-23).
 *
 * No database and no framework boot: the exceptions are built by hand.
 */

/**
 * A database error as the driver hands it over, with MySQL's own error number.
 */
function aDatabaseError(int $errorNumber, string $message = 'Deadlock found when trying to get lock'): QueryException
{
    $driver = new PDOException($message);
    $driver->errorInfo = ['40001', $errorNumber, $message];

    return new QueryException('mysql', 'update `plan_nights` set `is_locked` = ?', [true], $driver);
}

it('passes the planner’s own refusal on, saying nothing was written', function () {
    // The planner's sentences are already written for a person; what the page
    // adds is that nothing happened, which the household cannot see otherwise.
    $refusal = Refusal::of(PlanningException::noPortionsLeft(
        tap(new FreezerItem, fn ($item) => $item->name = 'Frozen minestrone'),
        CarbonImmutable::parse('2026-01-13'),
    ));

    expect($refusal)->toStartWith('Nothing changed.')
        ->toContain('Frozen minestrone')
        ->toContain('Tue 13 Jan');
});

it('says a row somebody removed is no longer there', function () {
    $missing = (new ModelNotFoundException)->setModel(PlanNight::class, [7]);

    expect(Refusal::of($missing))
        ->toStartWith('Nothing changed.')
        ->toContain('not there any more');
});

it('tells the household to try again when both phones wrote at once', function (int $errorNumber) {
    // A deadlock and a lock-wait timeout are the two ways MySQL says "you were
    // both writing". Nothing was written, so pressing the button again is the
    // whole fix.
    expect(Refusal::of(aDatabaseError($errorNumber)))
        ->toStartWith('Nothing changed.')
        ->toContain('Try that again');
})->with([
    'a lock wait timeout' => [1205],
    'a deadlock' => [1213],
]);

it('leaves a database error that is not a lock conflict to be seen', function () {
    // A duplicate key is a bug in the app, not two phones at the fridge. Dressing
    // it up as "try again" would hide it for months.
    expect(Refusal::of(aDatabaseError(1062, 'Duplicate entry')))->toBeNull()
        ->and(Refusal::isLockConflict(aDatabaseError(1062, 'Duplicate entry')))->toBeFalse();
});

it('leaves anything else alone', function () {
    expect(Refusal::of(new RuntimeException('Something nobody thought about')))->toBeNull()
        ->and(Refusal::of(new InvalidArgumentException('A bad argument')))->toBeNull()
        ->and(Refusal::isLockConflict(new RuntimeException('not a query')))->toBeFalse();
});

it('says a list that could not be made again is the one last made, and that the dinner is saved (MM-24)', function () {
    $sentence = Refusal::listNotMade(new RuntimeException('The grocery list could not be written.'));

    expect($sentence)->toContain('could not be made again just now')
        ->toContain('this is the list as it was last made')
        ->toContain('Nothing you chose has been lost');
});

it('says the list was being made just then when two phones collided on it', function () {
    expect(Refusal::listNotMade(aDatabaseError(1205, 'Lock wait timeout exceeded')))
        ->toContain('being made again just then');
});

it('treats a deadlock as a lock conflict, so both phones get the same sentence (MM-24 review)', function () {
    $deadlock = new DeadlockException('Deadlock found when trying to get lock');

    expect(Refusal::isLockConflict($deadlock))->toBeTrue()
        ->and(Refusal::of($deadlock))->toContain('Both phones were changing the plan')
        ->and(Refusal::listNotMade($deadlock))->toContain('being made again just then');
});

it('passes a kitchen project’s refusal on in words: done twice from two phones (MM-12)', function () {
    $refusal = Refusal::of(ProjectException::alreadyDone('Big batch minestrone', CarbonImmutable::parse('2026-01-12')));

    expect($refusal)->toBe(
        'Nothing changed. Big batch minestrone was already marked done on Mon 12 Jan, '
        .'so its portions are in the freezer count once.'
    );

    // A project that stocks the fridge has no portions to speak of.
    expect(Refusal::of(ProjectException::alreadyDone('Fresh hummus', CarbonImmutable::parse('2026-01-12'), fillsTheFreezer: false)))
        ->toBe('Nothing changed. Fresh hummus was already marked done on Mon 12 Jan.');
});
