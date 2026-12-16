<?php

use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Lightwalker\Sync\Client\SyncClient;
use Lightwalker\Sync\Events\SyncRecordNotApplied;
use Lightwalker\Sync\Events\SyncRecordRejected;
use Lightwalker\Sync\Exceptions\SyncFailed;
use Lightwalker\Sync\Server\SyncServer;
use Lightwalker\Sync\SyncRole;
use Lightwalker\Sync\SyncServiceProvider;
use Lightwalker\Sync\Tests\Fixtures\Note;
use Lightwalker\Sync\Tests\Fixtures\Notebook;
use Lightwalker\Sync\Tests\Fixtures\Page;

/*
 * A pushed record the server refuses, and a pushed or pulled record a database refuses: each is
 * turned away on its own, and the rest of the sync goes on (.ai/specs/refusals-and-child-tables.md).
 *
 * Over both key kinds, as the scenarios are.
 */

beforeEach(function () {
    $key = $this->providedData()[0];

    config(['sync.models.notes.key' => $key, 'sync.models.library.key' => $key]);

    $this->setUpSyncScenario();
    $this->setUpChildTypes($key);
})->with(['ulid', 'uuid']);

/**
 * What a database says when two writers wait on each other's locks.
 */
const DEADLOCK_MESSAGE = 'Deadlock found when trying to get lock; try restarting transaction';

/**
 * The server's change counter: a refused record must not take a number.
 */
function serverSequence(): int
{
    return (int) DB::connection('server')->table('sync_sequence')->value('seq');
}

/**
 * Another user's notebook on the server, and the user's own page in their own notebook, pushed
 * from the phone and taken. Returns [their notebook's id, the page's id].
 *
 * @return array{string, string}
 */
function ownPageAndTheirNotebook(): array
{
    $theirs = test()->onServer(fn () => Notebook::create(['user_id' => 'user-2', 'title' => 'Theirs'])->id);

    $id = test()->onClient('client_a', 'user-1', function () {
        $page = Notebook::create(['title' => 'Mine'])->pages()->create(['position' => 1, 'body' => 'Mine']);
        app(SyncClient::class)->push();

        return $page->id;
    });

    return [$theirs, $id];
}

it('refuses a page pushed into another user\'s notebook', function () {
    Event::fake([SyncRecordRejected::class]);
    $theirs = $this->onServer(fn () => Notebook::create(['user_id' => 'user-2', 'title' => 'Theirs'])->id);

    $id = $this->onClient('client_a', 'user-1', function () use ($theirs) {
        $id = Page::create(['notebook_id' => $theirs, 'position' => 1, 'body' => 'Slipped in'])->id;
        app(SyncClient::class)->push();

        return $id;
    });

    expect(storedRow('server', 'pages', $id))->toBeNull()
        ->and(storedRow('client_a', 'pages', $id)->sync_dirty)->toBe(1);
    Event::assertDispatched(SyncRecordRejected::class, fn (SyncRecordRejected $event) => $event->id === $id
        && $event->type === 'pages'
        && $event->reason === SyncServer::REJECTED_REFUSED);
});

it('refuses a page whose notebook does not exist with the same reason, so a push cannot tell them apart', function () {
    Event::fake([SyncRecordRejected::class]);

    $id = $this->onClient('client_a', 'user-1', function () {
        $id = Page::create(['notebook_id' => (string) (new Notebook)->newUniqueId(), 'position' => 1])->id;
        app(SyncClient::class)->push();

        return $id;
    });

    expect(storedRow('server', 'pages', $id))->toBeNull();
    Event::assertDispatched(SyncRecordRejected::class, fn (SyncRecordRejected $event) => $event->id === $id
        && $event->reason === SyncServer::REJECTED_REFUSED);
});

it('refuses moving the user\'s own page onto another user\'s notebook, and leaves the page as it was', function () {
    Event::fake([SyncRecordRejected::class]);
    [$theirs, $id] = ownPageAndTheirNotebook();
    $before = storedRow('server', 'pages', $id);
    $sequence = serverSequence();
    $this->travel(1)->minutes();

    $this->onClient('client_a', 'user-1', function () use ($id, $theirs) {
        Page::find($id)->update(['notebook_id' => $theirs, 'body' => 'Moved']);
        app(SyncClient::class)->push();
    });

    expect(storedRow('server', 'pages', $id))->toEqual($before)
        ->and(serverSequence())->toBe($sequence);
    Event::assertDispatched(SyncRecordRejected::class, fn (SyncRecordRejected $event) => $event->id === $id
        && $event->reason === SyncServer::REJECTED_REFUSED);
});

