<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Lightwalker\Sync\Tests\Fixtures\LibraryItem;
use Lightwalker\Sync\Tests\Fixtures\Note;

function storedNote(Note $note): object
{
    return DB::table('notes')->where('id', $note->id)->first();
}

it('stamps create, update, soft delete and restore with strictly increasing numbers', function () {
    $note = Note::create(['title' => 'First']);
    $created = storedNote($note)->sync_seq;

    $note->update(['title' => 'Second']);
    $updated = storedNote($note)->sync_seq;

    $note->delete();
    $deleted = storedNote($note);

    $note->restore();
    $restored = storedNote($note)->sync_seq;

    expect([$created, $updated, $deleted->sync_seq, $restored])->toBe([1, 2, 3, 4])
        ->and($deleted->deleted_at)->not->toBeNull()
        ->and($note->sync_seq)->toBe(4)
        ->and($this->currentSequence())->toBe(4);
});

it('generates a ULID key', function () {
    $note = Note::create(['title' => 'First']);

    expect(Str::isUlid($note->id))->toBeTrue()
        ->and($note->getIncrementing())->toBeFalse();
});

it('leaves the client columns untouched', function () {
    $note = Note::create(['title' => 'First']);
    $note->update(['title' => 'Second']);
    $note->delete();

    expect(storedNote($note))
        ->sync_dirty->toBe(0)
        ->sync_rev->toBe(0);
});

it('stamps pull-only types, which the server still writes', function () {
    $item = LibraryItem::create(['title' => 'Universal']);

    expect($item->fresh()->sync_seq)->toBe(1);
});

it('does not take a number for a save with no changes', function () {
    $note = Note::create(['title' => 'First']);

    $note->save();

    expect(storedNote($note)->sync_seq)->toBe(1)
        ->and($this->currentSequence())->toBe(1);
});

it('stamps quiet saves and increments, which skip model events', function () {
    $note = Note::create(['title' => 'First']);

    $note->title = 'Quiet';
    $note->saveQuietly();
    $afterQuietSave = storedNote($note)->sync_seq;

    $note->increment('plays');
    $afterIncrement = storedNote($note);

    expect($afterQuietSave)->toBe(2)
        ->and($afterIncrement->sync_seq)->toBe(3)
        ->and($afterIncrement->plays)->toBe(1)
        ->and($note->isDirty())->toBeFalse();
});

it('rolls the counter back with the outer transaction', function () {
    Note::create(['title' => 'Kept']);

    try {
        DB::transaction(function () {
            Note::create(['title' => 'Rolled back']);

            throw new RuntimeException('Abort');
        });
    } catch (RuntimeException) {
        //
    }

    expect($this->currentSequence())->toBe(1)
        ->and(Note::count())->toBe(1)
        ->and(Note::create(['title' => 'Next'])->sync_seq)->toBe(2);
});

it('does not stamp query-builder updates', function () {
    $note = Note::create(['title' => 'First']);

    Note::query()->whereKey($note->id)->update(['title' => 'Raw']);

    expect(storedNote($note))
        ->title->toBe('Raw')
        ->sync_seq->toBe(1);
});

it('leaves the instance usable after a write that throws', function () {
    $note = Note::create(['title' => 'First']);

    expect(fn () => $note->update(['title' => null]))->toThrow(QueryException::class);

    $note->title = 'Second';
    $note->save();

    expect(storedNote($note))->title->toBe('Second')->sync_seq->toBe(2)
        ->and($note->sync_seq)->toBe(2)
        ->and($this->currentSequence())->toBe(2)
        ->and($note->isDirty())->toBeFalse();
});
