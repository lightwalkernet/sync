<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lightwalker\Sync\Client\SyncClient;
use Lightwalker\Sync\Tests\Fixtures\PlainNote;

/*
 * The off role (.ai/specs/seeding-mark-and-off-role.md, part 1): a synced model writes as a plain
 * model does, so a host can carry the package, and its models the trait, before its tables have
 * the sync columns. The endpoints answer 503 and the client does not run.
 */

beforeEach(function () {
    config([
        'database.connections.plain' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true],
        'sync.models.plain_notes' => ['model' => PlainNote::class, 'scope' => 'user', 'fields' => ['title', 'plays']],
        'sync.role' => 'off',
    ]);

    Schema::connection('plain')->create('plain_notes', function (Blueprint $table) {
        $table->ulid('id')->primary();
        $table->string('user_id');
        $table->string('title');
        $table->unsignedInteger('plays')->default(0);
        $table->softDeletes();
        $table->timestamps();
    });
});

it('writes a synced model as a plain one, on a table with no sync columns and no counter', function () {
    expect(Schema::connection('plain')->hasTable('sync_sequence'))->toBeFalse()
        ->and(Schema::connection('plain')->hasColumns('plain_notes', ['sync_seq', 'sync_dirty', 'sync_rev']))->toBeFalse();

    $note = PlainNote::create(['user_id' => 'user-1', 'title' => 'First']);
    $note->update(['title' => 'Second']);
    $note->increment('plays');
    $note->delete();

    expect(PlainNote::withTrashed()->find($note->id))
        ->title->toBe('Second')
        ->plays->toBe(1)
        ->trashed()->toBeTrue();

    $note->restore();
    PlainNote::query()->whereKey($note->id)->updateSynced(['title' => 'Third']);

    expect(DB::connection('plain')->table('plain_notes')->where('id', $note->id)->first())
        ->title->toBe('Third')
        ->deleted_at->toBeNull();
});

it('answers the push and the pull with a bare 503', function (string $method, string $uri) {
    $response = $this->withToken('user-1')->json($method, $uri, ['type' => 'notes', 'records' => []]);

    expect($response->status())->toBe(503)
        ->and($response->getContent())->toBe('');
})->with([
    'push' => ['POST', '/api/sync/push'],
    'pull' => ['GET', '/api/sync/pull?type=notes'],
]);

it('does not run the client', function () {
    app(SyncClient::class)->run();
})->throws(LogicException::class, 'only in the client role');
