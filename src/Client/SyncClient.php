<?php

namespace Lightwalker\Sync\Client;

use Carbon\CarbonInterval;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Lightwalker\Sync\Events\SyncRecordNotApplied;
use Lightwalker\Sync\Events\SyncRecordPulled;
use Lightwalker\Sync\Events\SyncRecordRejected;
use Lightwalker\Sync\Exceptions\SyncFailed;
use Lightwalker\Sync\Server\SyncServer;
use Lightwalker\Sync\SyncRegistry;
use Lightwalker\Sync\SyncRole;
use LogicException;
use Throwable;

/**
 * The client half of the protocol: push local changes, then pull the server's.
 *
 * Every write here goes through the query builder on purpose. Applying an acknowledgement or a
 * pulled row must not mark the row dirty again, which a model save would.
 *
 * @phpstan-import-type Definition from SyncRegistry
 */
class SyncClient
{
    /**
     * The SQLSTATE class of an integrity-constraint error: unique, primary key, not null, check,
     * foreign key, or a trigger's `RAISE()`. A pulled row refused with one of these will never fit,
     * so it is skipped. Every other database error fails the page, which is offered again.
     */
    public const INTEGRITY_CONSTRAINT_CLASS = '23';

    /**
     * Local table columns, keyed by connection and table.
     *
     * @var array<string, list<string>>
     */
    protected array $columns = [];

    public function __construct(
        protected SyncRegistry $registry,
        protected Transport $transport,
    ) {}

    /**
     * One full sync run: push, then pull. Only one run happens at a time; a second caller gets
     * null straight away instead of waiting.
     *
     * @param  bool  $forceGlobal  pull `global` types even if their `pull_every` hasn't elapsed
     *
     * @throws SyncFailed
     */
    public function run(bool $forceGlobal = false): ?SyncReport
    {
        $this->ensureClientRole();

        $lock = Cache::lock('sync:run', (int) config('sync.client.lock_seconds'));

        if (! $lock->get()) {
            return null;
        }

        try {
            $pushed = $this->push();
            [$pulled, $skipped, $notApplied] = $this->pull($forceGlobal);

            return new SyncReport($pushed, $pulled, $skipped, $notApplied);
        } finally {
            $lock->release();
        }
    }

    /**
     * Push every dirty row of every two-way type, in batches, in registration order.
     *
     * Each batch is read in key order, starting after the last key of the previous batch, so a row
     * that stays dirty (edited mid-push, or rejected) is offered once per run, not in a loop.
     *
     * @return int records the server acknowledged
     *
     * @throws SyncFailed
     */
    public function push(): int
    {
        $this->ensureClientRole();

        $acknowledged = 0;
        $batchSize = (int) config('sync.client.push_batch');

        foreach ($this->registry->types() as $type) {
            $definition = $this->registry->definition($type);

            if ($this->registry->isPullOnly($definition['model'])) {
                continue;
            }

            $model = $this->newModel($definition);
            $key = $model->getKeyName();
            $deletedAt = $model->getDeletedAtColumn();
            $marksSeeding = $definition['seeding'];
            $after = null;

            do {
                $rows = $model->getConnection()->table($model->getTable())
                    ->where('sync_dirty', true)
                    ->when($after !== null, fn ($query) => $query->where($key, '>', $after))
                    ->orderBy($key)
                    ->limit($batchSize)
                    ->get()
                    ->map(fn (object $row): array => (array) $row);

                if ($rows->isEmpty()) {
                    break;
                }

                $after = $rows->last()[$key];

                $response = $this->transport->push($type, $rows->map(fn (array $row): array => [
                    ...Arr::only($row, $definition['fields']),
                    'id' => $row[$key],
                    'deleted' => $row[$deletedAt] !== null,
                    ...($marksSeeding ? [
                        'seeded' => (bool) $row['sync_seeded'],
                        'known_seq' => $row['sync_seq'] === null ? null : (int) $row['sync_seq'],
                    ] : []),
                ])->all());

                $acknowledged += $this->applyAcknowledgements($type, $definition, $model, $response['records'], $rows->pluck('sync_rev', $key)->all());

                foreach ($response['rejected'] as $rejection) {
                    event(new SyncRecordRejected($type, $rejection['id'], $rejection['reason']));
                }
            } while ($rows->count() === $batchSize);
        }

        return $acknowledged;
    }

    /**
     * Pull every type in registration order. A `global` type is skipped until its `pull_every`
     * has elapsed since its last complete pull.
     *
     * @return array{int, int, int} rows written, rows skipped because they were dirty locally, rows
     *                              the local database refused
     *
     * @throws SyncFailed
     */
    public function pull(bool $forceGlobal = false): array
    {
        $this->ensureClientRole();

        $written = 0;
        $skipped = 0;
        $notApplied = 0;
        $limit = (int) config('sync.client.pull_limit');

        foreach ($this->registry->types() as $type) {
            $definition = $this->registry->definition($type);
            $model = $this->newModel($definition);
            $cursors = $model->getConnection()->table('sync_cursors');
            $cursor = $cursors->clone()->where('type', $type)->first();

            if (! $forceGlobal && $this->isFresh($definition, $cursor?->pulled_at)) {
                continue;
            }

            $after = (int) ($cursor->cursor ?? 0);

            do {
                $page = $this->transport->pull($type, $after, $limit);

                [$pageWritten, $pageSkipped, $pageNotApplied] = $this->applyPage($type, $model, $page['records'], $page['next_cursor']);

                $written += $pageWritten;
                $skipped += $pageSkipped;
                $notApplied += $pageNotApplied;
                $after = $page['next_cursor'];
            } while ($page['has_more']);

            $cursors->clone()->where('type', $type)->update(['pulled_at' => Carbon::now()]);
        }

        return [$written, $skipped, $notApplied];
    }

