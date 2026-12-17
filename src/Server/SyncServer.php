<?php

namespace Lightwalker\Sync\Server;

use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Lightwalker\Sync\SequenceCounter;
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
    public const CLIENT_ONLY_COLUMNS = ['sync_dirty', 'sync_rev', 'sync_seeded'];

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
            ->map(fn (object $row): array => $this->outgoing((array) $row))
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
     * - A record the phone marked as seeding's alone (a type with `'seeding' => true`) does not
     *   replace a server row other than the one the phone last saw (`known_seq`), or one the
     *   phone never saw. Nothing is written; the record is acknowledged with the server's row,
     *   as a pull would send it, for the phone to take. The owner check comes first, so a push
     *   never fetches someone else's row.
     * - Each record's transaction locks the change counter before it locks the row, the order
     *   every other synced write takes them in, so a push never deadlocks with the website
     *   writing the same row. The counter is held for the record's whole transaction.
     *
     * Anything else thrown is a fault in the server's code and fails the whole request.
     *
     * @param  list<array<string, mixed>>  $records  `id`, optional `deleted`, `seeded` and `known_seq`, and field values
     * @return array{records: list<array{id: string, sync_seq: int, row?: array<string, mixed>}>, rejected: list<array{id: string, reason: string}>}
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

            $result[is_string($outcome) ? 'rejected' : 'records'][] = match (true) {
                is_int($outcome) => ['id' => (string) $record['id'], 'sync_seq' => $outcome],
                is_string($outcome) => ['id' => (string) $record['id'], 'reason' => $outcome],
                default => [
                    'id' => (string) $record['id'],
                    'sync_seq' => (int) $outcome->getAttribute('sync_seq'),
                    'row' => $this->outgoing($outcome->getAttributes()),
                ],
            };
        }

        return $result;
    }

    /**
     * @param  Definition  $definition
     * @param  array<string, mixed>  $record
     * @return int|string|Model the row's `sync_seq`; the reason the record is rejected; or the
     *                          server's row, which stands over a record marked as seeding's alone
     */
    protected function applyPushedRecord(array $definition, string|int $userId, array $record): int|string|Model
    {
        $prototype = $this->newModel($definition);
        $ownerKey = $definition['owner_key'];

        return $prototype->getConnection()->transaction(function () use ($definition, $prototype, $ownerKey, $userId, $record): int|string|Model {
            // the counter's lock before the row's, as every other synced write takes them
            app(SequenceCounter::class)->lock($prototype->getConnection());

            /** @var Model|null $existing */
            $existing = $prototype->newQueryWithoutScopes()->whereKey($record['id'])->lockForUpdate()->first();

            if ($existing !== null && (string) $existing->getAttribute($ownerKey) !== (string) $userId) {
                return self::REJECTED_NOT_FOUND;
            }

            if ($existing !== null && $this->standsOverSeeding($definition, $record, $existing)) {
                return $existing;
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
     * Whether the server's row stands over a pushed record: the type keeps the seeding mark, the
     * record says its changes were all seeding's, and the server's row is not the one the phone
     * last saw. A row the phone never saw (no `known_seq`), or one the server never numbered,
     * counts as not seen. A record without the mark, as an older client sends, is unmarked.
     *
     * @param  Definition  $definition
     * @param  array<string, mixed>  $record
     */
    protected function standsOverSeeding(array $definition, array $record, Model $existing): bool
    {
        if (! $definition['seeding'] || ! filter_var($record['seeded'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }

        $known = $record['known_seq'] ?? null;
        $current = $existing->getAttribute('sync_seq');

        return $known === null || $current === null || (int) $known !== (int) $current;
    }

    /**
     * A row as it leaves the server, in a pull or in a push's answer: raw column values, without
     * the client-only columns.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    protected function outgoing(array $row): array
    {
        return Arr::except($row, self::CLIENT_ONLY_COLUMNS);
    }

    /**
     * @param  Definition  $definition
     */
    protected function newModel(array $definition): Model
    {
        return new $definition['model'];
    }
}
