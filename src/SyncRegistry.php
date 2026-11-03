<?php

namespace Lightwalker\Sync;

use InvalidArgumentException;

class SyncRegistry
{
    /**
     * Registered types, keyed by model class.
     *
     * @var array<class-string, array{type: string, scope: 'user'|'global', fields: list<string>}>
     */
    protected array $definitions = [];

    /**
     * @param  array<string, array{model: class-string, scope: string, fields?: list<string>, pull_every?: string, owner_key?: string}>  $models
     *
     * @throws InvalidArgumentException
     */
    public function __construct(array $models)
    {
        foreach ($models as $type => $definition) {
            $model = $definition['model'] ?? throw new InvalidArgumentException("Sync type [{$type}] has no model.");
            $scope = $definition['scope'] ?? null;

            if (! in_array($scope, ['user', 'global'], true)) {
                throw new InvalidArgumentException("Sync type [{$type}] needs a scope of \"user\" or \"global\".");
            }

            if (isset($this->definitions[$model])) {
                throw new InvalidArgumentException("Model [{$model}] is registered as both [{$this->definitions[$model]['type']}] and [{$type}].");
            }

            $this->definitions[$model] = [
                'type' => $type,
                'scope' => $scope,
                'fields' => array_values($definition['fields'] ?? []),
            ];
        }
    }

    public function has(string $model): bool
    {
        return isset($this->definitions[$model]);
    }

    /**
     * @throws InvalidArgumentException
     */
    public function typeFor(string $model): string
    {
        return $this->definitionFor($model)['type'];
    }

    /**
     * @return 'user'|'global'
     *
     * @throws InvalidArgumentException
     */
    public function scopeFor(string $model): string
    {
        return $this->definitionFor($model)['scope'];
    }

    /**
     * The fields a client may write.
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException
     */
    public function fieldsFor(string $model): array
    {
        return $this->definitionFor($model)['fields'];
    }

    /**
     * Whether the client only pulls this type: a `global` scope, or a `user` scope with no fields.
     *
     * @throws InvalidArgumentException
     */
    public function isPullOnly(string $model): bool
    {
        $definition = $this->definitionFor($model);

        return $definition['scope'] === 'global' || $definition['fields'] === [];
    }

    /**
     * @return array{type: string, scope: 'user'|'global', fields: list<string>}
     *
     * @throws InvalidArgumentException
     */
    protected function definitionFor(string $model): array
    {
        return $this->definitions[$model] ?? throw new InvalidArgumentException(
            "Model [{$model}] uses Syncable but is not registered in sync.models."
        );
    }
}
