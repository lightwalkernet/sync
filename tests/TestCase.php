<?php

namespace Lightwalker\Sync\Tests;

use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Lightwalker\Sync\SyncServiceProvider;
use Lightwalker\Sync\Tests\Fixtures\Entry;
use Lightwalker\Sync\Tests\Fixtures\LibraryItem;
use Lightwalker\Sync\Tests\Fixtures\Note;
use Lightwalker\Sync\Tests\Fixtures\Notebook;
use Lightwalker\Sync\Tests\Fixtures\Page;
use Lightwalker\Sync\Tests\Fixtures\Profile;
use Orchestra\Testbench\TestCase as Orchestra;

/**
 * Each test gets a fresh in-memory SQLite database, migrated by `loadMigrationsFrom()`. No test
 * runs inside a wrapping transaction, so the package's own transactions are what is tested.
 *
 * Sync scenarios (`setUpSyncScenario()`) add three more in-memory databases in the same process:
 * `server` and two phones, `client_a` and `client_b`. The client's HTTP requests are routed into
 * this app's own `Route::sync()` endpoints, with the server's role and database swapped in for
 * the duration of each request. A bearer token is simply the user's id.
 */
abstract class TestCase extends Orchestra
{
    public const SYNC_URL = 'https://sync.test/api';

    /**
     * Runs on the client just before each push request reaches the server.
     */
    protected ?Closure $beforePushReachesServer = null;

    /**
     * Runs on the client just after each push request was handled by the server. Throw from it to
     * lose the server's acknowledgement.
     */
    protected ?Closure $afterPushHandledByServer = null;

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

        foreach (['server', 'client_a', 'client_b'] as $connection) {
            $app['config']->set("database.connections.{$connection}", [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ]);
        }

        $app['config']->set('sync.models', [
            'notes' => ['model' => Note::class, 'scope' => 'user', 'fields' => ['title', 'body', 'plays']],
            'library' => ['model' => LibraryItem::class, 'scope' => 'global', 'pull_every' => '1 day'],
            'profiles' => ['model' => Profile::class, 'scope' => 'user', 'fields' => [], 'owner_key' => 'id'],
        ]);

        $app['config']->set('sync.client.base_url', self::SYNC_URL);
        $app['config']->set('sync.client.retries', 0);

        $app['config']->set('auth.guards.sync-test', ['driver' => 'sync-test']);
        $app['auth']->viaRequest('sync-test', fn (Request $request) => $request->bearerToken()
            ? new GenericUser(['id' => $request->bearerToken()])
            : null);
    }

    protected function defineRoutes($router): void
    {
        Route::prefix('api')->middleware('auth:sync-test')->group(fn () => Route::sync());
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

    /**
     * Migrate the server and both phones, and route the client's HTTP to the server in-process.
     */
    protected function setUpSyncScenario(): void
    {
        $this->migrateConnection('server', SyncServiceProvider::serverMigrationsPath());
        $this->migrateConnection('client_a', SyncServiceProvider::clientMigrationsPath());
        $this->migrateConnection('client_b', SyncServiceProvider::clientMigrationsPath());

        Http::preventStrayRequests();
        Http::fake([self::SYNC_URL.'/*' => fn (ClientRequest $request) => $this->handleOnServer($request)]);
    }

    /**
     * Register the parent and child fixture types after the existing ones, and make their tables:
     * on the server and both phones, then the pages' owner column on the server only. Call it
     * after `setUpSyncScenario()`. Only the tests that use these types call it, so every other
     * test runs against exactly the types it always has.
     */
    protected function setUpChildTypes(string $key): void
    {
        config([
            'sync.models.notebooks' => ['model' => Notebook::class, 'scope' => 'user', 'key' => $key, 'fields' => ['title']],
            'sync.models.pages' => ['model' => Page::class, 'scope' => 'user', 'key' => $key, 'fields' => ['notebook_id', 'position', 'body']],
        ]);

        foreach (['server', 'client_a', 'client_b'] as $connection) {
            $this->migratePath($connection, __DIR__.'/Fixtures/child-migrations/both');
        }

        $this->migratePath('server', __DIR__.'/Fixtures/child-migrations/server');
    }

    /**
     * Register the fixture type that keeps the seeding mark after the existing ones, and make its
     * table: on the server and both phones, then the mark on the phones and a server-only column
     * on the server. Call it after `setUpSyncScenario()`. Only the seeding tests call it.
     */
    protected function setUpSeedingType(): void
    {
        config([
            'sync.models.entries' => ['model' => Entry::class, 'scope' => 'user', 'key' => 'uuid', 'fields' => ['title', 'done', 'body'], 'seeding' => true],
        ]);

        foreach (['server', 'client_a', 'client_b'] as $connection) {
            $this->migratePath($connection, __DIR__.'/Fixtures/seeding-migrations/both');
        }

        foreach (['client_a', 'client_b'] as $connection) {
            $this->migratePath($connection, __DIR__.'/Fixtures/seeding-migrations/client');
        }

        $this->migratePath('server', __DIR__.'/Fixtures/seeding-migrations/server');
    }

    /**
     * Run code as the server: its database and the server role.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    protected function onServer(Closure $callback): mixed
    {
        return $this->runAs('server', 'server', $callback);
    }

    /**
     * Run code on a phone, signed in as the user: its database, the client role and the token.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    protected function onClient(string $connection, string $userId, Closure $callback): mixed
    {
        $token = config('sync.client.token');
        config(['sync.client.token' => $userId]);

        try {
            return $this->runAs($connection, 'client', $callback);
        } finally {
            config(['sync.client.token' => $token]);
        }
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    protected function runAs(string $connection, string $role, Closure $callback): mixed
    {
        $previous = [config('database.default'), config('sync.role')];
        config(['database.default' => $connection, 'sync.role' => $role]);

        try {
            return $callback();
        } finally {
            config(['database.default' => $previous[0], 'sync.role' => $previous[1]]);
        }
    }

    protected function handleOnServer(ClientRequest $request): PromiseInterface
    {
        $isPush = str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/sync/push');

        if ($isPush && $this->beforePushReachesServer) {
            ($this->beforePushReachesServer)($request);
        }

        $response = $this->onServer(function () use ($request) {
            Auth::forgetGuards();

            return $this->call(
                $request->method(),
                $request->url(),
                server: $this->transformHeadersToServerVars(collect($request->headers())->map(fn (array $values) => $values[0])->all()),
                content: $request->body(),
            );
        });

        if ($isPush && $this->afterPushHandledByServer) {
            ($this->afterPushHandledByServer)($request);
        }

        return Http::response($response->getContent(), $response->getStatusCode());
    }

    protected function migrateConnection(string $connection, string $rolePath): void
    {
        foreach ([$rolePath, __DIR__.'/Fixtures/migrations'] as $path) {
            $this->artisan('migrate', ['--database' => $connection, '--path' => $path, '--realpath' => true])->assertSuccessful();
        }
    }

    protected function migratePath(string $connection, string $path): void
    {
        $this->artisan('migrate', ['--database' => $connection, '--path' => $path, '--realpath' => true])->assertSuccessful();
    }
}
