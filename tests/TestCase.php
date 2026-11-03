<?php

namespace Lightwalker\Sync\Tests;

use Illuminate\Support\Facades\DB;
use Lightwalker\Sync\SyncServiceProvider;
use Lightwalker\Sync\Tests\Fixtures\LibraryItem;
use Lightwalker\Sync\Tests\Fixtures\Note;
use Lightwalker\Sync\Tests\Fixtures\Profile;
use Orchestra\Testbench\TestCase as Orchestra;

/**
 * Each test gets a fresh in-memory SQLite database, migrated by `loadMigrationsFrom()`. No test
 * runs inside a wrapping transaction, so the package's own transactions are what is tested.
 */
abstract class TestCase extends Orchestra
{
    /**
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [SyncServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');

        $app['config']->set('sync.models', [
            'notes' => ['model' => Note::class, 'scope' => 'user', 'fields' => ['title', 'body', 'plays']],
            'library' => ['model' => LibraryItem::class, 'scope' => 'global', 'pull_every' => '1 day'],
            'profiles' => ['model' => Profile::class, 'scope' => 'user', 'fields' => [], 'owner_key' => 'id'],
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(SyncServiceProvider::serverMigrationsPath());
        $this->loadMigrationsFrom(SyncServiceProvider::clientMigrationsPath());
        $this->loadMigrationsFrom(__DIR__.'/Fixtures/migrations');
    }

    protected function useClientRole(): void
    {
        config(['sync.role' => 'client']);
    }

    protected function currentSequence(): int
    {
        return (int) DB::table('sync_sequence')->value('seq');
    }
}
