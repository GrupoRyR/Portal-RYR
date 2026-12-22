<?php

namespace App\Delegations;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The global `seq` of the delegations (docs/contrato-suplencias.md §5.2):
 * one counter row, locked with SELECT … FOR UPDATE by every write in its own
 * transaction. The lock is held until the commit, so the next write waits
 * and a lower `seq` is never committed after a higher one; an app that
 * already read `after=1043` can never miss 1042. Gaps (a rolled back write)
 * are fine.
 *
 * SQLite ignores FOR UPDATE; it already allows a single writer at a time.
 */
final class DelegationSequence
{
    public const TABLE = 'delegation_sequence';

    private const ROW = 1;

    /**
     * The next `seq`. Must run inside the transaction of the write, before
     * any other query of it (one lock order, no deadlocks).
     */
    public static function next(): int
    {
        $connection = DB::connection();

        if ($connection->transactionLevel() === 0) {
            throw new LogicException('A delegation seq is only taken inside the transaction of its write.');
        }

        $row = self::lockQuery($connection)->first();

        if ($row === null) {
            throw new LogicException('The delegation sequence row is missing.');
        }

        $next = (int) $row->last_seq + 1;
        $connection->table(self::TABLE)->where('id', self::ROW)->update(['last_seq' => $next]);

        return $next;
    }

    /**
     * The highest `seq` handed out so far.
     */
    public static function current(): int
    {
        return (int) DB::table(self::TABLE)->where('id', self::ROW)->value('last_seq');
    }

    /**
     * Rows up to this `seq` were purged: an older cursor answers 410
     * (contract §7.5). 0 while nothing was ever purged.
     */
    public static function purgedThrough(): int
    {
        return (int) DB::table(self::TABLE)->where('id', self::ROW)->value('purged_through');
    }

    /**
     * The locking read of the counter row, on any connection (the tests
     * compile it for MySQL without connecting).
     */
    public static function lockQuery(ConnectionInterface $connection): Builder
    {
        return $connection->table(self::TABLE)->where('id', self::ROW)->limit(1)->lockForUpdate();
    }
}
