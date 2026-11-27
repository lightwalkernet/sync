<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Lightwalker\Sync\Client\SyncClient;
use Lightwalker\Sync\Events\SyncRecordPulled;
use Lightwalker\Sync\Events\SyncRecordRejected;
use Lightwalker\Sync\Exceptions\SyncFailed;
use Lightwalker\Sync\Tests\Fixtures\LibraryItem;
use Lightwalker\Sync\Tests\Fixtures\Note;
use Lightwalker\Sync\Tests\Fixtures\Profile;

/*
 * The scenarios the spec requires (.ai/rules/sync.md, "Testing"), each run end to end: a phone's
 * database, the HTTP transport, the real endpoints and the server's database.
 *
 * Every scenario runs once with ULID keys and once with UUID keys on `notes` and `library`.
 * `profiles` keeps ULIDs: its key is the user's id.
 */

beforeEach(function () {
    $key = $this->providedData()[0];

    config(['sync.models.notes.key' => $key, 'sync.models.library.key' => $key]);

    $this->setUpSyncScenario();
})->with(['ulid', 'uuid']);

/**
 * The note's row as stored on one side (server or phone), without casts.
 */
function noteOn(string $connection, string $id): ?object
{
    return DB::connection($connection)->table('notes')->where('id', $id)->first();
}

it('round-trips a create, an update and a delete', function () {
    $id = $this->onClient('client_a', 'user-1', function () {
        $note = Note::create(['title' => 'First']);
        app(SyncClient::class)->run();

        return $note->id;
    });

    expect(noteOn('server', $id))
        ->user_id->toBe('user-1')
        ->title->toBe('First')
        ->sync_seq->toBeGreaterThan(0)
        ->and(noteOn('client_a', $id))
        ->sync_dirty->toBe(0)
        ->sync_seq->toBe(noteOn('server', $id)->sync_seq);

    $this->onClient('client_a', 'user-1', function () use ($id) {
        Note::find($id)->update(['title' => 'Second']);
        app(SyncClient::class)->run();
    });

    expect(noteOn('server', $id)->title)->toBe('Second');

    $this->onClient('client_a', 'user-1', function () use ($id) {
        Note::find($id)->delete();
        app(SyncClient::class)->run();
    });

    expect(noteOn('server', $id)->deleted_at)->not->toBeNull()
        ->and(noteOn('client_a', $id)->sync_dirty)->toBe(0);
});

it('pulls a change made on the server', function () {
    $id = $this->onServer(fn () => Note::create(['user_id' => 'user-1', 'title' => 'From the web'])->id);

    $report = $this->onClient('client_a', 'user-1', fn () => app(SyncClient::class)->run());

    expect($report->pulled)->toBe(1)
        ->and(noteOn('client_a', $id))
        ->title->toBe('From the web')
        ->sync_dirty->toBe(0)
        ->sync_rev->toBe(0);
});

it('keeps a row dirty when it is edited during its push', function () {
    $id = $this->onClient('client_a', 'user-1', fn () => Note::create(['title' => 'Original'])->id);

    $this->beforePushReachesServer = function () use ($id) {
        $this->beforePushReachesServer = null;
        Note::find($id)->update(['title' => 'Edited mid-push']);
    };

    $this->onClient('client_a', 'user-1', fn () => app(SyncClient::class)->push());

    expect(noteOn('server', $id)->title)->toBe('Original')
        ->and(noteOn('client_a', $id))
        ->title->toBe('Edited mid-push')
        ->sync_dirty->toBe(1);

    $this->onClient('client_a', 'user-1', fn () => app(SyncClient::class)->push());

    expect(noteOn('server', $id)->title)->toBe('Edited mid-push')
        ->and(noteOn('client_a', $id)->sync_dirty)->toBe(0);
});

it('re-pushes idempotently after losing the server acknowledgement', function () {
    $id = $this->onClient('client_a', 'user-1', fn () => Note::create(['title' => 'Once'])->id);

    $this->afterPushHandledByServer = function () {
        $this->afterPushHandledByServer = null;

        throw new ConnectionException('The app was killed before the response arrived.');
    };

    expect(fn () => $this->onClient('client_a', 'user-1', fn () => app(SyncClient::class)->run()))
        ->toThrow(SyncFailed::class, 'could not be reached');

    $sequenceAfterFirstPush = noteOn('server', $id)->sync_seq;
    expect(noteOn('client_a', $id)->sync_dirty)->toBe(1);

    $this->onClient('client_a', 'user-1', fn () => app(SyncClient::class)->run());

    expect(DB::connection('server')->table('notes')->count())->toBe(1)
        ->and(noteOn('server', $id))
        ->title->toBe('Once')
        ->sync_seq->toBe($sequenceAfterFirstPush)
        ->and(noteOn('client_a', $id))
        ->sync_dirty->toBe(0)
        ->sync_seq->toBe($sequenceAfterFirstPush);
});

