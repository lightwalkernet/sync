<?php

namespace Lightwalker\Sync;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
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
     * @throws \InvalidArgumentException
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
     * Register `$table->syncable()`: the ULID key, the sync columns and the soft-delete tombstone.
     */
    protected function registerBlueprintMacro(): void
    {
        Blueprint::macro('syncable', function (): void {
            /** @var Blueprint $this */
            $this->ulid('id')->primary();
            $this->unsignedBigInteger('sync_seq')->nullable()->index();
            $this->boolean('sync_dirty')->default(false);
            $this->unsignedInteger('sync_rev')->default(0);
            $this->softDeletes();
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
