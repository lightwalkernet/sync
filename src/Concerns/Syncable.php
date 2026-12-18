<?php

namespace Lightwalker\Sync\Concerns;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUniqueStringIds;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Lightwalker\Sync\Scopes\SyncableScope;
use Lightwalker\Sync\SequenceCounter;
use Lightwalker\Sync\Sync;
use Lightwalker\Sync\SyncRegistry;
use Lightwalker\Sync\SyncRole;
use LogicException;

/**
 * Stamps every write made through the model instance: `save()`, `create()`, `update()`, `delete()`,
 * `restore()`, `increment()` and their quiet variants.
 *
 * - Server role: the write and the next `sync_seq` from the counter share one transaction.
 * - Client role: the row is marked `sync_dirty` and its `sync_rev` is bumped in the database,
 *   unless the type is pull-only. A type that keeps the seeding mark also sets `sync_seeded`
 *   (see `Sync::seeding()`).
 * - Off role: nothing is stamped. The model writes as a plain model does, and its table needs
 *   none of the sync columns.
 *
 * Not stamped: query-builder writes (`Model::query()->update()`, `insert()`, `upsert()`, builder
 * `delete()`, `DB::table()`). Use `updateSynced()` for batch updates. `forceDelete()` removes the
 * row without a tombstone, so a client that already pulled it keeps its copy.
 *
 * The primary key is a ULID or a UUID, as the type's `key` in `sync.models` says (ULID by
 * default), generated when the row is first saved. A key the host has already set is kept, so a
 * calculated UUID (e.g. a UUIDv5 of a natural key) survives.
 *
 * Use this trait instead of `SoftDeletes`, `HasUlids` and `HasUuids`, never alongside them. Do not
 * cast `sync_rev`.
 *
 * @mixin Model
 */
trait Syncable
{
    use HasUniqueStringIds;
    use SoftDeletes;

    /**
     * @throws LogicException when the model is not registered in `sync.models`
     */
    public static function bootSyncable(): void
    {
        if (! app(SyncRegistry::class)->has(static::class)) {
            throw new LogicException('Model ['.static::class.'] uses Syncable but is not registered in sync.models.');
        }

        static::addGlobalScope(new SyncableScope);
    }

    /**
     * Decide what a pushed record writes over the server's row. The default is last write wins:
     * every allowlisted field as the client sent it. Override to merge instead.
     *
     * Values are raw column values. Whatever this returns is filtered to the allowlist again.
     *
     * @param  array<string, mixed>  $incoming  the pushed values, already filtered to the allowlist
     * @param  static|null  $existing  the server's row, or null for a new record
     * @return array<string, mixed>
     */
    public static function resolveSyncConflict(array $incoming, ?Model $existing): array
    {
        return $incoming;
    }

    /**
     * Whether the server takes this pushed record from this user. The default takes every one.
     *
     * Called on the model as it would be saved: the pushed values applied over the server's row
     * (or a new row with its key and owner set), after the owner check and `resolveSyncConflict()`,
     * before anything is written, inside the record's transaction. `exists` says whether the row
     * is new; `getOriginal()` holds the server's values. A tombstone is offered too.
     *
     * Override it for every column that points at another owned row, and answer false when that
     * row is someone else's **or does not exist**. Never throw: anything thrown here fails the
     * whole push, and the phone that sent it stops syncing until the server is fixed. A missing
     * parent and another user's parent get the same answer, so a push cannot tell them apart.
     */
    public function acceptsSyncPush(string|int $userId): bool
    {
        return true;
    }

    /**
     * A new key of the type's registered kind: what `HasUlids` or `HasUuids` would generate.
     *
     * @throws InvalidArgumentException when the model is not registered in `sync.models`
     */
    public function newUniqueId(): string
    {
        return match (app(SyncRegistry::class)->keyFor(static::class)) {
            'uuid' => (string) Str::uuid7(),
            'ulid' => strtolower((string) Str::ulid()),
        };
    }

    /**
     * @param  mixed  $value
     *
     * @throws InvalidArgumentException when the model is not registered in `sync.models`
     */
    protected function isValidUniqueId($value): bool
    {
        return match (app(SyncRegistry::class)->keyFor(static::class)) {
            'uuid' => Str::isUuid($value),
            'ulid' => Str::isUlid($value),
        };
    }

    public function initializeSyncable(): void
    {
        $this->mergeCasts([
            'sync_seq' => 'integer',
            'sync_dirty' => 'boolean',
            'sync_seeded' => 'boolean',
        ]);
    }

    /**
     * @param  Builder<static>  $query
     */
    protected function performInsert(Builder $query)
    {
        return $this->writeSynced(fn (): bool => parent::performInsert($query));
    }

    /**
     * @param  Builder<static>  $query
     */
    protected function performUpdate(Builder $query)
    {
        return $this->writeSynced(fn (): bool => parent::performUpdate($query));
    }

    /**
     * Soft delete with the sync stamp in the same update. Mirrors `SoftDeletes::runSoftDelete()`,
     * which writes through the query builder and so would not be stamped.
     */
    protected function runSoftDelete()
    {
        $this->writeSynced(function (array $stamped): void {
            $query = $this->setKeysForSaveQuery($this->newModelQuery());

            $time = $this->freshTimestamp();

            $columns = [$this->getDeletedAtColumn() => $this->fromDateTime($time)];

            $this->{$this->getDeletedAtColumn()} = $time;

            if ($this->usesTimestamps() && ! is_null($this->getUpdatedAtColumn())) {
                $this->{$this->getUpdatedAtColumn()} = $time;

                $columns[$this->getUpdatedAtColumn()] = $this->fromDateTime($time);
            }

            $query->update([...$columns, ...$stamped]);

            $this->syncOriginalAttributes([...array_keys($columns), ...array_keys($stamped)]);
        });

        $this->fireModelEvent('trashed', false);
    }