    /**
     * Delete the signed-in user's rows and cursors, children first. Global content stays.
     */
    public function signOut(): void
    {
        $this->ensureClientRole();

        foreach (array_reverse($this->registry->types()) as $type) {
            $definition = $this->registry->definition($type);

            if ($definition['scope'] !== 'user') {
                continue;
            }

            $model = $this->newModel($definition);

            $model->getConnection()->transaction(function () use ($model, $type): void {
                $model->getConnection()->table($model->getTable())->delete();
                $model->getConnection()->table('sync_cursors')->where('type', $type)->delete();
            });
        }
    }

    /**
     * Store each acknowledged `sync_seq`, and clear `sync_dirty` only where the row's revision is
     * still the one that was pushed. A row edited during the push stays dirty for the next one.
     *
     * An acknowledgement that carries the server's row (a record marked as seeding's alone, which
     * the server's row stood over) is written as a pulled row is, through the same columns, and
     * announced as one, but only where the row's revision is still the one that was pushed.
     * Otherwise nothing of it is kept, not even its `sync_seq`: the row changed on the phone
     * since, and the next push asks again from the number the phone last knew.
     *
     * Each returned row is written in its own savepoint, as a pulled row is. One the local
     * database refuses with an integrity-constraint error is skipped and announced by
     * `SyncRecordNotApplied` (`returned`); the other acknowledgements are kept and the run goes on
     * to the pull. The skipped row keeps everything it had, still unsent, so the next push offers
     * it again. Any other database error fails the run, with the connection put back to the
     * transaction level it started at, as a failed pulled page is.
     *
     * @param  Definition  $definition
     * @param  list<array{id: string, sync_seq: int, row?: array<string, mixed>}>  $acknowledgements
     * @param  array<string, int>  $pushedRevisions
     *
     * @throws Throwable the database's own error, after the rollback
     */
    protected function applyAcknowledgements(string $type, array $definition, Model $model, array $acknowledgements, array $pushedRevisions): int
    {
        $connection = $model->getConnection();
        $key = $model->getKeyName();
        $level = $connection->transactionLevel();

        try {
            [$taken, $refused] = $connection->transaction(function () use ($connection, $definition, $model, $key, $acknowledgements, $pushedRevisions): array {
                $taken = [];
                $refused = [];

                foreach ($acknowledgements as $acknowledgement) {
                    $row = fn () => $connection->table($model->getTable())->where($key, $acknowledgement['id']);
                    $unchanged = fn () => $row()->where('sync_rev', $pushedRevisions[$acknowledgement['id']] ?? -1);

                    if (! isset($acknowledgement['row'])) {
                        $row()->update(['sync_seq' => $acknowledgement['sync_seq']]);
                        $unchanged()->update(['sync_dirty' => false]);

                        continue;
                    }

                    $server = Arr::except(Arr::only($acknowledgement['row'], $this->pulledColumns($connection, $model->getTable())), [$key]);

                    try {
                        $written = $connection->transaction(fn (): int => $unchanged()->update([
                            ...$server,
                            'sync_seq' => $acknowledgement['sync_seq'],
                            'sync_dirty' => false,
                            ...($definition['seeding'] ? ['sync_seeded' => false] : []),
                        ]));
                    } catch (QueryException $exception) {
                        if (! $this->isIntegrityConstraintError($exception)) {
                            throw $exception;
                        }

                        $refused[] = [(string) $acknowledgement['id'], $exception];

                        continue;
                    }

                    if ($written === 1) {
                        $taken[] = [...$server, $key => $acknowledgement['id']];
                    }
                }

                return [$taken, $refused];
            });
        } catch (Throwable $exception) {
            $connection->rollBack($level);

            throw $exception;
        }

        foreach ($taken as $row) {
            event(new SyncRecordPulled($type, $model->newFromBuilder($row), ($row[$model->getDeletedAtColumn()] ?? null) !== null));
        }

        foreach ($refused as [$id, $exception]) {
            event(new SyncRecordNotApplied($type, $id, $exception, returned: true));
        }

        return count($acknowledgements);
    }