it('refuses a tombstone for the user\'s own page moved onto another user\'s notebook, and leaves the page as it was', function () {
    Event::fake([SyncRecordRejected::class]);
    [$theirs, $id] = ownPageAndTheirNotebook();
    $before = storedRow('server', 'pages', $id);
    $sequence = serverSequence();
    $this->travel(1)->minutes();

    $this->onClient('client_a', 'user-1', function () use ($id, $theirs) {
        $page = Page::find($id);
        $page->update(['notebook_id' => $theirs]);
        $page->delete();
        app(SyncClient::class)->push();
    });

    expect(storedRow('server', 'pages', $id))->toEqual($before)
        ->and($before->deleted_at)->toBeNull()
        ->and(serverSequence())->toBe($sequence);
    Event::assertDispatched(SyncRecordRejected::class, fn (SyncRecordRejected $event) => $event->id === $id
        && $event->reason === SyncServer::REJECTED_REFUSED);
});

it('refuses restoring the user\'s own page into another user\'s notebook, and leaves the tombstone as it was', function () {
    Event::fake([SyncRecordRejected::class]);
    [$theirs, $id] = ownPageAndTheirNotebook();

    $this->onClient('client_a', 'user-1', function () use ($id) {
        Page::find($id)->delete();
        app(SyncClient::class)->push();
    });
    $before = storedRow('server', 'pages', $id);
    $sequence = serverSequence();
    $this->travel(1)->minutes();

    $this->onClient('client_a', 'user-1', function () use ($id, $theirs) {
        $page = Page::withTrashed()->find($id);
        $page->notebook_id = $theirs;
        $page->restore();
        app(SyncClient::class)->push();
    });

    expect(storedRow('server', 'pages', $id))->toEqual($before)
        ->and($before->deleted_at)->not->toBeNull()
        ->and(serverSequence())->toBe($sequence);
    Event::assertDispatched(SyncRecordRejected::class, fn (SyncRecordRejected $event) => $event->id === $id
        && $event->reason === SyncServer::REJECTED_REFUSED);
});

it('refuses a new page that arrives already deleted in another user\'s notebook, and writes nothing', function () {
    Event::fake([SyncRecordRejected::class]);
    $theirs = $this->onServer(fn () => Notebook::create(['user_id' => 'user-2', 'title' => 'Theirs'])->id);
    $sequence = serverSequence();

    $id = $this->onClient('client_a', 'user-1', function () use ($theirs) {
        $page = Page::create(['notebook_id' => $theirs, 'position' => 1]);
        $page->delete();
        app(SyncClient::class)->push();

        return $page->id;
    });

    expect(storedRow('server', 'pages', $id))->toBeNull()
        ->and(serverSequence())->toBe($sequence);
    Event::assertDispatched(SyncRecordRejected::class, fn (SyncRecordRejected $event) => $event->id === $id
        && $event->reason === SyncServer::REJECTED_REFUSED);
});

it('takes a page into the user\'s own notebook when both are new in the same run', function () {
    [$notebook, $page] = $this->onClient('client_a', 'user-1', function () {
        $notebook = Notebook::create(['title' => 'Mine']);
        $page = $notebook->pages()->create(['position' => 1, 'body' => 'First page']);

        app(SyncClient::class)->run();

        return [$notebook->id, $page->id];
    });

    expect(storedRow('server', 'notebooks', $notebook)->user_id)->toBe('user-1')
        ->and(storedRow('server', 'pages', $page))
        ->user_id->toBe('user-1')
        ->notebook_id->toBe($notebook)
        ->and(storedRow('client_a', 'pages', $page)->sync_dirty)->toBe(0);
});

it('rejects a record the server\'s database refuses, takes the others, and goes on to pull', function () {
    Exceptions::fake();
    Event::fake([SyncRecordRejected::class]);

    $notebook = $this->onServer(fn () => Notebook::create(['user_id' => 'user-1', 'title' => 'Before'])->id);
    $this->onClient('client_a', 'user-1', fn () => app(SyncClient::class)->run());

    // A page the phone cannot see already holds place 2 on the server.
    $this->onServer(function () use ($notebook) {
        Page::create(['user_id' => 'user-2', 'notebook_id' => $notebook, 'position' => 2]);
        Notebook::find($notebook)->update(['title' => 'After']);
    });

    [$report, $ids] = $this->onClient('client_a', 'user-1', function () use ($notebook) {
        $ids = collect([1, 2, 3])->mapWithKeys(fn (int $position) => [
            $position => Page::create(['notebook_id' => $notebook, 'position' => $position])->id,
        ]);

        return [app(SyncClient::class)->run(), $ids];
    });

    expect($report->pushed)->toBe(2)
        ->and(storedRow('server', 'pages', $ids[1]))->not->toBeNull()
        ->and(storedRow('server', 'pages', $ids[3]))->not->toBeNull()
        ->and(storedRow('server', 'pages', $ids[2]))->toBeNull()
        ->and(storedRow('client_a', 'pages', $ids[1])->sync_dirty)->toBe(0)
        ->and(storedRow('client_a', 'pages', $ids[2])->sync_dirty)->toBe(1)
        ->and(storedRow('client_a', 'notebooks', $notebook)->title)->toBe('After');
    Event::assertDispatched(SyncRecordRejected::class, fn (SyncRecordRejected $event) => $event->id === $ids[2]
        && $event->reason === SyncServer::REJECTED_INVALID);
    Exceptions::assertReported(UniqueConstraintViolationException::class);
});

