<?php

namespace Lightwalker\Sync\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Lightwalker\Sync\SequenceCounter;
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
            return SyncRole::current()->isServer()
                ? $this->updateOnServer($builder, $values)
                : $this->updateOnClient($builder, $values);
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
     * Mark every matching row dirty and bump its revision in one update.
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

        return $builder->update([
            ...$values,
            'sync_dirty' => true,
            'sync_rev' => $query->raw($query->getGrammar()->wrap('sync_rev').' + 1'),
        ]);
    }
}
