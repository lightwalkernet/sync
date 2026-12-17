<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Lightwalker\Sync\Client\SyncClient;
use Lightwalker\Sync\Sync;
use Lightwalker\Sync\SyncRegistry;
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
