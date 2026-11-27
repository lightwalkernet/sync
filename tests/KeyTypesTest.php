<?php

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Lightwalker\Sync\Client\SyncClient;
use Lightwalker\Sync\Events\SyncRecordRejected;
use Lightwalker\Sync\SyncRegistry;
use Lightwalker\Sync\Tests\Fixtures\Note;
use Ramsey\Uuid\Uuid;

/*
 * A synced type's key: a ULID (the default) or a UUID, chosen per type with `'key'` in
 * `sync.models` (.ai/specs/key-types.md).
 */

/**
 * A calculated id, as a host derives one from a natural key (e.g. a day of an enrolment).
 */
function calculatedUuid(string $naturalKey): string
{
    return Uuid::uuid5(Uuid::NAMESPACE_URL, "https://cura.test/{$naturalKey}")->toString();
}

/**
 * A MySQL connection for the schema tests, from `SYNC_TEST_MYSQL_*` (default: Herd's local MySQL,
 * root without a password). The test is skipped when no server answers.
 */
function mysqlConnection(): string
{
    $host = env('SYNC_TEST_MYSQL_HOST', '127.0.0.1');
    $port = env('SYNC_TEST_MYSQL_PORT', '3306');
    $database = env('SYNC_TEST_MYSQL_DATABASE', 'sync_test');
    $username = env('SYNC_TEST_MYSQL_USERNAME', 'root');
    $password = env('SYNC_TEST_MYSQL_PASSWORD', '');

    try {
        (new PDO("mysql:host={$host};port={$port}", $username, $password, [PDO::ATTR_TIMEOUT => 2]))
            ->exec("CREATE DATABASE IF NOT EXISTS `{$database}`");
    } catch (PDOException $exception) {
        test()->markTestSkipped("MySQL is not reachable at {$host}:{$port}: {$exception->getMessage()}");
    }

    config(['database.connections.sync_mysql' => [
        'driver' => 'mysql',
        'host' => $host,
        'port' => $port,
        'database' => $database,
        'username' => $username,
        'password' => $password,
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'prefix' => '',
        'strict' => true,
    ]]);

    return 'sync_mysql';
}

/**
 * The databases the schema macros must behave identically on.
 */
dataset('databases', [
    'sqlite' => fn () => 'testing',
    'mysql' => fn () => mysqlConnection(),
]);

/**
 * Columns as the database reports them, keyed by name.
 *
 * @return array<string, array<string, mixed>>
 */
function columnsOf(string $connection, string $table): array
{
    return collect(Schema::connection($connection)->getColumns($table))->keyBy('name')->all();
}

describe('the registry', function () {
    it('defaults a type\'s key to ULID', function () {
        expect(app(SyncRegistry::class)->keyFor(Note::class))->toBe('ulid')
            ->and(app(SyncRegistry::class)->definition('notes')['key'])->toBe('ulid');
    });

    it('accepts a UUID key', function () {
        $registry = new SyncRegistry(['notes' => ['model' => Note::class, 'scope' => 'user', 'key' => 'uuid']]);

        expect($registry->keyFor(Note::class))->toBe('uuid');
    });

    it('throws on an unknown key when it is built', function (mixed $key) {
        new SyncRegistry(['notes' => ['model' => Note::class, 'scope' => 'user', 'key' => $key]]);
    })->with(['integer', 'UUID', 'uuid7', ''])->throws(InvalidArgumentException::class, 'Sync type [notes] needs a key of "ulid" or "uuid"');
});

