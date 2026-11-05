<?php

namespace Lightwalker\Sync;

use InvalidArgumentException;

/**
 * The registered sync types, in registration order. That order is pull order: a parent type is
 * registered before the types that reference it.
 *
 * @phpstan-type Definition array{type: string, model: class-string, scope: 'user'|'global', fields: list<string>, owner_key: string, pull_every: ?string}
 */
class SyncRegistry
{
    /**
     * Registered types, keyed by type, in registration order.
     *
     * @var array<string, Definition>
     */
    protected array $types = [];

    /**
     * Type names, keyed by model class.
     *
     * @var array<class-string, string>
     */
    protected array $models = [];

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

            if (isset($this->models[$model])) {
                throw new InvalidArgumentException("Model [{$model}] is registered as both [{$this->models[$model]}] and [{$type}].");
            }

            $this->models[$model] = $type;
            $this->types[$type] = [
                'type' => $type,
                'model' => $model,
                'scope' => $scope,
                'fields' => array_values($definition['fields'] ?? []),
                'owner_key' => $definition['owner_key'] ?? 'user_id',
                'pull_every' => $definition['pull_every'] ?? null,
            ];
        }
    }

    public function has(string $model): bool
    {
        return isset($this->models[$model]);
    }

    public function hasType(string $type): bool
    {
        return isset($this->types[$type]);
    }

    /**
     * Every type name, in pull order.
     *
     * @return list<string>
     */
    public function types(): array
    {
        return array_keys($this->types);
    }

    /**
     * @throws InvalidArgumentException
     */
    public function typeFor(string $model): string
    {
        return $this->models[$model] ?? throw new InvalidArgumentException(
            "Model [{$model}] uses Syncable but is not registered in sync.models."
        );
    }

    /**
     * @return class-string
     *
     * @throws InvalidArgumentException
     */
    public function modelFor(string $type): string
    {
        return $this->definition($type)['model'];
    }

    /**
     * @return 'user'|'global'
     *
     * @throws InvalidArgumentException
     */
    public function scopeFor(string $model): string
    {
        return $this->definition($this->typeFor($model))['scope'];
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
        return $this->definition($this->typeFor($model))['fields'];
    }

    /**
     * Whether the client only pulls this type: a `global` scope, or a `user` scope with no fields.
     *
     * @throws InvalidArgumentException
     */
    public function isPullOnly(string $model): bool
    {
        $definition = $this->definition($this->typeFor($model));

        return $definition['scope'] === 'global' || $definition['fields'] === [];
    }

    /**
     * @return Definition
     *
     * @throws InvalidArgumentException
     */
    public function definition(string $type): array
    {
        return $this->types[$type] ?? throw new InvalidArgumentException("Sync type [{$type}] is not registered.");
    }
}
