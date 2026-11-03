<?php

use Illuminate\Support\Facades\DB;
use Lightwalker\Sync\Tests\Fixtures\LibraryItem;
use Lightwalker\Sync\Tests\Fixtures\Note;

it('gives each row its own consecutive number in key order on the server', function () {
    Note::create(['title' => 'Other']);
    collect(range(1, 3))->each(fn () => Note::create(['title' => 'Batch']));

    $updated = Note::query()->where('title', 'Batch')->latest()->updateSynced(['body' => 'Done']);

    $rows = DB::table('notes')->where('title', 'Batch')->orderBy('id')->get();

    expect($updated)->toBe(3)
        ->and($rows->pluck('sync_seq')->all())->toBe([5, 6, 7])
        ->and($rows->pluck('body')->unique()->all())->toBe(['Done'])
        ->and(DB::table('notes')->where('title', 'Other')->value('sync_seq'))->toBe(1)
        ->and($this->currentSequence())->toBe(7);
});

it('fires no per-row model events', function () {
    Note::create(['title' => 'Batch']);

    $fired = 0;
    Note::saved(function () use (&$fired) {
        $fired++;
    });
    Note::updated(function () use (&$fired) {
        $fired++;
    });

    Note::query()->updateSynced(['body' => 'Done']);

    expect($fired)->toBe(0);
});

it('takes no number when nothing matches', function () {
    expect(Note::query()->updateSynced(['body' => 'Done']))->toBe(0)
        ->and($this->currentSequence())->toBe(0);
});

it('marks every row dirty and bumps each revision on the client', function () {
    $this->useClientRole();

    $first = Note::create(['title' => 'Batch']);
    $second = Note::create(['title' => 'Batch']);
    $second->update(['body' => 'Edited']);
    DB::table('notes')->update(['sync_dirty' => false]);

    $updated = Note::query()->updateSynced(['body' => 'Done']);

    expect($updated)->toBe(2)
        ->and($first->fresh())->sync_dirty->toBeTrue()->sync_rev->toBe(2)->body->toBe('Done')
        ->and($second->fresh())->sync_dirty->toBeTrue()->sync_rev->toBe(3)->body->toBe('Done');
});

it('refuses to batch-write a pull-only type on the client', function () {
    $this->useClientRole();

    LibraryItem::query()->updateSynced(['title' => 'Changed']);
})->throws(LogicException::class, 'pull-only');

it('exists only on syncable builders', function () {
    DB::table('notes')->updateSynced(['body' => 'Done']);
})->throws(BadMethodCallException::class);
