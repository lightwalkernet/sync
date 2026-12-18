<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Lightwalker\Sync\Tests\Fixtures\LibraryItem;
use Lightwalker\Sync\Tests\Fixtures\Note;
use Lightwalker\Sync\Tests\Fixtures\Profile;

beforeEach(function () {
    $this->useClientRole();
});

it('marks saves and soft deletes dirty and bumps the revision', function () {
    $note = Note::create(['title' => 'First']);
    $created = $note->sync_rev;

    $note->update(['title' => 'Second']);
    $updated = $note->sync_rev;

    $note->delete();
    $deleted = $note->sync_rev;

    $note->restore();

    $stored = DB::table('notes')->where('id', $note->id)->first();

    expect([$created, $updated, $deleted, $note->sync_rev])->toBe([1, 2, 3, 4])
        ->and($stored->sync_rev)->toBe(4)
        ->and($stored->sync_dirty)->toBe(1)
        ->and($note->sync_dirty)->toBeTrue()
        ->and($note->isDirty())->toBeFalse();
});

it('marks a soft delete dirty in the same update', function () {
    $note = Note::create(['title' => 'First']);
    DB::table('notes')->where('id', $note->id)->update(['sync_dirty' => false]);

    $note->refresh()->delete();

    expect(DB::table('notes')->where('id', $note->id)->first())
        ->deleted_at->not->toBeNull()
        ->sync_dirty->toBe(1)
        ->sync_rev->toBe(2);
});

it('increments the revision in the database, so a stale instance cannot reuse one', function () {
    $note = Note::create(['title' => 'First']);
    $stale = Note::find($note->id);

    $note->update(['title' => 'Second']);
    $stale->update(['body' => 'Stale']);

    expect($stale->sync_rev)->toBe(3)
        ->and(Note::find($note->id)->sync_rev)->toBe(3);
});

it('leaves sync_seq and the counter alone', function () {
    $note = Note::create(['title' => 'First']);
    DB::table('notes')->where('id', $note->id)->update(['sync_seq' => 42]);

    $note->refresh()->update(['title' => 'Second']);
    $note->delete();

    expect($note->fresh()->sync_seq)->toBe(42)
        ->and($this->currentSequence())->toBe(0);
});

it('never marks pull-only types dirty', function (string $model, array $attributes) {
    $record = $model::create($attributes);
    $record->update($attributes);
    $record->delete();

    expect(DB::table($record->getTable())->where('id', $record->id)->first())
        ->sync_dirty->toBe(0)
        ->sync_rev->toBe(0);
})->with([
    'global scope' => [LibraryItem::class, ['title' => 'Universal']],
    'no fields' => [Profile::class, ['name' => 'Sam']],
]);

it('writes nothing for a save with nothing changed, through an instance loaded before an acknowledgement too', function () {
    $note = Note::create(['title' => 'First']);
    $loadedEarlier = Note::find($note->id);
    DB::table('notes')->where('id', $note->id)->update(['sync_dirty' => false]);

    $updates = 0;
    DB::listen(function ($query) use (&$updates) {
        $updates += str_starts_with(strtolower($query->sql), 'update') ? 1 : 0;
    });

    $loadedEarlier->save();
    $note->refresh()->save();
    $note->update(['title' => 'First']);

    expect($updates)->toBe(0)
        ->and(DB::table('notes')->where('id', $note->id)->first())->sync_dirty->toBe(0)->sync_rev->toBe(1);
});

it('leaves the instance usable after a write that throws', function () {
    $note = Note::create(['title' => 'First']);

    expect(fn () => $note->update(['title' => null]))->toThrow(QueryException::class);

    $note->title = 'Second';
    $note->save();

    expect(DB::table('notes')->where('id', $note->id)->first())->title->toBe('Second')->sync_dirty->toBe(1)->sync_rev->toBe(2)
        ->and($note->sync_rev)->toBe(2)
        ->and($note->isDirty())->toBeFalse();
});
