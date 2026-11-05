<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Lightwalker\Sync\Tests\Fixtures\LibraryItem;
use Lightwalker\Sync\Tests\Fixtures\Note;
use Lightwalker\Sync\Tests\Fixtures\Profile;
use Lightwalker\Sync\Tests\Fixtures\TalliedNote;

/*
 * The server role's endpoints, called directly (server role, the default `testing` database).
 */

function asUser(string $userId = 'user-1'): array
{
    return ['Authorization' => "Bearer {$userId}"];
}

it('returns 401 without a signed-in user', function (string $method, string $uri) {
    $this->json($method, $uri, ['type' => 'notes', 'records' => []])->assertUnauthorized();
})->with([
    'push' => ['POST', '/api/sync/push'],
    'pull' => ['GET', '/api/sync/pull?type=notes'],
]);

it('returns 422 for an unknown type', function (string $method, string $uri) {
    $this->json($method, $uri, ['type' => 'secrets', 'records' => [['id' => (string) Str::ulid()]]], asUser())
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['type' => 'The selected type is invalid.']);
})->with([
    'push' => ['POST', '/api/sync/push'],
    'pull' => ['GET', '/api/sync/pull?type=secrets'],
]);

it('refuses a push for a pull-only type', function (string $type) {
    $this->postJson('/api/sync/push', ['type' => $type, 'records' => [['id' => (string) Str::ulid()]]], asUser())
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['type' => "The [{$type}] type is pull-only."]);
})->with(['library', 'profiles']);

it('returns 422 for a malformed push', function (array $payload, string $field) {
    $this->postJson('/api/sync/push', ['type' => 'notes', ...$payload], asUser())
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);
})->with([
    'no records' => [['records' => []], 'records'],
    'an id that is not a ULID' => [['records' => [['id' => '42']]], 'records.0.id'],
    'the same id twice' => [['records' => [['id' => '01JC0000000000000000000000'], ['id' => '01JC0000000000000000000000']]], 'records.0.id'],
    'a non-boolean deleted' => [['records' => [['id' => '01JC0000000000000000000000', 'deleted' => 'maybe']]], 'records.0.deleted'],
]);

it('returns 422 for a pull limit above the maximum', function () {
    config(['sync.server.max_pull_limit' => 10]);

    $this->getJson('/api/sync/pull?type=notes&limit=11', asUser())
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['limit']);
});

it('stores pushed values exactly as sent, untouched by the request middleware', function () {
    $id = (string) Str::ulid();

    $this->postJson('/api/sync/push', [
        'type' => 'notes',
        'records' => [['id' => $id, 'title' => '  padded  ', 'body' => '']],
    ], asUser())->assertOk()->assertJsonPath('data.records.0.id', $id);

    expect(DB::table('notes')->where('id', $id)->first())
        ->title->toBe('  padded  ')
        ->body->toBe('');
});

it('drops pushed fields that are not on the allowlist, whatever the client sends', function () {
    $id = (string) Str::ulid();

    $this->postJson('/api/sync/push', [
        'type' => 'notes',
        'records' => [['id' => $id, 'title' => 'Allowed', 'flagged' => true, 'sync_seq' => 999, 'user_id' => 'user-2']],
    ], asUser())->assertOk();

    expect(DB::table('notes')->where('id', $id)->first())
        ->title->toBe('Allowed')
        ->flagged->toBe(0)
        ->user_id->toBe('user-1')
        ->sync_seq->not->toBe(999);
});

it('creates a record pushed as already deleted as a tombstone', function () {
    $id = (string) Str::ulid();

    $this->postJson('/api/sync/push', [
        'type' => 'notes',
        'records' => [['id' => $id, 'title' => 'Gone', 'deleted' => true]],
    ], asUser())->assertOk();

    expect(Note::withTrashed()->find($id))
        ->trashed()->toBeTrue()
        ->user_id->toBe('user-1');
});

it('restores a deleted record when it is pushed again undeleted', function () {
    $note = Note::create(['user_id' => 'user-1', 'title' => 'Back']);
    $note->delete();

    $this->postJson('/api/sync/push', [
        'type' => 'notes',
        'records' => [['id' => $note->id, 'title' => 'Back again', 'deleted' => false]],
    ], asUser())->assertOk();

    expect(Note::find($note->id))->title->toBe('Back again');
});

it('returns tombstones and the cursor in a pull, without the client-only columns', function () {
    $note = Note::create(['user_id' => 'user-1', 'title' => 'Deleted']);
    $note->delete();

    $response = $this->getJson('/api/sync/pull?type=notes', asUser())->assertOk();

    expect($response->json('data.records'))->toHaveCount(1)
        ->and($response->json('data.records.0'))->not->toHaveKeys(['sync_dirty', 'sync_rev'])
        ->and($response->json('data.records.0.deleted_at'))->not->toBeNull()
        ->and($response->json('data.next_cursor'))->toBe(Note::withTrashed()->find($note->id)->sync_seq)
        ->and($response->json('data.has_more'))->toBeFalse();
});

it('pulls a global type for every user', function () {
    LibraryItem::create(['title' => 'Shared']);

    $this->getJson('/api/sync/pull?type=library', asUser('anyone'))
        ->assertOk()
        ->assertJsonCount(1, 'data.records');
});

it('pulls a user type by its owner key', function () {
    $userId = (string) Str::ulid();
    Profile::create(['id' => $userId, 'name' => 'Ann']);
    Profile::create(['name' => 'Bob']);

    $this->getJson('/api/sync/pull?type=profiles', asUser($userId))
        ->assertOk()
        ->assertJsonCount(1, 'data.records')
        ->assertJsonPath('data.records.0.id', $userId);
});

it('lets a model override last write wins', function () {
    config(['sync.models.tallied' => ['model' => TalliedNote::class, 'scope' => 'user', 'fields' => ['title', 'plays']]]);
    $note = Note::create(['user_id' => 'user-1', 'title' => 'Played', 'plays' => 5]);

    $this->postJson('/api/sync/push', [
        'type' => 'tallied',
        'records' => [['id' => $note->id, 'title' => 'Played', 'plays' => 3]],
    ], asUser())->assertOk();

    expect(DB::table('notes')->where('id', $note->id)->value('plays'))->toBe(5);
});

it('rate limits each user', function () {
    config(['sync.server.requests_per_minute' => 2]);

    $this->getJson('/api/sync/pull?type=notes', asUser())->assertOk();
    $this->getJson('/api/sync/pull?type=notes', asUser())->assertOk();
    $this->getJson('/api/sync/pull?type=notes', asUser())->assertTooManyRequests();

    Auth::forgetGuards();
    $this->getJson('/api/sync/pull?type=notes', asUser('user-2'))->assertOk();
});
