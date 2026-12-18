<?php

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Lightwalker\Sync\Client\SyncClient;
use Lightwalker\Sync\Events\SyncRecordNotApplied;
use Lightwalker\Sync\Sync;
use Lightwalker\Sync\SyncRegistry;
use Lightwalker\Sync\SyncServiceProvider;
use Lightwalker\Sync\Tests\Fixtures\Entry;
use Lightwalker\Sync\Tests\Fixtures\Note;

/*
 * The seeding mark (.ai/specs/seeding-mark-and-off-role.md, part 3): what a phone made or wrote
 * inside `Sync::seeding()` never replaces a server row the phone has not seen. The fixture type
 * `entries` keeps the mark, as a day's entries will; `notes` does not.
 *
 * Where a test asks what the push alone did, it pushes without pulling: a pull after it would
 * bring the server's row anyway, and hide whether the answer carried it.
 */

beforeEach(function () {
    $this->setUpSyncScenario();
    $this->setUpSeedingType();
});

function entryOn(string $connection, string $id): ?object
{
    return storedRow($connection, 'entries', $id);
}

/**
 * Run code on phone A as user-1.
 */
function onPhoneA(Closure $callback): mixed
{
    return test()->onClient('client_a', 'user-1', $callback);
}

function pushFromPhoneA(): void
{
    onPhoneA(fn () => app(SyncClient::class)->push());
}

/**
 * An entry on the server and on phone A alike, the phone having seen it: made on the server,
 * pulled by the phone.
 *
 * @param  array<string, mixed>  $values
 */
function entrySeenByPhoneA(array $values = []): string
{
    $id = (string) Str::uuid();

    test()->onServer(fn () => Entry::create(['id' => $id, 'user_id' => 'user-1', 'title' => 'As it was', ...$values]));
    onPhoneA(fn () => app(SyncClient::class)->run());

    return $id;
}

function changedOnServer(string $id, array $values): void
{
    test()->onServer(fn () => Entry::find($id)->update($values));
}

/**
 * The data of the last push's answer.
 *
 * @return array<string, mixed>
 */
function lastPushAnswer(): array
{
    [, $response] = collect(Http::recorded())->last(fn (array $pair): bool => str_ends_with($pair[0]->url(), '/sync/push'));

    return $response->json('data');
}

// on the phone: the mark

it('marks a row made inside the block, and a write inside it to a row with nothing unsent', function () {
    $made = (string) Str::uuid();
    $clean = (string) Str::uuid();

    onPhoneA(function () use ($made, $clean) {
        Sync::seeding(fn () => Entry::create(['id' => $made, 'title' => 'From the template']));
        Entry::create(['id' => $clean, 'title' => 'Typed']);
        app(SyncClient::class)->push();
    });

    expect(entryOn('client_a', $made)->sync_seeded)->toBe(1)
        ->and(entryOn('client_a', $clean))->sync_seeded->toBe(0)->sync_dirty->toBe(0);

    onPhoneA(fn () => Sync::seeding(fn () => Entry::find($clean)->update(['title' => 'From the new template'])));

    expect(entryOn('client_a', $clean))->sync_seeded->toBe(1)->sync_dirty->toBe(1);
});

it('clears the mark on any write outside the block', function () {
    $edited = (string) Str::uuid();
    $deleted = (string) Str::uuid();

    onPhoneA(function () use ($edited, $deleted) {
        Sync::seeding(function () use ($edited, $deleted) {
            Entry::create(['id' => $edited, 'title' => 'From the template']);
            Entry::create(['id' => $deleted, 'title' => 'From the template']);
        });

        Entry::find($edited)->update(['done' => true]);
        Entry::find($deleted)->delete();
    });

    expect(entryOn('client_a', $edited)->sync_seeded)->toBe(0)
        ->and(entryOn('client_a', $deleted)->sync_seeded)->toBe(0);
});

