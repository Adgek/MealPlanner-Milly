<?php

use App\Support\DatabaseErrors;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;

/*
 * Which MySQL errors are a deadlock, and which are only a lock wait (MM-24 review).
 *
 * Laravel rethrows both 1205 and 1213 as a DeadlockException when they happen in
 * a nested transaction, so the class alone cannot tell them apart. The driver's
 * number can. No database and no framework boot: the errors are built by hand.
 */

it('calls 1213 a deadlock, which MySQL answers by rolling the whole transaction back', function () {
    $error = aMysqlError(1213, '40001', 'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found');

    expect(DatabaseErrors::isDeadlock($error))->toBeTrue()
        ->and(DatabaseErrors::isLockConflict($error))->toBeTrue();
});

it('does not call 1205 a deadlock, although it is a lock conflict', function () {
    $error = aMysqlError(1205, 'HY000', 'SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction');

    expect(DatabaseErrors::isDeadlock($error))->toBeFalse()
        ->and(DatabaseErrors::isLockConflict($error))->toBeTrue();
});

it('reads the number from the message when the driver left errorInfo empty', function () {
    $driver = new PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction');
    $error = new QueryException('mysql', 'update `t` set `x` = 1', [], $driver);

    expect(DatabaseErrors::driverError($error))->toMatchArray(['number' => 1205, 'sqlstate' => 'HY000'])
        ->and(DatabaseErrors::isDeadlock($error))->toBeFalse();
});

it('finds the driver error under a DeadlockException that Laravel wrapped it in', function () {
    $wrapped = new DeadlockException(
        'Lock wait timeout exceeded; try restarting transaction',
        0,
        aMysqlError(1205, 'HY000', 'SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded'),
    );

    expect(DatabaseErrors::driverError($wrapped))->toMatchArray(['number' => 1205])
        ->and(DatabaseErrors::isDeadlock($wrapped))->toBeFalse()
        ->and(DatabaseErrors::isLockConflict($wrapped))->toBeTrue();
});

it('treats a DeadlockException with no driver number as a deadlock, because it cannot be shown otherwise', function () {
    // Losing a caller's work on a guess is worse than rethrowing a lock wait.
    $bare = new DeadlockException('Deadlock found when trying to get lock');

    expect(DatabaseErrors::isDeadlock($bare))->toBeTrue();
});

it('calls an error that is neither a lock conflict nor a deadlock neither', function () {
    $error = aMysqlError(1264, '22003', 'SQLSTATE[22003]: Numeric value out of range: 1264 Out of range value');

    expect(DatabaseErrors::isDeadlock($error))->toBeFalse()
        ->and(DatabaseErrors::isLockConflict($error))->toBeFalse();
});
