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
    $theirs = $this->onServer(fn () => Notebook::create(['user_id' => 'user-2', 'title' => 'Theirs'])->id);

    $id = $this->onClient('client_a', 'user-1', function () {
        $page = Notebook::create(['title' => 'Mine'])->pages()->create(['position' => 1, 'body' => 'Mine']);
        app(SyncClient::class)->push();

        return $page->id;
    });
    $mine = storedRow('server', 'pages', $id)->notebook_id;

    $this->onClient('client_a', 'user-1', function () use ($id, $theirs) {
        Page::find($id)->update(['notebook_id' => $theirs, 'body' => 'Moved']);
        app(SyncClient::class)->push();
    });

    expect(storedRow('server', 'pages', $id))
        ->notebook_id->toBe($mine)
        ->body->toBe('Mine');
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