it('leaves a row already unsent as it is when the block writes it: unmarked stays unmarked, marked stays marked', function () {
    $typed = (string) Str::uuid();
    $seeded = (string) Str::uuid();

    onPhoneA(function () use ($typed, $seeded) {
        Entry::create(['id' => $typed, 'title' => 'Typed']);

        Sync::seeding(function () use ($typed, $seeded) {
            Entry::find($typed)->update(['body' => 'From the template']);

            // made, then written again, as a day is made and then given its planned kind
            Entry::create(['id' => $seeded, 'title' => 'From the template']);
            Entry::find($seeded)->update(['done' => false, 'body' => 'Planned']);
        });
    });

    expect(entryOn('client_a', $typed)->sync_seeded)->toBe(0)
        ->and(entryOn('client_a', $seeded)->sync_seeded)->toBe(1);
});

it('marks a batch update as it marks a model write', function () {
    $clean = (string) Str::uuid();
    $typed = (string) Str::uuid();

    onPhoneA(function () use ($clean, $typed) {
        Entry::create(['id' => $clean, 'title' => 'Typed']);
        app(SyncClient::class)->push();
        Entry::create(['id' => $typed, 'title' => 'Typed']);

        Sync::seeding(fn () => Entry::query()->whereKey([$clean, $typed])->updateSynced(['body' => 'From the template']));
    });

    expect(entryOn('client_a', $clean)->sync_seeded)->toBe(1)
        ->and(entryOn('client_a', $typed)->sync_seeded)->toBe(0);

    onPhoneA(fn () => Entry::query()->whereKey($clean)->updateSynced(['done' => true]));

    expect(entryOn('client_a', $clean)->sync_seeded)->toBe(0);
});

// the push

it('does not let a row seeded offline replace one the website has, and gives the phone the website\'s', function () {
    $id = (string) Str::uuid();

    $this->onServer(fn () => Entry::create(['id' => $id, 'user_id' => 'user-1', 'title' => 'Logged on the website', 'done' => true]));

    onPhoneA(fn () => Sync::seeding(function () use ($id) {
        Entry::create(['id' => $id, 'title' => 'From the template']);
        Entry::find($id)->update(['body' => 'Planned']);
    }));

    pushFromPhoneA();

    expect(entryOn('server', $id))->title->toBe('Logged on the website')->done->toBe(1)->body->toBeNull()
        ->and(entryOn('client_a', $id))
        ->title->toBe('Logged on the website')
        ->done->toBe(1)
        ->body->toBeNull()
        ->sync_dirty->toBe(0)
        ->sync_seeded->toBe(0)
        ->sync_seq->toBe(entryOn('server', $id)->sync_seq);
});

it('takes a person\'s change over the website\'s row, as the last write', function () {
    $id = entrySeenByPhoneA();
    changedOnServer($id, ['title' => 'Changed on the website']);

    onPhoneA(function () use ($id) {
        Sync::seeding(fn () => Entry::find($id)->update(['body' => 'From the template']));
        Entry::find($id)->update(['done' => true]);
    });

    pushFromPhoneA();

    expect(entryOn('server', $id))->title->toBe('As it was')->done->toBe(1)->body->toBe('From the template');
});

it('does not let seeding undo a change made on the website to a row the phone had seen', function () {
    $id = entrySeenByPhoneA();
    changedOnServer($id, ['done' => true]);

    onPhoneA(fn () => Sync::seeding(fn () => Entry::find($id)->update(['title' => 'From the new part\'s template', 'done' => false])));

    pushFromPhoneA();

    expect(entryOn('server', $id))->title->toBe('As it was')->done->toBe(1)
        ->and(entryOn('client_a', $id))->title->toBe('As it was')->done->toBe(1)->sync_dirty->toBe(0);
});

it('takes a marked record when the server\'s row is the one the phone last saw', function () {
    $id = entrySeenByPhoneA();

    onPhoneA(fn () => Sync::seeding(fn () => Entry::find($id)->update(['title' => 'From the new template'])));

    pushFromPhoneA();

    expect(entryOn('server', $id)->title)->toBe('From the new template')
        ->and(lastPushAnswer()['records'][0])->not->toHaveKey('row')
        ->and(entryOn('client_a', $id))->sync_dirty->toBe(0)->sync_seq->toBe(entryOn('server', $id)->sync_seq);
});

it('takes a marked record when the server has no row', function () {
    $id = (string) Str::uuid();

    onPhoneA(fn () => Sync::seeding(fn () => Entry::create(['id' => $id, 'title' => 'From the template'])));

    pushFromPhoneA();

    expect(entryOn('server', $id))->user_id->toBe('user-1')->title->toBe('From the template')
        ->and(entryOn('client_a', $id)->sync_dirty)->toBe(0);
});

