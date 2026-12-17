<?php

namespace Lightwalker\Sync;

use Illuminate\Database\Connection;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

class SequenceCounter
{
    /**
     * Reserve the next `$count` change numbers and return the last one.
     *
     * The update row-locks the counter until the caller's transaction commits, so numbers commit in
     * order. Call it as the last statement before the row write, and keep the transaction short.
     *
     * @throws LogicException when called outside a transaction
     * @throws RuntimeException when `sync_sequence` does not hold exactly one row
     */
    public function reserve(Connection $connection, int $count = 1): int
    {
        if ($count < 1) {
            throw new InvalidArgumentException('At least one change number must be reserved.');
        }

        if ($connection->transactionLevel() === 0) {
            throw new LogicException('Change numbers must be reserved inside the write\'s transaction.');
        }

        $updated = $connection->table('sync_sequence')->increment('seq', $count);

        if ($updated !== 1) {
            throw new RuntimeException("sync_sequence must hold exactly one row, found {$updated}. Run the sync server migration.");
        }

        return (int) $connection->table('sync_sequence')->useWritePdo()->value('seq');
    }

    /**
     * Lock the counter, taking no number, until the caller's transaction ends.
     *
     * For a transaction that must lock a synced row before it writes: take this first. Every
     * synced write takes the counter's lock before its row's (`reserve()` comes before the write),
     * so a transaction that locked a row first and then waited for the counter could deadlock
     * with one that holds the counter and waits for that row. The counter is then held for the
     * whole transaction, so keep it short.
     *
     * @throws LogicException when called outside a transaction
     * @throws RuntimeException when `sync_sequence` does not hold exactly one row
     */
    public function lock(Connection $connection): void
    {
        if ($connection->transactionLevel() === 0) {
            throw new LogicException('The counter can only be locked inside a transaction.');
        }

        $rows = $connection->table('sync_sequence')->useWritePdo()->lockForUpdate()->get(['seq'])->count();

        if ($rows !== 1) {
            throw new RuntimeException("sync_sequence must hold exactly one row, found {$rows}. Run the sync server migration.");
        }
    }
}