describe('key generation', function () {
    beforeEach(function () {
        config(['sync.models.notes.key' => 'uuid']);

        $this->setUpSyncScenario();
    });

    it('generates a time-ordered UUID, as HasUuids does, in either role', function (string $role) {
        $note = $role === 'server'
            ? $this->onServer(fn () => Note::create(['user_id' => 'user-1', 'title' => 'Server-made']))
            : $this->onClient('client_a', 'user-1', fn () => Note::create(['title' => 'Phone-made']));

        expect(Str::isUuid($note->id, 7))->toBeTrue()
            ->and($note->getKeyType())->toBe('string')
            ->and($note->getIncrementing())->toBeFalse();
    })->with(['server', 'client']);

    it('keeps a key the host has already set', function () {
        $id = calculatedUuid('enrolment-7/2026-11-27');

        $note = $this->onClient('client_a', 'user-1', fn () => Note::create(['id' => $id, 'title' => 'A calculated day']));

        expect($note->id)->toBe($id)
            ->and(DB::connection('client_a')->table('notes')->pluck('id')->all())->toBe([$id]);
    });

    it('still generates a lowercase ULID for a ULID type', function () {
        config(['sync.models.notes.key' => 'ulid']);

        $note = $this->onServer(fn () => Note::create(['user_id' => 'user-1', 'title' => 'ULID']));

        expect(Str::isUlid($note->id))->toBeTrue()
            ->and($note->id)->toBe(strtolower($note->id));
    });

    it('refuses to route-bind an id of the other kind', function () {
        $this->onServer(fn () => (new Note)->resolveRouteBinding((string) Str::ulid()));
    })->throws(ModelNotFoundException::class);
});

it('ends with one row when two phones create the same calculated UUID offline', function () {
    Event::fake([SyncRecordRejected::class]);
    config(['sync.models.notes.key' => 'uuid']);
    $this->setUpSyncScenario();

    $id = calculatedUuid('enrolment-7/2026-11-27');

    // Both phones are offline and each makes the day from the same template.
    $this->onClient('client_a', 'user-1', fn () => Note::create(['id' => $id, 'title' => 'Made on A']));
    $this->onClient('client_b', 'user-1', fn () => Note::create(['id' => $id, 'title' => 'Made on B']));

    // Back online: A reaches the server first, B last, then A syncs again.
    $this->onClient('client_a', 'user-1', fn () => app(SyncClient::class)->run());
    $this->onClient('client_b', 'user-1', fn () => app(SyncClient::class)->run());
    $this->onClient('client_a', 'user-1', fn () => app(SyncClient::class)->run());

    $server = DB::connection('server')->table('notes')->get();

    expect($server)->toHaveCount(1)
        ->and($server[0])
        ->id->toBe($id)
        ->user_id->toBe('user-1')
        ->title->toBe('Made on B');

    foreach (['client_a', 'client_b'] as $client) {
        $rows = DB::connection($client)->table('notes')->get();

        expect($rows)->toHaveCount(1)
            ->and($rows[0])
            ->id->toBe($id)
            ->title->toBe('Made on B')
            ->sync_dirty->toBe(0)
            ->sync_seq->toBe($server[0]->sync_seq);
    }

    Event::assertNotDispatched(SyncRecordRejected::class);
});

it('validates pushed ids by the type\'s key', function (string $key, string $id, bool $accepted) {
    config(['sync.models.notes.key' => $key]);
    $this->setUpSyncScenario();

    $response = $this->onServer(fn () => $this->postJson(
        '/api/sync/push',
        ['type' => 'notes', 'records' => [['id' => $id, 'title' => 'Pushed']]],
        ['Authorization' => 'Bearer user-1'],
    ));

    if ($accepted) {
        $response->assertOk()->assertJsonPath('data.records.0.id', $id);
        expect(DB::connection('server')->table('notes')->value('id'))->toBe($id);
    } else {
        $response->assertUnprocessable()->assertJsonValidationErrors(['records.0.id']);
        expect(DB::connection('server')->table('notes')->count())->toBe(0);
    }
})->with([
    'a ULID to a ULID type' => ['ulid', '01jc0000000000000000000000', true],
    'a UUID to a ULID type' => ['ulid', '019ac6a4-3c1e-7b2d-9f4a-1c2d3e4f5a6b', false],
    'a UUID to a UUID type' => ['uuid', '019ac6a4-3c1e-7b2d-9f4a-1c2d3e4f5a6b', true],
    'a calculated UUIDv5 to a UUID type' => ['uuid', fn () => calculatedUuid('enrolment-7/2026-11-27'), true],
    'a ULID to a UUID type' => ['uuid', '01jc0000000000000000000000', false],
    'a malformed id to a UUID type' => ['uuid', '42', false],
]);