it('does not let a marked tombstone delete a newer row on the server', function () {
    $id = entrySeenByPhoneA();
    changedOnServer($id, ['done' => true]);

    onPhoneA(fn () => Sync::seeding(fn () => Entry::find($id)->delete()));

    pushFromPhoneA();

    expect(entryOn('server', $id))->deleted_at->toBeNull()->done->toBe(1)
        ->and(entryOn('client_a', $id))->deleted_at->toBeNull()->done->toBe(1)->sync_dirty->toBe(0);
});

it('does not take the server\'s row onto a phone row that changed during the push, and pushes that change next', function () {
    $id = entrySeenByPhoneA();
    $seen = entryOn('client_a', $id)->sync_seq;
    changedOnServer($id, ['title' => 'Changed on the website']);

    onPhoneA(fn () => Sync::seeding(fn () => Entry::find($id)->update(['title' => 'From the new template'])));

    $this->beforePushReachesServer = function () use ($id) {
        $this->beforePushReachesServer = null;
        Entry::find($id)->update(['body' => 'Typed during the push']);
    };

    pushFromPhoneA();

    expect(lastPushAnswer()['records'][0])->toHaveKey('row')
        ->and(entryOn('client_a', $id))
        ->title->toBe('From the new template')
        ->body->toBe('Typed during the push')
        ->sync_dirty->toBe(1)
        ->sync_seeded->toBe(0)
        ->sync_seq->toBe($seen);

    pushFromPhoneA();

    expect(entryOn('server', $id))->title->toBe('From the new template')->body->toBe('Typed during the push');
});

it('sends the server\'s row in the answer as a pull sends it, and the phone writes it as a pulled row', function () {
    $id = (string) Str::uuid();

    $this->onServer(fn () => Entry::create(['id' => $id, 'user_id' => 'user-1', 'title' => 'Logged on the website', 'reviewed_by' => 'Aaron']));

    onPhoneA(fn () => Sync::seeding(fn () => Entry::create(['id' => $id, 'title' => 'From the template'])));

    pushFromPhoneA();

    $row = lastPushAnswer()['records'][0]['row'];

    expect($row)->toHaveKey('reviewed_by', 'Aaron')
        ->not->toHaveKeys(['sync_dirty', 'sync_rev', 'sync_seeded']);

    $this->onClient('client_b', 'user-1', fn () => app(SyncClient::class)->pull());

    $phoneOnly = ['sync_rev'];

    expect(array_diff_key((array) entryOn('client_a', $id), array_flip($phoneOnly)))
        ->toBe(array_diff_key((array) entryOn('client_b', $id), array_flip($phoneOnly)));
});

it('answers a marked record whose id is another user\'s row as not found, and sends none of that row', function () {
    $id = (string) Str::uuid();

    $this->onServer(fn () => Entry::create(['id' => $id, 'user_id' => 'user-2', 'title' => 'Someone else\'s entry']));

    onPhoneA(fn () => Sync::seeding(fn () => Entry::create(['id' => $id, 'title' => 'From the template'])));

    pushFromPhoneA();

    [, $response] = collect(Http::recorded())->last(fn (array $pair): bool => str_ends_with($pair[0]->url(), '/sync/push'));

    expect(lastPushAnswer())->toMatchArray(['records' => [], 'rejected' => [['id' => $id, 'reason' => 'not_found']]])
        ->and($response->body())->not->toContain('Someone else')
        ->and(entryOn('server', $id))->user_id->toBe('user-2')->title->toBe('Someone else\'s entry')
        ->and(entryOn('client_a', $id))->title->toBe('From the template')->sync_dirty->toBe(1);
});

it('ends the same weigh-in logged on two phones as the last to arrive', function () {
    $id = (string) Str::uuid();

    onPhoneA(fn () => Entry::create(['id' => $id, 'title' => 'Weight', 'body' => '81.2']));
    $this->onClient('client_b', 'user-1', fn () => Entry::create(['id' => $id, 'title' => 'Weight', 'body' => '81.4']));

    pushFromPhoneA();
    $this->onClient('client_b', 'user-1', fn () => app(SyncClient::class)->push());

    expect(entryOn('server', $id)->body)->toBe('81.4');
});

