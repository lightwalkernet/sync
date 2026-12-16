<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Lightwalker\Sync\Client\SyncClient;
use Lightwalker\Sync\Tests\Fixtures\Notebook;
use Lightwalker\Sync\Tests\Fixtures\Page;

/*
 * A child table that reaches its owner through a parent: `pages` has a `user_id` on the server
 * only, and none on the phones (.ai/specs/refusals-and-child-tables.md, part 4).
 *
 * Over both key kinds, as the scenarios are.
 */

beforeEach(function () {
    $key = $this->providedData()[0];

    config(['sync.models.notes.key' => $key, 'sync.models.library.key' => $key]);

    $this->setUpSyncScenario();
    $this->setUpChildTypes($key);
})->with(['ulid', 'uuid']);

it('gives a page made on a phone the token\'s user on the server, with no owner column on the phone', function () {
    $id = $this->onClient('client_a', 'user-1', function () {
        $page = Notebook::create(['title' => 'Mine'])->pages()->create(['position' => 1, 'body' => 'Offline']);
        app(SyncClient::class)->run();

        return $page->id;
    });

    expect(Schema::connection('client_a')->hasColumn('pages', 'user_id'))->toBeFalse()
        ->and(storedRow('server', 'pages', $id))
        ->user_id->toBe('user-1')
        ->body->toBe('Offline')
        ->and(storedRow('client_a', 'pages', $id))
        ->sync_dirty->toBe(0)
        ->sync_seq->toBe(storedRow('server', 'pages', $id)->sync_seq);
});

it('pulls a page made on the server to its owner\'s phone and not to another user\'s', function () {
    $id = $this->onServer(function () {
        $notebook = Notebook::create(['user_id' => 'user-1', 'title' => 'Mine']);

        return Page::create(['user_id' => 'user-1', 'notebook_id' => $notebook->id, 'position' => 1, 'body' => 'From the web'])->id;
    });

    $this->onClient('client_a', 'user-1', fn () => app(SyncClient::class)->run());
    $this->onClient('client_b', 'user-2', fn () => app(SyncClient::class)->run());

    expect(storedRow('client_a', 'pages', $id)->body)->toBe('From the web')
        ->and(storedRow('client_b', 'pages', $id))->toBeNull();
});

it('carries an edit on the server to both of the owner\'s phones, and a delete on one phone to the other', function () {
    [$notebook, $id] = $this->onServer(function () {
        $notebook = Notebook::create(['user_id' => 'user-1', 'title' => 'Mine']);

        return [$notebook->id, Page::create(['user_id' => 'user-1', 'notebook_id' => $notebook->id, 'position' => 1, 'body' => 'First'])->id];
    });

    foreach (['client_a', 'client_b'] as $phone) {
        $this->onClient($phone, 'user-1', fn () => app(SyncClient::class)->run());
    }

    $this->onServer(fn () => Page::find($id)->update(['body' => 'Edited on the web']));

    foreach (['client_a', 'client_b'] as $phone) {
        $this->onClient($phone, 'user-1', fn () => app(SyncClient::class)->run());
    }

    expect(storedRow('client_a', 'pages', $id)->body)->toBe('Edited on the web')
        ->and(storedRow('client_b', 'pages', $id)->body)->toBe('Edited on the web');

    $this->onClient('client_a', 'user-1', function () use ($id) {
        Page::find($id)->delete();
        app(SyncClient::class)->run();
    });
    $this->onClient('client_b', 'user-1', fn () => app(SyncClient::class)->run());

    expect(storedRow('server', 'pages', $id))
        ->deleted_at->not->toBeNull()
        ->user_id->toBe('user-1')
        ->and(storedRow('client_b', 'pages', $id)->deleted_at)->not->toBeNull()
        ->and(storedRow('client_b', 'pages', $id)->notebook_id)->toBe($notebook);
});

it('ignores a user_id pushed on a page', function () {
    $notebook = $this->onServer(fn () => Notebook::create(['user_id' => 'user-1', 'title' => 'Mine'])->id);
    $id = (string) (new Page)->newUniqueId();

    $this->onServer(function () use ($notebook, $id) {
        Auth::forgetGuards();

        $this->postJson('/api/sync/push', [
            'type' => 'pages',
            'records' => [['id' => $id, 'notebook_id' => $notebook, 'position' => 1, 'user_id' => 'user-2']],
        ], ['Authorization' => 'Bearer user-1'])->assertOk();
    });

    expect(storedRow('server', 'pages', $id)->user_id)->toBe('user-1');
});
