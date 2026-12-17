<?php

namespace Lightwalker\Sync;

use InvalidArgumentException;

/**
 * The registered sync types, in registration order. That order is pull order: a parent type is
 * registered before the types that reference it.
 *
 * @phpstan-type Definition array{type: string, model: class-string, scope: 'user'|'global', key: 'ulid'|'uuid', fields: list<string>, owner_key: string, pull_every: ?string, seeding: bool}
 */
class SyncRegistry
{
    /**
     * The key kinds a type may use. A missing `key` means `ulid`.
     */
    public const KEYS = ['ulid', 'uuid'];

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
     * @param  array<string, array{model: class-string, scope: string, key?: string, fields?: list<string>, pull_every?: string, owner_key?: string, seeding?: bool}>  $models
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

            $key = $definition['key'] ?? 'ulid';

            if (! in_array($key, self::KEYS, true)) {
                throw new InvalidArgumentException("Sync type [{$type}] needs a key of \"ulid\" or \"uuid\".");
            }

            if (isset($this->models[$model])) {
                throw new InvalidArgumentException("Model [{$model}] is registered as both [{$this->models[$model]}] and [{$type}].");
            }

            $seeding = (bool) ($definition['seeding'] ?? false);

            if ($seeding && ($scope !== 'user' || ($definition['fields'] ?? []) === [])) {
                throw new InvalidArgumentException("Sync type [{$type}] marks seeding but is pull-only: only a two-way type can.");
            }

            $this->models[$model] = $type;
            $this->types[$type] = [
                'type' => $type,
                'model' => $model,
                'scope' => $scope,
                'key' => $key,
                'fields' => array_values($definition['fields'] ?? []),
                'owner_key' => $definition['owner_key'] ?? 'user_id',
                'pull_every' => $definition['pull_every'] ?? null,
                'seeding' => $seeding,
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
     * The kind of primary key the model's rows use.
     *
     * @return 'ulid'|'uuid'
     *
     * @throws InvalidArgumentException
     */
    public function keyFor(string $model): string
    {
        return $this->definition($this->typeFor($model))['key'];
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
     * Whether the type keeps the seeding mark: its rows say, on the client, when their unsent
     * changes were all made inside `Sync::seeding()`, and the push says so to the server.
     *
     * @throws InvalidArgumentException
     */
    public function marksSeeding(string $model): bool
    {
        return $this->definition($this->typeFor($model))['seeding'];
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