// a type without the mark, and a client that predates it

it('pushes a type that has not opted in exactly as before, inside the block or not', function () {
    $id = strtolower((string) Str::ulid());
    $pushed = [];

    $this->onServer(fn () => Note::create(['id' => $id, 'user_id' => 'user-1', 'title' => 'Changed on the website']));

    $this->beforePushReachesServer = function ($request) use (&$pushed) {
        $pushed[] = $request->data();
    };

    onPhoneA(function () use ($id) {
        Sync::seeding(fn () => Note::create(['id' => $id, 'title' => 'Seeded']));
        app(SyncClient::class)->push();
    });

    $notes = collect($pushed)->firstWhere('type', 'notes');

    expect(array_keys($notes['records'][0]))->toBe(['title', 'body', 'plays', 'id', 'deleted'])
        ->and(storedRow('server', 'notes', $id)->title)->toBe('Seeded');
});

it('treats a record from a client that sends no mark as unmarked', function () {
    $id = entrySeenByPhoneA();
    changedOnServer($id, ['title' => 'Changed on the website']);

    $response = $this->onServer(function () use ($id) {
        Auth::forgetGuards();

        return $this->withToken('user-1')->postJson('/api/sync/push', [
            'type' => 'entries',
            'records' => [['id' => $id, 'title' => 'From an older app', 'done' => false, 'body' => null, 'deleted' => false]],
        ]);
    });

    expect($response->json('data.records.0'))->not->toHaveKey('row')
        ->and(entryOn('server', $id)->title)->toBe('From an older app');
});

it('refuses the mark on a type the client only pulls', function (array $definition) {
    new SyncRegistry(['entries' => ['model' => Entry::class, 'scope' => 'user', 'seeding' => true, ...$definition]]);
})->with([
    'global' => [['scope' => 'global']],
    'no fields' => [['fields' => []]],
])->throws(InvalidArgumentException::class, 'marks seeding but is pull-only');

// an instance loaded before the row changed under it (Fable's review of 294e45e, fault 2)

it('clears the mark when a person saves through an instance loaded before seeding marked the row', function () {
    $id = entrySeenByPhoneA();

    onPhoneA(function () use ($id) {
        $loadedEarlier = Entry::find($id);

        Sync::seeding(fn () => Entry::find($id)->update(['body' => 'From the template']));

        $loadedEarlier->update(['done' => true]);
    });

    expect(entryOn('client_a', $id))->sync_seeded->toBe(0)->sync_dirty->toBe(1);
});

it('marks the row unsent when seeding writes through an instance loaded before a returned row landed', function () {
    $id = (string) Str::uuid();

    $this->onServer(fn () => Entry::create(['id' => $id, 'user_id' => 'user-1', 'title' => 'Logged on the website']));

    $loadedEarlier = onPhoneA(function () use ($id) {
        Sync::seeding(fn () => Entry::create(['id' => $id, 'title' => 'From the template']));

        return Entry::find($id);
    });

    pushFromPhoneA();

    expect(entryOn('client_a', $id))->sync_dirty->toBe(0)->sync_seeded->toBe(0);

    onPhoneA(fn () => Sync::seeding(fn () => $loadedEarlier->update(['body' => 'Planned'])));

    expect(entryOn('client_a', $id))->body->toBe('Planned')->sync_dirty->toBe(1)->sync_seeded->toBe(1);
});

it('marks the row unsent when a person saves through an instance loaded before an acknowledgement landed', function () {
    $id = (string) Str::uuid();

    $loadedEarlier = onPhoneA(function () use ($id) {
        Entry::create(['id' => $id, 'title' => 'Typed']);

        return Entry::find($id);
    });

    pushFromPhoneA();

    expect(entryOn('client_a', $id)->sync_dirty)->toBe(0);

    onPhoneA(fn () => $loadedEarlier->update(['done' => true]));

    expect(entryOn('client_a', $id))->done->toBe(1)->sync_dirty->toBe(1);

    pushFromPhoneA();

    expect(entryOn('server', $id)->done)->toBe(1);
});

// a returned row the phone's database refuses (Fable's review of 294e45e, fault 1)

