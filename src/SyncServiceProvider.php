<?php

namespace Lightwalker\Sync;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\ServiceProvider;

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
}