it('skips pulled rows that are dirty locally, and the local change then wins', function () {
    $id = $this->onServer(fn () => Note::create(['user_id' => 'user-1', 'title' => 'Original'])->id);
    $this->onClient('client_a', 'user-1', fn () => app(SyncClient::class)->run());

    $this->onServer(fn () => Note::find($id)->update(['title' => 'Server edit']));

    [$written, $skipped] = $this->onClient('client_a', 'user-1', function () use ($id) {
        Note::find($id)->update(['title' => 'Phone edit']);

        return app(SyncClient::class)->pull();
    });

    expect([$written, $skipped])->toBe([0, 1])
        ->and(noteOn('client_a', $id))
        ->title->toBe('Phone edit')
        ->sync_dirty->toBe(1);

    $this->onClient('client_a', 'user-1', fn () => app(SyncClient::class)->run());

    expect(noteOn('server', $id)->title)->toBe('Phone edit')
        ->and(noteOn('client_a', $id))
        ->title->toBe('Phone edit')
        ->sync_dirty->toBe(0);
});

it('pages through a pull while has_more is true', function () {
    config(['sync.client.pull_limit' => 2]);
    $this->onServer(function () {
        foreach (range(1, 5) as $number) {
            Note::create(['user_id' => 'user-1', 'title' => "Note {$number}"]);
        }
    });

    $report = $this->onClient('client_a', 'user-1', fn () => app(SyncClient::class)->run());

    $notePulls = Http::recorded(fn (ClientRequest $request) => str_contains($request->url(), 'type=notes'));

    expect($report->pulled)->toBe(5)
        ->and(DB::connection('client_a')->table('notes')->count())->toBe(5)
        ->and($notePulls)->toHaveCount(3)
        ->and((int) DB::connection('client_a')->table('sync_cursors')->where('type', 'notes')->value('cursor'))
        ->toBe((int) DB::connection('server')->table('notes')->max('sync_seq'));
});

it('converges two phones signed in as the same user', function () {
    $id = $this->onClient('client_a', 'user-1', function () {
        $id = Note::create(['title' => 'Written on A'])->id;
        app(SyncClient::class)->run();

        return $id;
    });

    $this->onClient('client_b', 'user-1', function () use ($id) {
        app(SyncClient::class)->run();
        Note::find($id)->update(['title' => 'Edited on B']);
        app(SyncClient::class)->run();
    });

    $this->onClient('client_a', 'user-1', fn () => app(SyncClient::class)->run());

    expect([noteOn('client_a', $id)->title, noteOn('client_b', $id)->title, noteOn('server', $id)->title])
        ->toBe(['Edited on B', 'Edited on B', 'Edited on B'])
        ->and([noteOn('client_a', $id)->sync_seq, noteOn('client_b', $id)->sync_seq])
        ->toBe([noteOn('server', $id)->sync_seq, noteOn('server', $id)->sync_seq]);
});

it('pulls a global type only once its pull_every has elapsed', function () {
    $this->onServer(fn () => LibraryItem::create(['title' => 'First']));
    $this->onClient('client_a', 'user-1', fn () => app(SyncClient::class)->run());

    $this->onServer(fn () => LibraryItem::create(['title' => 'Second']));
    $this->onClient('client_a', 'user-1', fn () => app(SyncClient::class)->run());

    expect(DB::connection('client_a')->table('library_items')->count())->toBe(1);

    $this->travel(1)->days();
    $this->travel(1)->minutes();
    $this->onClient('client_a', 'user-1', fn () => app(SyncClient::class)->run());

    expect(DB::connection('client_a')->table('library_items')->count())->toBe(2);
});

it('pulls a global type early when forced', function () {
    $this->onServer(fn () => LibraryItem::create(['title' => 'First']));
    $this->onClient('client_a', 'user-1', fn () => app(SyncClient::class)->run());
    $this->onServer(fn () => LibraryItem::create(['title' => 'Second']));

    $this->onClient('client_a', 'user-1', fn () => app(SyncClient::class)->run(forceGlobal: true));

    expect(DB::connection('client_a')->table('library_items')->count())->toBe(2);
});

it('ignores a pushed user_id and stamps the token user', function () {
    // Even with the owner key on the allowlist, the token decides it.
    config(['sync.models.notes.fields' => ['title', 'body', 'plays', 'user_id']]);

    $id = $this->onClient('client_a', 'user-1', function () {
        $id = Note::create(['title' => 'Mine', 'user_id' => 'user-2'])->id;
        app(SyncClient::class)->push();

        return $id;
    });

    expect(noteOn('server', $id)->user_id)->toBe('user-1');
});