it('skips a returned row the phone refuses, keeps the other acknowledgements, goes on to the pull, and offers it again', function () {
    Event::fake([SyncRecordNotApplied::class]);

    // a real unique index, on the phone's table only
    DB::connection('client_a')->getSchemaBuilder()->table('entries', fn (Blueprint $table) => $table->unique('body'));

    $returned = (string) Str::uuid();
    $holder = (string) Str::uuid();
    $fromWebsite = (string) Str::uuid();

    $this->onServer(function () use ($returned, $fromWebsite) {
        Entry::create(['id' => $returned, 'user_id' => 'user-1', 'title' => 'Logged on the website', 'body' => 'Planned']);
        Entry::create(['id' => $fromWebsite, 'user_id' => 'user-1', 'title' => 'Made on the website']);
    });

    // the phone already holds "Planned" under another id, then seeds the website's row
    onPhoneA(function () use ($returned, $holder) {
        Entry::create(['id' => $holder, 'title' => 'Typed', 'body' => 'Planned']);
        Sync::seeding(fn () => Entry::create(['id' => $returned, 'title' => 'From the template']));
    });

    $report = onPhoneA(fn () => app(SyncClient::class)->run());

    expect($report)->not->toBeNull()
        ->and(lastPushAnswer()['records'])->toHaveCount(2)
        ->and(entryOn('client_a', $holder))->sync_dirty->toBe(0)->sync_seq->toBe(entryOn('server', $holder)->sync_seq)
        ->and(entryOn('client_a', $returned))
        ->title->toBe('From the template')
        ->body->toBeNull()
        ->sync_dirty->toBe(1)
        ->sync_seeded->toBe(1)
        ->sync_seq->toBeNull()
        ->and(entryOn('client_a', $fromWebsite))->not->toBeNull()
        ->and(DB::connection('client_a')->transactionLevel())->toBe(0);
    Event::assertDispatchedTimes(SyncRecordNotApplied::class, 1);
    Event::assertDispatched(SyncRecordNotApplied::class, fn (SyncRecordNotApplied $event) => $event->type === 'entries'
        && $event->id === $returned
        && $event->returned
        && $event->exception instanceof QueryException);

    onPhoneA(fn () => app(SyncClient::class)->run());
    onPhoneA(fn () => app(SyncClient::class)->run());

    expect(entryOn('client_a', $returned)->sync_dirty)->toBe(1);
    Event::assertDispatchedTimes(SyncRecordNotApplied::class, 3);
});

it('fails the run when a returned row meets a full disk, leaves the phone able to commit, and takes the row on the next run', function () {
    $file = tempnam(sys_get_temp_dir(), 'sync-full-disk-');
    config(['database.connections.phone_on_disk' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => true]]);

    try {
        foreach ([
            SyncServiceProvider::clientMigrationsPath(),
            __DIR__.'/Fixtures/migrations',
            __DIR__.'/Fixtures/seeding-migrations/both',
            __DIR__.'/Fixtures/seeding-migrations/client',
        ] as $path) {
            $this->migratePath('phone_on_disk', $path);
        }

        $id = (string) Str::uuid();
        $this->onServer(fn () => Entry::create(['id' => $id, 'user_id' => 'user-1', 'title' => 'Logged on the website', 'body' => str_repeat('A day long enough to fill the disk. ', 2000)]));
        $this->onClient('phone_on_disk', 'user-1', fn () => Sync::seeding(fn () => Entry::create(['id' => $id, 'title' => 'From the template'])));

        $phone = DB::connection('phone_on_disk');
        $phone->statement('PRAGMA max_page_count = '.((int) $phone->selectOne('PRAGMA page_count')->page_count + 3));

        expect(fn () => $this->onClient('phone_on_disk', 'user-1', fn () => app(SyncClient::class)->run()))->toThrow(Throwable::class);

        expect($phone->transactionLevel())->toBe(0)
            ->and(storedRow('phone_on_disk', 'entries', $id))->title->toBe('From the template')->sync_dirty->toBe(1);

        $phone->statement('PRAGMA max_page_count = 1073741823');

        $this->onClient('phone_on_disk', 'user-1', fn () => app(SyncClient::class)->run());

        expect(storedRow('phone_on_disk', 'entries', $id))->title->toBe('Logged on the website')->sync_dirty->toBe(0)->sync_seeded->toBe(0);
    } finally {
        DB::purge('phone_on_disk');
        @unlink($file);
    }
});