it('answers a refused write with its reason and none of the database\'s message', function () {
    Exceptions::fake();

    $notebook = $this->onServer(function () {
        $notebook = Notebook::create(['user_id' => 'user-1', 'title' => 'Mine']);
        Page::create(['user_id' => 'user-2', 'notebook_id' => $notebook->id, 'position' => 1]);

        return $notebook->id;
    });
    $id = (string) (new Page)->newUniqueId();

    $response = $this->onServer(function () use ($notebook, $id) {
        Auth::forgetGuards();

        return $this->postJson('/api/sync/push', [
            'type' => 'pages',
            'records' => [['id' => $id, 'notebook_id' => $notebook, 'position' => 1]],
        ], ['Authorization' => 'Bearer user-1']);
    });

    $response->assertOk()->assertExactJson(['data' => [
        'type' => 'pages',
        'records' => [],
        'rejected' => [['id' => $id, 'reason' => SyncServer::REJECTED_INVALID]],
    ]]);
});

it('rejects a record whose write deadlocks, and takes the others', function () {
    Exceptions::fake();
    Event::fake([SyncRecordRejected::class]);

    // Model events reach every connection; only the server's write deadlocks. The row write runs
    // inside the record's own transaction, so Laravel raises it as a DeadlockException.
    $this->onServer(fn () => Note::creating(function (Note $note): void {
        if (SyncRole::current()->isServer() && $note->title === 'Deadlocks') {
            throw new PDOException(DEADLOCK_MESSAGE);
        }
    }));

    [$pushed, $ids] = $this->onClient('client_a', 'user-1', function () {
        $ids = collect(['First', 'Deadlocks', 'Third'])->mapWithKeys(fn (string $title) => [$title => Note::create(['title' => $title])->id]);

        return [app(SyncClient::class)->push(), $ids];
    });

    expect($pushed)->toBe(2)
        ->and(storedRow('server', 'notes', $ids['First']))->not->toBeNull()
        ->and(storedRow('server', 'notes', $ids['Third']))->not->toBeNull()
        ->and(storedRow('server', 'notes', $ids['Deadlocks']))->toBeNull()
        ->and(storedRow('client_a', 'notes', $ids['Deadlocks'])->sync_dirty)->toBe(1);
    Event::assertDispatched(SyncRecordRejected::class, fn (SyncRecordRejected $event) => $event->id === $ids['Deadlocks']
        && $event->reason === SyncServer::REJECTED_INVALID);
    Exceptions::assertReported(DeadlockException::class);
});

it('still fails the whole push when the server\'s own code throws, and changes nothing on the phone', function () {
    $this->onServer(fn () => Note::creating(function (): void {
        if (SyncRole::current()->isServer()) {
            throw new RuntimeException('A fault in the host\'s code');
        }
    }));

    $id = $this->onClient('client_a', 'user-1', fn () => Note::create(['title' => 'Waiting'])->id);

    expect(fn () => $this->onClient('client_a', 'user-1', fn () => app(SyncClient::class)->push()))
        ->toThrow(fn (SyncFailed $failure) => expect($failure->status)->toBe(500));

    expect(storedRow('server', 'notes', $id))->toBeNull()
        ->and(storedRow('client_a', 'notes', $id))
        ->sync_dirty->toBe(1)
        ->sync_seq->toBeNull();
});