it('rejects a push for a row that belongs to another user, and leaves that row alone', function () {
    Event::fake([SyncRecordRejected::class]);
    $id = $this->onServer(fn () => Note::create(['user_id' => 'user-2', 'title' => 'Not yours'])->id);

    $this->onClient('client_a', 'user-1', function () use ($id) {
        Note::create(['id' => $id, 'title' => 'Taken over']);
        app(SyncClient::class)->push();
    });

    expect(noteOn('server', $id))
        ->user_id->toBe('user-2')
        ->title->toBe('Not yours')
        ->and(noteOn('client_a', $id)->sync_dirty)->toBe(1);
    Event::assertDispatched(SyncRecordRejected::class, fn (SyncRecordRejected $event) => $event->id === $id
        && $event->type === 'notes'
        && $event->reason === 'not_found');
});

it('drops a field that is not on the allowlist', function () {
    $id = $this->onClient('client_a', 'user-1', function () {
        $id = Note::create(['title' => 'Allowed', 'flagged' => true])->id;
        app(SyncClient::class)->push();

        return $id;
    });

    expect(noteOn('server', $id))
        ->title->toBe('Allowed')
        ->flagged->toBe(0);
});

it('wipes the user\'s rows and cursors on sign-out and keeps global content', function () {
    $userId = (string) Str::ulid();
    $this->onServer(function () use ($userId) {
        Note::create(['user_id' => $userId, 'title' => 'Personal']);
        Profile::create(['id' => $userId, 'name' => 'Ann']);
        LibraryItem::create(['title' => 'Shared']);
    });

    $this->onClient('client_a', $userId, function () {
        app(SyncClient::class)->run();
        app(SyncClient::class)->signOut();
    });

    $client = DB::connection('client_a');
    expect($client->table('notes')->count())->toBe(0)
        ->and($client->table('profiles')->count())->toBe(0)
        ->and($client->table('library_items')->count())->toBe(1)
        ->and($client->table('sync_cursors')->pluck('type')->all())->toBe(['library']);
});

it('pulls only the user\'s own rows', function () {
    $userId = (string) Str::ulid();
    $this->onServer(function () use ($userId) {
        Note::create(['user_id' => $userId, 'title' => 'Mine']);
        Note::create(['user_id' => 'someone-else', 'title' => 'Theirs']);
        Profile::create(['id' => $userId, 'name' => 'Ann']);
        Profile::create(['name' => 'Bob']);
    });

    $this->onClient('client_a', $userId, fn () => app(SyncClient::class)->run());

    $client = DB::connection('client_a');
    expect($client->table('notes')->pluck('title')->all())->toBe(['Mine'])
        ->and($client->table('profiles')->pluck('id')->all())->toBe([$userId]);
});

it('ignores columns the phone\'s older schema does not have', function () {
    Schema::connection('server')->table('notes', fn ($table) => $table->string('mood')->nullable());
    $id = $this->onServer(fn () => Note::create(['user_id' => 'user-1', 'title' => 'Newer', 'mood' => 'calm'])->id);

    $this->onClient('client_a', 'user-1', fn () => app(SyncClient::class)->run());

    expect(noteOn('client_a', $id)->title)->toBe('Newer');
});

it('announces each pulled row after its page commits', function () {
    Event::fake([SyncRecordPulled::class]);
    [$kept, $deleted] = $this->onServer(function () {
        $kept = Note::create(['user_id' => 'user-1', 'title' => 'Kept']);
        $deleted = Note::create(['user_id' => 'user-1', 'title' => 'Deleted']);
        $deleted->delete();

        return [$kept->id, $deleted->id];
    });

    $this->onClient('client_a', 'user-1', fn () => app(SyncClient::class)->run());

    Event::assertDispatched(SyncRecordPulled::class, fn (SyncRecordPulled $event) => $event->type === 'notes'
        && $event->model->getKey() === $kept
        && $event->model instanceof Note
        && ! $event->wasDeleted
        && noteOn('client_a', $kept) !== null);
    Event::assertDispatched(SyncRecordPulled::class, fn (SyncRecordPulled $event) => $event->model->getKey() === $deleted
        && $event->wasDeleted);
});

it('skips a run while another holds the lock', function () {
    $lock = Cache::lock('sync:run', 60);
    $lock->get();

    expect($this->onClient('client_a', 'user-1', fn () => app(SyncClient::class)->run()))->toBeNull();

    $lock->release();
});

it('reports the server status when a request is refused', function () {
    $this->onClient('client_a', 'user-1', function () {
        config(['sync.client.token' => null]);

        expect(fn () => app(SyncClient::class)->run())
            ->toThrow(fn (SyncFailed $exception) => expect($exception->status)->toBe(401));
    });
});

it('runs only in the client role', function () {
    $this->onServer(fn () => app(SyncClient::class)->run());
})->throws(LogicException::class, 'client role');
