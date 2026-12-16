<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Lightwalker\Sync\Server\SyncServer;
use Lightwalker\Sync\SyncRegistry;

/*
 * When the server's sync work throws, the phone hears a bare 500, whatever `app.debug` says: the
 * message can carry the database's words and another person's values
 * (.ai/specs/refusals-and-child-tables.md, the follow-up).
 */

/**
 * A message a debug page would show: a statement and a value that is not the caller's.
 */
const PLANTED_MESSAGE = 'SQLSTATE[HY000]: planted, select * from notes where user_id = \'user-2\'';

beforeEach(function () {
    config(['app.debug' => true]);
    Exceptions::fake();

    $this->app->bind(SyncServer::class, fn ($app) => new class($app->make(SyncRegistry::class)) extends SyncServer
    {
        public function pull(string $type, string|int $userId, int $after, int $limit): array
        {
            throw new RuntimeException(PLANTED_MESSAGE);
        }

        public function push(string $type, string|int $userId, array $records): array
        {
            throw new RuntimeException(PLANTED_MESSAGE);
        }
    });
});

it('answers a bare 500 and reports the exception when the sync work throws', function (string $method, string $uri, array $payload) {
    $response = $this->json($method, $uri, $payload, ['Authorization' => 'Bearer user-1']);

    expect($response->getStatusCode())->toBe(500)
        ->and($response->getContent())->toBe('')
        ->not->toContain('planted');
    Exceptions::assertReported(fn (RuntimeException $exception) => $exception->getMessage() === PLANTED_MESSAGE);
})->with([
    'push' => fn () => ['POST', '/api/sync/push', ['type' => 'notes', 'records' => [['id' => strtolower((string) Str::ulid()), 'title' => 'x']]]],
    'pull' => fn () => ['GET', '/api/sync/pull?type=notes', []],
]);

it('still answers validation and authentication as before', function () {
    $this->postJson('/api/sync/push', ['type' => 'notes', 'records' => []], ['Authorization' => 'Bearer user-1'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['records']);

    Auth::forgetGuards();
    $this->getJson('/api/sync/pull?type=notes')->assertUnauthorized();
});
