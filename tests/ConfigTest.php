<?php

use Illuminate\Support\Facades\DB;
use Lightwalker\Sync\SequenceCounter;
use Lightwalker\Sync\SyncRegistry;
use Lightwalker\Sync\SyncRole;
use Lightwalker\Sync\SyncServiceProvider;
use Lightwalker\Sync\Tests\Fixtures\LibraryItem;
use Lightwalker\Sync\Tests\Fixtures\Note;
use Lightwalker\Sync\Tests\Fixtures\Profile;
use Lightwalker\Sync\Tests\Fixtures\UnregisteredNote;

it('defaults to the server role', function () {
    expect(config('sync.role'))->toBe('server')
        ->and(SyncRole::current())->toBe(SyncRole::Server);
});

it('treats a missing role as the server role', function (?string $role) {
    config(['sync.role' => $role]);

    expect(SyncRole::current())->toBe(SyncRole::Server);
})->with([null, '']);

it('throws on an unknown role at boot', function () {
    config(['sync.role' => 'mobile']);

    (new SyncServiceProvider($this->app))->boot();
})->throws(InvalidArgumentException::class, 'Unknown sync role [mobile]');

it('describes each registered type', function () {
    $registry = app(SyncRegistry::class);

    expect($registry->typeFor(Note::class))->toBe('notes')
        ->and($registry->scopeFor(Note::class))->toBe('user')
        ->and($registry->fieldsFor(Note::class))->toBe(['title', 'body', 'plays'])
        ->and($registry->isPullOnly(Note::class))->toBeFalse()
        ->and($registry->isPullOnly(LibraryItem::class))->toBeTrue()
        ->and($registry->isPullOnly(Profile::class))->toBeTrue()
        ->and($registry->has(UnregisteredNote::class))->toBeFalse();
});

it('rejects a type without a valid scope', function () {
    new SyncRegistry(['notes' => ['model' => Note::class, 'scope' => 'team']]);
})->throws(InvalidArgumentException::class, 'needs a scope');

it('rejects a model registered twice', function () {
    new SyncRegistry([
        'notes' => ['model' => Note::class, 'scope' => 'user'],
        'more_notes' => ['model' => Note::class, 'scope' => 'user'],
    ]);
})->throws(InvalidArgumentException::class, 'registered as both');

it('refuses a syncable model that is not registered', function () {
    new UnregisteredNote;
})->throws(LogicException::class, 'not registered in sync.models');

it('reserves numbers only inside a transaction', function () {
    app(SequenceCounter::class)->reserve(DB::connection());
})->throws(LogicException::class, 'inside the write\'s transaction');

it('reserves a block of numbers and returns the last', function () {
    $last = DB::transaction(fn () => app(SequenceCounter::class)->reserve(DB::connection(), 5));

    expect($last)->toBe(5)
        ->and($this->currentSequence())->toBe(5);
});