    /**
     * Write one pulled page and advance the type's cursor in the same transaction, then announce
     * each written row. Rows dirty locally are skipped: the local change is pushed and wins.
     * Columns the local table doesn't have are ignored, so an older schema still applies a newer
     * server's rows.
     *
     * Each row is written in its own savepoint. A row the local database refuses with an
     * integrity-constraint error is skipped, the page still commits and the cursor moves past it,
     * and `SyncRecordNotApplied` announces it: one row that can never fit must not stop every later
     * pull. Any other database error (a full disk, an I/O fault, a schema fault, a locked database)
     * fails the page: nothing of it is written, the cursor stays, and the next run offers it again.
     *
     * A failed page always leaves the connection at the transaction level it started at. On a full
     * disk SQLite ends the whole transaction itself, so Laravel's rollback to the row's savepoint
     * fails ("no such savepoint") and its count of open transactions stays too high; without the
     * rollback below, no later write on that connection would ever commit.
     *
     * @param  list<array<string, mixed>>  $records
     * @return array{int, int, int} rows written, rows skipped because they were dirty, rows refused
     *
     * @throws Throwable the database's own error, after the rollback
     */
    protected function applyPage(string $type, Model $model, array $records, int $nextCursor): array
    {
        $connection = $model->getConnection();
        $key = $model->getKeyName();
        $columns = $this->pulledColumns($connection, $model->getTable());

        $level = $connection->transactionLevel();

        try {
            [$written, $refused] = $connection->transaction(fn (): array => $this->writePage($connection, $model, $key, $columns, $records, $type, $nextCursor));
        } catch (Throwable $exception) {
            $connection->rollBack($level);

            throw $exception;
        }

        foreach ($written as $row) {
            event(new SyncRecordPulled(
                $type,
                $model->newFromBuilder($row),
                ($row[$model->getDeletedAtColumn()] ?? null) !== null,
            ));
        }

        foreach ($refused as [$id, $exception]) {
            event(new SyncRecordNotApplied($type, $id, $exception));
        }

        return [count($written), count($records) - count($written) - count($refused), count($refused)];
    }

    /**
     * The page's writes, inside its transaction: each row not dirty locally in its own savepoint,
     * then the type's cursor.
     *
     * @param  list<string>  $columns
     * @param  list<array<string, mixed>>  $records
     * @return array{list<array<string, mixed>>, list<array{string, QueryException}>} rows written, rows refused
     *
     * @throws QueryException any database error but an integrity-constraint one
     */
    protected function writePage(Connection $connection, Model $model, string $key, array $columns, array $records, string $type, int $nextCursor): array
    {
        $dirty = $records === [] ? [] : $connection->table($model->getTable())
            ->whereIn($key, array_column($records, $key))
            ->where('sync_dirty', true)
            ->pluck($key)
            ->all();

        $rows = array_values(array_filter(
            array_map(fn (array $record): array => Arr::only($record, $columns), $records),
            fn (array $row): bool => ! in_array($row[$key], $dirty, true),
        ));

        $written = [];
        $refused = [];

        foreach ($rows as $row) {
            try {
                $connection->transaction(fn () => $connection->table($model->getTable())->upsert([$row], [$key], array_values(array_diff(array_keys($row), [$key]))));

                $written[] = $row;
            } catch (QueryException $exception) {
                if (! $this->isIntegrityConstraintError($exception)) {
                    throw $exception;
                }

                $refused[] = [(string) $row[$key], $exception];
            }
        }

        $connection->table('sync_cursors')->upsert(
            [['type' => $type, 'cursor' => $nextCursor]],
            ['type'],
            ['cursor'],
        );

        return [$written, $refused];

    }

    /**
     * Whether the database refused a row because of its values, not because of a fault.
     */
    protected function isIntegrityConstraintError(QueryException $exception): bool
    {
        return str_starts_with((string) ($exception->errorInfo[0] ?? ''), self::INTEGRITY_CONSTRAINT_CLASS);
    }

    /**
     * Whether a `global` type was pulled within its `pull_every`. `user` types are always pulled.
     *
     * @param  Definition  $definition
     */
    protected function isFresh(array $definition, ?string $pulledAt): bool
    {
        if ($definition['scope'] !== 'global' || $definition['pull_every'] === null || $pulledAt === null) {
            return false;
        }

        return Carbon::parse($pulledAt)->add(CarbonInterval::make($definition['pull_every']))->isFuture();
    }

    /**
     * The columns a row from the server writes on the phone: the local table's own, without the
     * client-only ones. Others the server sends (a newer schema's, a server-only owner) are left.
     *
     * @return list<string>
     */
    protected function pulledColumns(Connection $connection, string $table): array
    {
        return array_values(array_diff($this->localColumns($connection, $table), SyncServer::CLIENT_ONLY_COLUMNS));
    }

    /**
     * @return list<string>
     */
    protected function localColumns(Connection $connection, string $table): array
    {
        return $this->columns[$connection->getName().'.'.$table]
            ??= $connection->getSchemaBuilder()->getColumnListing($table);
    }

    /**
     * @param  Definition  $definition
     */
    protected function newModel(array $definition): Model
    {
        return new $definition['model'];
    }

    /**
     * @throws LogicException
     */
    protected function ensureClientRole(): void
    {
        if (! SyncRole::current()->isClient()) {
            throw new LogicException('The sync client runs only in the client role (sync.role = client).');
        }
    }
}