    protected function incrementOrDecrement($column, $amount, $extra, $method)
    {
        if (! $this->exists) {
            return parent::incrementOrDecrement($column, $amount, $extra, $method);
        }

        return $this->writeSynced(fn (array $stamped) => tap(
            parent::incrementOrDecrement($column, $amount, [...$extra, ...$stamped], $method),
            fn () => $this->syncOriginalAttributes(array_keys($stamped)),
        ));
    }

    protected function incrementOrDecrementEach(array $columns, array $extra, string $method)
    {
        if (! $this->exists) {
            return parent::incrementOrDecrementEach($columns, $extra, $method);
        }

        return $this->writeSynced(fn (array $stamped) => tap(
            parent::incrementOrDecrementEach($columns, [...$extra, ...$stamped], $method),
            fn () => $this->syncOriginalAttributes(array_keys($stamped)),
        ));
    }

    /**
     * Stamp the model for its role, then run the row write.
     *
     * On the server the change number is reserved immediately before the write, in the same
     * transaction. On the client `sync_rev` is incremented in SQL, so a stale instance can never
     * write back a revision a push is waiting on.
     *
     * @template TResult
     *
     * @param  Closure(array<string, mixed>): TResult  $write  receives the stamped columns
     * @return TResult
     */
    protected function writeSynced(Closure $write): mixed
    {
        $role = SyncRole::current();

        if ($role->isOff()) {
            return $write([]);
        }

        $connection = $this->getConnection();

        if ($role->isServer()) {
            return $connection->transaction(fn () => $write($this->stampSyncColumns([
                'sync_seq' => app(SequenceCounter::class)->reserve($connection),
            ])));
        }

        if (app(SyncRegistry::class)->isPullOnly(static::class)) {
            return $write([]);
        }

        $stamped = $this->stampSyncColumns([
            ...$this->seedingMark($connection),
            'sync_dirty' => true,
            'sync_rev' => $this->exists
                ? $connection->raw($connection->getQueryGrammar()->wrap('sync_rev').' + 1')
                : (int) $this->getAttribute('sync_rev') + 1,
        ]);

        try {
            return $write($stamped);
        } finally {
            $this->refreshStampedColumns();
        }
    }

    /**
     * The seeding mark for this write, for a type that keeps it: set by a write inside
     * `Sync::seeding()` to a new row or a row with nothing unsent, left as it is by one to a row
     * already unsent, cleared by any write outside the block.
     *
     * "Already unsent" is read in the same statement as the write, so a push acknowledged in the
     * meantime cannot leave it out of date. It comes before `sync_dirty` in the update: MySQL
     * reads a column assigned earlier in the same `SET` as its new value.
     *
     * @return array<string, mixed>
     */
    protected function seedingMark(Connection $connection): array
    {
        if (! app(SyncRegistry::class)->marksSeeding(static::class)) {
            return [];
        }

        if (! Sync::isSeeding()) {
            return ['sync_seeded' => false];
        }

        if (! $this->exists) {
            return ['sync_seeded' => true];
        }

        $grammar = $connection->getQueryGrammar();

        return ['sync_seeded' => $connection->raw('CASE WHEN '.$grammar->wrap('sync_dirty').' THEN '.$grammar->wrap('sync_seeded').' ELSE TRUE END')];
    }

    /**
     * Set the stamped columns on the model, after its other attributes and in the order given, so
     * an update assigns them in that order.
     *
     * Each one's original is forgotten, so the update always writes it. The instance's original
     * is what it read, which can be out of date: an acknowledgement, a returned row or seeding may
     * have written the row since. A stamp equal to that stale original would otherwise be left out
     * as unchanged, and the row would stay clean, or keep a mark it should lose.
     *
     * @param  array<string, mixed>  $columns
     * @return array<string, mixed>
     */
    protected function stampSyncColumns(array $columns): array
    {
        foreach ($columns as $column => $value) {
            unset($this->attributes[$column], $this->original[$column]);

            $this->setAttribute($column, $value);
        }

        return $columns;
    }

    /**
     * Replace each stamp written as SQL (the `sync_rev` increment, the seeding mark on a row that
     * exists) with the value the database now holds.
     */
    protected function refreshStampedColumns(): void
    {
        $columns = array_keys(array_filter(
            Arr::only($this->attributes, ['sync_rev', 'sync_seeded']),
            fn (mixed $value): bool => $value instanceof Expression,
        ));

        if ($columns === []) {
            return;
        }

        $stored = (array) $this->newQueryWithoutScopes()
            ->useWritePdo()
            ->whereKey($this->getKey())
            ->toBase()
            ->first($columns);

        foreach ($columns as $column) {
            $value = $column === 'sync_rev' ? (int) $stored[$column] : $stored[$column];

            $this->attributes[$column] = $value;

            if (array_key_exists($column, $this->changes)) {
                $this->changes[$column] = $value;
            }

            $this->syncOriginalAttribute($column);
        }
    }
}
