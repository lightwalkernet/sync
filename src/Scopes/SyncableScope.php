<?php

namespace Lightwalker\Sync\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Lightwalker\Sync\SequenceCounter;
use Lightwalker\Sync\Sync;
use Lightwalker\Sync\SyncRegistry;
use Lightwalker\Sync\SyncRole;
use LogicException;

class SyncableScope implements Scope
{
    /**
     * Syncable adds no query constraints. The scope exists to add `updateSynced()` to the builder.
     *
     * @param  Builder<Model>  $builder
     */
    public function apply(Builder $builder, Model $model): void
    {
        //
    }

    /**
     * Add the `updateSynced()` batch update to the builder.
     *
     * @param  Builder<Model>  $builder
     */
    public function extend(Builder $builder): void
    {
        $builder->macro('updateSynced', function (Builder $builder, array $values): int {
            return match (SyncRole::current()) {
                SyncRole::Server => $this->updateOnServer($builder, $values),
                SyncRole::Client => $this->updateOnClient($builder, $values),
                SyncRole::Off => $builder->update($values),
            };
        });
    }

    /**
     * Lock the matching rows, reserve one change number per row and give each row its own, in key order.
     *
     * @param  Builder<Model>  $builder
     * @param  array<string, mixed>  $values
     */
    protected function updateOnServer(Builder $builder, array $values): int
    {
        $model = $builder->getModel();
        $connection = $builder->getConnection();

        return $connection->transaction(function () use ($builder, $values, $model, $connection): int {
            $ids = (clone $builder)
                ->reorder()
                ->orderBy($model->getQualifiedKeyName())
                ->lockForUpdate()
                ->pluck($model->getQualifiedKeyName());

            if ($ids->isEmpty()) {
                return 0;
            }

            $sequence = app(SequenceCounter::class)->reserve($connection, $ids->count()) - $ids->count();

            foreach ($ids as $id) {
                $model->newQueryWithoutScopes()
                    ->whereKey($id)
                    ->update([...$values, 'sync_seq' => ++$sequence]);
            }

            return $ids->count();
        });
    }

    /**
     * Mark every matching row dirty and bump its revision in one update. A type that keeps the
     * seeding mark sets it as a model write does (`Syncable::seedingMark()`).
     *
     * @param  Builder<Model>  $builder
     * @param  array<string, mixed>  $values
     *
     * @throws LogicException for a pull-only type
     */
    protected function updateOnClient(Builder $builder, array $values): int
    {
        $model = $builder->getModel();

        if (app(SyncRegistry::class)->isPullOnly($model::class)) {
            throw new LogicException('['.$model::class.'] is pull-only: the client never writes it.');
        }

        $query = $builder->getQuery();
        $grammar = $query->getGrammar();

        $mark = match (true) {
            ! app(SyncRegistry::class)->marksSeeding($model::class) => [],
            ! Sync::isSeeding() => ['sync_seeded' => false],
            default => ['sync_seeded' => $query->raw('CASE WHEN '.$grammar->wrap('sync_dirty').' THEN '.$grammar->wrap('sync_seeded').' ELSE TRUE END')],
        };

        return $builder->update([
            ...$values,
            ...$mark,
            'sync_dirty' => true,
            'sync_rev' => $query->raw($grammar->wrap('sync_rev').' + 1'),
        ]);
    }
}