it('skips a pulled row the phone\'s database refuses, writes the rest, and does not fetch it again', function () {
    Event::fake([SyncRecordNotApplied::class]);

    [$notebook, $pages] = $this->onServer(function () {
        $notebook = Notebook::create(['user_id' => 'user-1', 'title' => 'Mine']);

        return [$notebook->id, collect([1, 2, 3])->mapWithKeys(fn (int $position) => [
            $position => Page::create(['user_id' => 'user-1', 'notebook_id' => $notebook->id, 'position' => $position])->id,
        ])];
    });

    // A clean row on the phone already holds place 2 under another id.
    DB::connection('client_a')->table('pages')->insert([
        'id' => (string) (new Page)->newUniqueId(),
        'notebook_id' => $notebook,
        'position' => 2,
    ]);

    $first = $this->onClient('client_a', 'user-1', fn () => app(SyncClient::class)->run());
    $second = $this->onClient('client_a', 'user-1', fn () => app(SyncClient::class)->run());

    expect($first)
        ->pulled->toBe(3)
        ->notApplied->toBe(1)
        ->and($second)
        ->pulled->toBe(0)
        ->notApplied->toBe(0)
        ->and(storedRow('client_a', 'pages', $pages[1]))->not->toBeNull()
        ->and(storedRow('client_a', 'pages', $pages[3]))->not->toBeNull()
        ->and(storedRow('client_a', 'pages', $pages[2]))->toBeNull()
        ->and((int) DB::connection('client_a')->table('sync_cursors')->where('type', 'pages')->value('cursor'))
        ->toBe((int) storedRow('server', 'pages', $pages[3])->sync_seq);
    Event::assertDispatchedTimes(SyncRecordNotApplied::class, 1);
    Event::assertDispatched(SyncRecordNotApplied::class, fn (SyncRecordNotApplied $event) => $event->id === $pages[2]
        && $event->type === 'pages'
        && $event->exception instanceof QueryException);
});

/**
 * The user's notebook and three pages in it, made on the server.
 *
 * @return array<int, string> the pages' ids by position
 */
function threePagesOnTheServer(string $body = ''): array
{
    return test()->onServer(function () use ($body) {
        $notebook = Notebook::create(['user_id' => 'user-1', 'title' => 'Mine']);

        return collect([1, 2, 3])->mapWithKeys(fn (int $position) => [
            $position => Page::create(['user_id' => 'user-1', 'notebook_id' => $notebook->id, 'position' => $position, 'body' => $body])->id,
        ])->all();
    });
}

it('fails the whole pulled page on a database error that is not an integrity constraint, and takes it all on the next run', function () {
    Event::fake([SyncRecordNotApplied::class]);
    threePagesOnTheServer();
    $phone = DB::connection('client_a');
    $phone->statement("CREATE TRIGGER fault BEFORE INSERT ON pages WHEN NEW.position = 2 BEGIN SELECT json_extract('not json', '$'); END");

    expect(fn () => $this->onClient('client_a', 'user-1', fn () => app(SyncClient::class)->run()))
        ->toThrow(QueryException::class);

    expect($phone->table('pages')->count())->toBe(0)
        ->and($phone->table('sync_cursors')->where('type', 'pages')->value('cursor'))->toBeNull()
        ->and($phone->transactionLevel())->toBe(0);
    Event::assertNotDispatched(SyncRecordNotApplied::class);

    $phone->statement('DROP TRIGGER fault');
    $report = $this->onClient('client_a', 'user-1', fn () => app(SyncClient::class)->run());

    expect($phone->table('pages')->count())->toBe(3)
        ->and($report->notApplied)->toBe(0);
});

it('leaves the phone able to commit after a full disk fails a pulled page', function () {
    $file = tempnam(sys_get_temp_dir(), 'sync-full-disk-');
    $connection = ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => true];
    config(['database.connections.phone_on_disk' => $connection, 'database.connections.phone_on_disk_reader' => $connection]);

    try {
        foreach ([SyncServiceProvider::clientMigrationsPath(), __DIR__.'/Fixtures/migrations', __DIR__.'/Fixtures/child-migrations/both'] as $path) {
            $this->migratePath('phone_on_disk', $path);
        }

        threePagesOnTheServer(str_repeat('A page long enough to fill the disk. ', 2000));
        $phone = DB::connection('phone_on_disk');
        $phone->statement('PRAGMA max_page_count = '.((int) $phone->selectOne('PRAGMA page_count')->page_count + 3));

        expect(fn () => $this->onClient('phone_on_disk', 'user-1', fn () => app(SyncClient::class)->run()))
            ->toThrow(PDOException::class);

        expect($phone->transactionLevel())->toBe(0);

        $phone->statement('PRAGMA max_page_count = 1073741823');
        $phone->transaction(fn () => $phone->table('notebooks')->insert(['id' => 'written-afterwards', 'title' => 'Afterwards']));

        expect(DB::connection('phone_on_disk_reader')->table('notebooks')->where('id', 'written-afterwards')->exists())->toBeTrue();
    } finally {
        DB::purge('phone_on_disk');
        DB::purge('phone_on_disk_reader');
        @unlink($file);
    }
});
