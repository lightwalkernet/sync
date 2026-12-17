<?php

namespace Lightwalker\Sync;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Lightwalker\Sync\Client\ConfigServerEndpoint;
use Lightwalker\Sync\Client\HttpTransport;
use Lightwalker\Sync\Client\ServerEndpoint;
use Lightwalker\Sync\Client\Transport;
use Lightwalker\Sync\Http\Controllers\PullController;
use Lightwalker\Sync\Http\Controllers\PushController;

class SyncServiceProvider extends ServiceProvider
{
    /**
     * Register any package services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/sync.php', 'sync');

        $this->app->bind(SyncRegistry::class, fn ($app) => new SyncRegistry($app['config']->get('sync.models', [])));

        $this->app->singleton(SequenceCounter::class);

        $this->app->bindIf(ServerEndpoint::class, ConfigServerEndpoint::class);
        $this->app->bindIf(Transport::class, HttpTransport::class);
    }

    /**
     * Bootstrap any package services.
     *
     * @throws InvalidArgumentException
     */
    public function boot(): void
    {
        SyncRole::current();

        $this->registerBlueprintMacro();
        $this->registerRouteMacro();
        $this->registerRateLimiter();

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/sync.php' => config_path('sync.php'),
            ], 'sync-config');

            $this->publishesMigrations([
                static::serverMigrationsPath() => database_path('migrations'),
            ], 'sync-server-migrations');

            $this->publishesMigrations([
                static::clientMigrationsPath() => database_path('migrations'),
            ], 'sync-client-migrations');
        }
    }

    /**
     * The `sync_sequence` migration. Hosts in the server role load it with `loadMigrationsFrom()`.
     */
    public static function serverMigrationsPath(): string
    {
        return dirname(__DIR__).'/database/migrations/server';
    }

    /**
     * The `sync_cursors` migration. Hosts in the client role load it with `loadMigrationsFrom()`.
     */
    public static function clientMigrationsPath(): string
    {
        return dirname(__DIR__).'/database/migrations/client';
    }

    /**
     * Register the schema macros:
     *
     * - `$table->syncable()`: a ULID key (`syncable('uuid')`: a UUID key), the sync columns and
     *   the soft-delete tombstone. For a new table.
     * - `$table->syncableColumns()`: only the sync columns, plus `deleted_at` if the table lacks it.
     *   For a table that already exists with its own key.
     * - `$table->syncableSeedingMark()`: the client-only `sync_seeded`, for a type that keeps the
     *   seeding mark (`'seeding' => true`). On the client's table only; the server never reads it.
     */
    protected function registerBlueprintMacro(): void
    {
        $syncColumns = static function (Blueprint $table): void {
            $table->unsignedBigInteger('sync_seq')->nullable()->index();
            $table->boolean('sync_dirty')->default(false);
            $table->unsignedInteger('sync_rev')->default(0);
        };

        Blueprint::macro('syncable', function (string $key = 'ulid') use ($syncColumns): void {
            /** @var Blueprint $this */
            match ($key) {
                'ulid' => $this->ulid('id')->primary(),
                'uuid' => $this->uuid('id')->primary(),
                default => throw new InvalidArgumentException("Unknown sync key [{$key}]. Use \"ulid\" or \"uuid\"."),
            };

            $syncColumns($this);
            $this->softDeletes();
        });

        Blueprint::macro('syncableSeedingMark', function (): void {
            /** @var Blueprint $this */
            $this->boolean('sync_seeded')->default(false);
        });

        Blueprint::macro('syncableColumns', function () use ($syncColumns): void {
            /** @var Blueprint $this */
            $syncColumns($this);

            $declared = collect($this->getAddedColumns())->contains(fn ($column) => $column->get('name') === 'deleted_at');

            if (! $declared && ! $this->connection->getSchemaBuilder()->hasColumn($this->getTable(), 'deleted_at')) {
                $this->softDeletes();
            }
        });
    }

    /**
     * Register `Route::sync()`: `POST sync/push` and `GET sync/pull`, rate limited. The host
     * supplies the prefix and the auth middleware, e.g. `auth:sanctum`.
     */
    protected function registerRouteMacro(): void
    {
        Router::macro('sync', function (): void {
            /** @var Router $this */
            $this->middleware('throttle:sync')->group(function (Router $router): void {
                $router->post('sync/push', PushController::class)->name('sync.push');
                $router->get('sync/pull', PullController::class)->name('sync.pull');
            });
        });
    }

    /**
     * `sync.server.requests_per_minute` per signed-in user.
     */
    protected function registerRateLimiter(): void
    {
        RateLimiter::for('sync', fn (Request $request) => Limit::perMinute((int) config('sync.server.requests_per_minute'))
            ->by('sync:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
    }
}
