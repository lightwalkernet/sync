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
                ])->all());

                $acknowledged += $this->applyAcknowledgements($model, $response['records'], $rows->pluck('sync_rev', $key)->all());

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
     * @param  list<array{id: string, sync_seq: int}>  $acknowledgements
     * @param  array<string, int>  $pushedRevisions
     */
    protected function applyAcknowledgements(Model $model, array $acknowledgements, array $pushedRevisions): int
    {
        $connection = $model->getConnection();

        $connection->transaction(function () use ($connection, $model, $acknowledgements, $pushedRevisions): void {
            foreach ($acknowledgements as $acknowledgement) {
                $row = fn () => $connection->table($model->getTable())->where($model->getKeyName(), $acknowledgement['id']);

                $row()->update(['sync_seq' => $acknowledgement['sync_seq']]);
                $row()->where('sync_rev', $pushedRevisions[$acknowledgement['id']] ?? -1)->update(['sync_dirty' => false]);
            }
        });

        return count($acknowledgements);
    }

    /**
     * Write one pulled page and advance the type's cursor in the same transaction, then announce
     * each written row. Rows dirty locally are skipped: the local change is pushed and wins.
     * Columns the local table doesn't have are ignored, so an older schema still applies a newer
     * server's rows.
     *
     * Each row is written in its own savepoint. A row the local database refuses is skipped, the
     * page still commits and the cursor moves past it, and `SyncRecordNotApplied` announces it:
     * one bad row must not stop every later pull. A deadlock or a locked database is not a refusal
     * (it arrives as a `DeadlockException`), so it still fails the page and nothing is lost.
     *
     * @param  list<array<string, mixed>>  $records
     * @return array{int, int, int} rows written, rows skipped because they were dirty, rows refused
     */
    protected function applyPage(string $type, Model $model, array $records, int $nextCursor): array
    {
        $connection = $model->getConnection();
        $key = $model->getKeyName();
        $columns = array_values(array_diff($this->localColumns($connection, $model->getTable()), SyncServer::CLIENT_ONLY_COLUMNS));

        [$written, $refused] = $connection->transaction(function () use ($connection, $model, $key, $columns, $records, $type, $nextCursor): array {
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
                    $refused[] = [(string) $row[$key], $exception];
                }
            }

            $connection->table('sync_cursors')->upsert(
                [['type' => $type, 'cursor' => $nextCursor]],
                ['type'],
                ['cursor'],
            );

            return [$written, $refused];
        });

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