describe('the schema macros', function () {
    it('gives syncable(\'uuid\') a UUID key and the same sync columns', function () {
        $blueprint = new Blueprint(DB::connection(), 'things');
        $blueprint->syncable('uuid');

        $columns = collect($blueprint->getColumns())
            ->mapWithKeys(fn (ColumnDefinition $column) => [$column->get('name') => $column->getAttributes()]);

        expect($columns->keys()->all())->toBe(['id', 'sync_seq', 'sync_dirty', 'sync_rev', 'deleted_at'])
            ->and($columns['id'])->toMatchArray(['type' => 'uuid', 'primary' => true]);
    });

    it('throws on an unknown key', function () {
        (new Blueprint(DB::connection(), 'things'))->syncable('integer');
    })->throws(InvalidArgumentException::class, 'Unknown sync key [integer]');

    it('adds only the three sync columns to an existing table with a UUID key and soft deletes', function (string $connection) {
        $schema = Schema::connection($connection);
        $schema->dropIfExists('legacy_days');

        try {
            $schema->create('legacy_days', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('label');
                $table->timestamps();
                $table->softDeletes();
            });

            $before = columnsOf($connection, 'legacy_days');
            $indexesBefore = $schema->getIndexes('legacy_days');

            $schema->table('legacy_days', fn (Blueprint $table) => $table->syncableColumns());

            $after = columnsOf($connection, 'legacy_days');
            $added = array_diff_key($after, $before);

            expect(array_keys($after))->toBe([...array_keys($before), 'sync_seq', 'sync_dirty', 'sync_rev'])
                ->and(array_intersect_key($after, $before))->toBe($before)
                ->and($added['sync_seq']['nullable'])->toBeTrue()
                ->and($added['sync_dirty']['nullable'])->toBeFalse()
                ->and($added['sync_rev']['nullable'])->toBeFalse()
                ->and(trim((string) $added['sync_dirty']['default'], "'"))->toBe('0')
                ->and(trim((string) $added['sync_rev']['default'], "'"))->toBe('0');

            $indexesAfter = collect($schema->getIndexes('legacy_days'));

            expect($indexesAfter)->toHaveCount(count($indexesBefore) + 1)
                ->and($indexesAfter->firstWhere('primary', true)['columns'])->toBe(['id'])
                ->and($indexesAfter->firstWhere('columns', ['sync_seq']))->not->toBeNull();
        } finally {
            $schema->dropIfExists('legacy_days');
        }
    })->with('databases');

    it('adds deleted_at to an existing table that lacks it', function (string $connection) {
        $schema = Schema::connection($connection);
        $schema->dropIfExists('legacy_days');

        try {
            $schema->create('legacy_days', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('label');
            });

            $schema->table('legacy_days', fn (Blueprint $table) => $table->syncableColumns());

            $columns = columnsOf($connection, 'legacy_days');

            expect(array_keys($columns))->toBe(['id', 'label', 'sync_seq', 'sync_dirty', 'sync_rev', 'deleted_at'])
                ->and($columns['deleted_at']['nullable'])->toBeTrue();
        } finally {
            $schema->dropIfExists('legacy_days');
        }
    })->with('databases');

    it('does not declare deleted_at twice in one blueprint', function () {
        Schema::create('things', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->softDeletes();
            $table->syncableColumns();
        });

        expect(Schema::getColumnListing('things'))->toBe(['id', 'deleted_at', 'sync_seq', 'sync_dirty', 'sync_rev']);
    });
});
