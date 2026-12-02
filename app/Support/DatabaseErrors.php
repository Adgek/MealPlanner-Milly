<?php

namespace App\Support;

use Illuminate\Database\DeadlockException;
use PDOException;
use Throwable;

/**
 * Which database errors mean "something else held what this needed" (MM-24 review).
 *
 * Two MySQL errors look alike to Laravel and differ in what the database does:
 *
 *   - **1213, a deadlock.** MySQL rolls back the whole transaction. A caller that
 *     carries on commits what is left of it, so the failure must reach the caller's
 *     own transaction.
 *   - **1205, a lock-wait timeout.** MySQL rolls back only the statement
 *     (innodb_rollback_on_timeout is off), so the caller's transaction is intact.
 *
 * Laravel rethrows both as a DeadlockException when they happen inside a nested
 * transaction, so the class cannot tell them apart. The driver's number can. This
 * is the one place that reads it, so the planner, the refusal sentences and the
 * pages agree.
 *
 * Plain functions over a Throwable, with no database behind them, so each rule is
 * unit-tested by building the error by hand (AGENTS.md).
 */
final class DatabaseErrors
{
    /** MySQL 1205: a lock wait timed out. Only the statement is rolled back. */
    public const LOCK_WAIT_TIMEOUT = 1205;

    /** MySQL 1213: a deadlock. The whole transaction is rolled back. */
    public const DEADLOCK = 1213;

    /** The SQLSTATE every deadlock carries. */
    private const DEADLOCK_SQLSTATE = '40001';

    /**
     * The first driver error in the chain, as its SQLSTATE and MySQL number, or
     * null when there is none to read.
     *
     * Read from the driver's errorInfo where PDO filled it in. Failing that, from
     * the message: Laravel's own text ("SQLSTATE[HY000]: General error: 1205 ...")
     * carries the same two things.
     *
     * @return array{sqlstate: ?string, number: int}|null
     */
    public static function driverError(Throwable $failure): ?array
    {
        for ($error = $failure; $error !== null; $error = $error->getPrevious()) {
            if ($error instanceof PDOException
                && is_array($error->errorInfo)
                && isset($error->errorInfo[1])
                && is_numeric($error->errorInfo[1])
            ) {
                return ['sqlstate' => $error->errorInfo[0] ?? null, 'number' => (int) $error->errorInfo[1]];
            }

            if (preg_match('/SQLSTATE\[([0-9A-Z]+)\]: [^:]+: (\d{4}) /', $error->getMessage(), $match) === 1) {
                return ['sqlstate' => $match[1], 'number' => (int) $match[2]];
            }
        }

        return null;
    }

    /**
     * Is this a true deadlock, after which the caller's transaction is gone?
     *
     * A DeadlockException that carries no driver number at all is treated as one.
     * Nothing can show it is a lock-wait timeout, and losing a caller's work on a
     * guess is the worse mistake.
     */
    public static function isDeadlock(Throwable $failure): bool
    {
        $error = self::driverError($failure);

        if ($error === null) {
            return $failure instanceof DeadlockException;
        }

        return $error['number'] === self::DEADLOCK || $error['sqlstate'] === self::DEADLOCK_SQLSTATE;
    }

    /**
     * Did something else hold what this needed: a deadlock or a lock-wait timeout?
     */
    public static function isLockConflict(Throwable $failure): bool
    {
        if ($failure instanceof DeadlockException) {
            return true;
        }

        $error = self::driverError($failure);

        return $error !== null && in_array($error['number'], [self::LOCK_WAIT_TIMEOUT, self::DEADLOCK], true);
    }
}
