<?php

namespace Lightwalker\Sync\Server;

use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Lightwalker\Sync\SyncRegistry;

/**
 * The server half of the protocol, behind `POST sync/push` and `GET sync/pull`.
 *
 * Records travel as raw column values, as the database stores them, so both sides apply them
 * without casts or mutators. The client-only columns never leave the server.
 *
 * @phpstan-import-type Definition from SyncRegistry
 */
class SyncServer
{
    /**
     * Columns that only mean something on the client.
     */
    public const CLIENT_ONLY_COLUMNS = ['sync_dirty', 'sync_rev'];

    /**
     * A rejected record's reason: its id is someone else's row. A missing row would get the same.
     */
    public const REJECTED_NOT_FOUND = 'not_found';

    /**
     * A rejected record's reason: the model's `acceptsSyncPush()` said no.
     */
    public const REJECTED_REFUSED = 'refused';

    /**
     * A rejected record's reason: the database refused the write, or it deadlocked.
     */
    public const REJECTED_INVALID = 'invalid';

    public function __construct(protected SyncRegistry $registry) {}

    /**
     * Rows changed after the cursor, oldest change first: the user's own rows for a `user` type,
     * every row for a `global` type. Tombstones are included.
     *
     * @return array{records: list<array<string, mixed>>, next_cursor: int, has_more: bool}
     */
    public function pull(string $type, string|int $userId, int $after, int $limit): array
    {
        $definition = $this->registry->definition($type);

        $rows = $this->newModel($definition)->newQueryWithoutScopes()
            ->when($definition['scope'] === 'user', fn ($query) => $query->where($definition['owner_key'], $userId))
            ->where('sync_seq', '>', $after)
            ->orderBy('sync_seq')
            ->limit($limit + 1)
            ->toBase()
            ->get();

        $records = $rows->take($limit)
            ->map(fn (object $row): array => Arr::except((array) $row, self::CLIENT_ONLY_COLUMNS))
            ->values()
            ->all();

        return [
            'records' => $records,
            'next_cursor' => $records === [] ? $after : (int) end($records)['sync_seq'],
            'has_more' => $rows->count() > $limit,
        ];
    }

    /**
     * Apply each pushed record in its own transaction, as the signed-in user. One record's answer
     * never stops the others.
     *
     * - The owner key always comes from the token, never from the record.
     * - Only allowlisted fields are written; everything else is dropped.
     * - A record that exists but belongs to someone else is rejected, with the same reason as a
     *   missing one would get, so a push can't probe for other users' ids.
     * - A record the model's `acceptsSyncPush()` refuses is rejected and nothing is written.
     * - A record the database refuses, or that deadlocks, is rejected and reported, and the next
     *   record goes on. The database's message is never sent back: it can name another person's
     *   values. A deadlock is a `DeadlockException`, not a `QueryException`, when it happens in
     *   the row write (a transaction inside the record's own).
     * - Re-sending an already applied record changes nothing and returns the same `sync_seq`.
     *
     * Anything else thrown is a fault in the server's code and fails the whole request.
     *
     * @param  list<array<string, mixed>>  $records  `id`, optional `deleted`, and field values
     * @return array{records: list<array{id: string, sync_seq: int}>, rejected: list<array{id: string, reason: string}>}
     */
    public function push(string $type, string|int $userId, array $records): array
    {
        $definition = $this->registry->definition($type);

        $result = ['records' => [], 'rejected' => []];

        foreach ($records as $record) {
            try {
                $outcome = $this->applyPushedRecord($definition, $userId, $record);
            } catch (QueryException|DeadlockException $exception) {
                report($exception);

                $outcome = self::REJECTED_INVALID;
            }

            is_int($outcome)
                ? $result['records'][] = ['id' => (string) $record['id'], 'sync_seq' => $outcome]
                : $result['rejected'][] = ['id' => (string) $record['id'], 'reason' => $outcome];
        }

        return $result;
    }

    /**
     * @param  Definition  $definition
     * @param  array<string, mixed>  $record
     * @return int|string the row's `sync_seq`, or the reason the record is rejected
     */
    protected function applyPushedRecord(array $definition, string|int $userId, array $record): int|string
    {
        $prototype = $this->newModel($definition);
        $ownerKey = $definition['owner_key'];

        return $prototype->getConnection()->transaction(function () use ($definition, $prototype, $ownerKey, $userId, $record): int|string {
            /** @var Model|null $existing */
            $existing = $prototype->newQueryWithoutScopes()->whereKey($record['id'])->lockForUpdate()->first();

            if ($existing !== null && (string) $existing->getAttribute($ownerKey) !== (string) $userId) {
                return self::REJECTED_NOT_FOUND;
            }

            $writable = array_values(array_diff($definition['fields'], [$ownerKey, $prototype->getKeyName()]));
            $incoming = Arr::only(
                $definition['model']::resolveSyncConflict(Arr::only($record, $writable), $existing),
                $writable,
            );

            $model = $existing ?? $this->newModel($definition)->forceFill([
                $prototype->getKeyName() => $record['id'],
                $ownerKey => $userId,
            ]);

            $model->setRawAttributes([...$model->getAttributes(), ...$incoming]);

            if (! $model->acceptsSyncPush($userId)) {
                return self::REJECTED_REFUSED;
            }

            if (filter_var($record['deleted'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                if (! $model->exists || $model->isDirty()) {
                    $model->save();
                }

                if (! $model->trashed()) {
                    $model->delete();
                }
            } elseif ($model->trashed()) {
                $model->restore();
            } else {
                $model->save();
            }

            return (int) $model->getAttribute('sync_seq');
        });
    }

    /**
     * @param  Definition  $definition
     */
    protected function newModel(array $definition): Model
    {
        return new $definition['model'];
    }
}
