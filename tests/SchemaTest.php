<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('defines the five sync columns with portable builder types', function () {
    $blueprint = new Blueprint(DB::connection(), 'things');
    $blueprint->syncable();

    $columns = collect($blueprint->getColumns())
        ->mapWithKeys(fn (ColumnDefinition $column) => [$column->get('name') => $column->getAttributes()]);

    expect($columns->keys()->all())->toBe(['id', 'sync_seq', 'sync_dirty', 'sync_rev', 'deleted_at'])
        ->and($columns['id'])->toMatchArray(['type' => 'char', 'length' => 26, 'primary' => true])
        ->and($columns['sync_seq'])->toMatchArray(['type' => 'bigInteger', 'unsigned' => true, 'nullable' => true, 'index' => true])
        ->and($columns['sync_dirty'])->toMatchArray(['type' => 'boolean', 'default' => false])
        ->and($columns['sync_rev'])->toMatchArray(['type' => 'integer', 'unsigned' => true, 'default' => 0])
        ->and($columns['deleted_at'])->toMatchArray(['type' => 'timestamp', 'nullable' => true]);
});

it('creates a table with the sync columns, defaults and index', function () {
    Schema::create('things', function (Blueprint $table) {
        $table->syncable();
    });

    $columns = collect(Schema::getColumns('things'))->keyBy('name');

    expect($columns->keys()->all())->toBe(['id', 'sync_seq', 'sync_dirty', 'sync_rev', 'deleted_at'])
        ->and($columns['id']['nullable'])->toBeFalse()
        ->and($columns['sync_seq']['nullable'])->toBeTrue()
        ->and($columns['sync_dirty']['default'])->toBe("'0'")
        ->and($columns['sync_rev']['default'])->toBe("'0'")
        ->and($columns['deleted_at']['nullable'])->toBeTrue();

    $indexes = collect(Schema::getIndexes('things'));

    expect($indexes->firstWhere('primary', true)['columns'])->toBe(['id'])
        ->and($indexes->firstWhere('columns', ['sync_seq']))->not->toBeNull();
});

it('seeds sync_sequence with a single row at zero', function () {
    expect(DB::table('sync_sequence')->get())->toHaveCount(1)
        ->and(DB::table('sync_sequence')->value('seq'))->toBe(0);
});

it('creates sync_cursors keyed by type', function () {
    $columns = collect(Schema::getColumns('sync_cursors'))->keyBy('name');

    expect($columns->keys()->all())->toBe(['type', 'cursor', 'pulled_at'])
        ->and($columns['cursor']['default'])->toBe("'0'")
        ->and($columns['pulled_at']['nullable'])->toBeTrue()
        ->and(collect(Schema::getIndexes('sync_cursors'))->firstWhere('primary', true)['columns'])->toBe(['type']);
});
