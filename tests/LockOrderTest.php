<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Exceptions;
use Lightwalker\Sync\Server\SyncServer;
use Lightwalker\Sync\SyncServiceProvider;
use Lightwalker\Sync\Tests\Fixtures\CheckedNote;

/*
 * A push takes the counter's lock before the row's (.ai/specs/seeding-mark-and-off-role.md,
 * part 2), and so does a batch update on the server (`updateSynced()`, Fable's review of 294e45e,
 * fault 3). Every other server write takes the counter first and then the row; a write that locked
 * the row first and then waited for the counter could deadlock with one of them. The likely case
 * is a phone pushing a day it made while the person opens the website and the same day is made
 * there, with the same calculated id.
 *
 * On MySQL only: SQLite serialises writers with one lock for the whole database, so the order
 * cannot matter there. Skipped when no MySQL server answers (`SYNC_TEST_MYSQL_*`).
 */

/** How many times each side writes the row. */
const WRITES_EACH = 100;

/** MySQL's error number for a deadlock. */
const MYSQL_DEADLOCK_ERROR = 1213;

it('pushes a row while the website writes it, a hundred times each, and neither deadlocks', function () {
    Exceptions::fake();

    $connection = mysqlConnection();
    config(['sync.models.notes.model' => CheckedNote::class]);

    $this->artisan('migrate:fresh', [
        '--database' => $connection,
        '--path' => [SyncServiceProvider::serverMigrationsPath(), __DIR__.'/Fixtures/migrations'],
        '--realpath' => true,
    ])->assertSuccessful();

    $id = $this->runAs($connection, 'server', fn () => CheckedNote::create(['user_id' => 'user-1', 'title' => 'First'])->id);

    $settings = config("database.connections.{$connection}");
    $errors = tempnam(sys_get_temp_dir(), 'website-writer-');

    $writer = proc_open([PHP_BINARY, __DIR__.'/Fixtures/website-writer.php', json_encode([
        ...array_intersect_key($settings, array_flip(['host', 'port', 'database', 'username', 'password'])),
        'id' => $id,
        'writes' => WRITES_EACH,
    ])], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errors, 'w']], $pipes);

    try {
        expect(trim((string) fgets($pipes[1])))->toBe('ready', (string) file_get_contents($errors));

        fwrite($pipes[0], "go\n");
        fclose($pipes[0]);

        $rejected = $this->runAs($connection, 'server', function () use ($id): array {
            $rejected = [];

            for ($push = 1; $push <= WRITES_EACH; $push++) {
                array_push($rejected, ...app(SyncServer::class)->push('notes', 'user-1', [['id' => $id, 'title' => "From the phone {$push}"]])['rejected']);
            }

            return $rejected;
        });

        $website = json_decode((string) stream_get_contents($pipes[1]), true);

        expect($website)->toBe(['writes' => WRITES_EACH, 'deadlocks' => 0], (string) file_get_contents($errors))
            ->and($rejected)->toBe([]);
    } finally {
        proc_terminate($writer);
        proc_close($writer);
        @unlink($errors);
    }
});

/**
 * Make one note on a fresh MySQL database, start the website writer against it in a process of
 * its own, run `$write` here while that one writes the same row, and return what the website
 * writer reports and what `$write` returned.
 *
 * @param  Closure(string $id): mixed  $write  run in the server role
 * @return array{website: mixed, here: mixed}
 */
function writeAlongsideTheWebsite(Closure $write): array
{
    Exceptions::fake();

    $connection = mysqlConnection();
    config(['sync.models.notes.model' => CheckedNote::class]);

    test()->artisan('migrate:fresh', [
        '--database' => $connection,
        '--path' => [SyncServiceProvider::serverMigrationsPath(), __DIR__.'/Fixtures/migrations'],
        '--realpath' => true,
    ])->assertSuccessful();

    $id = test()->runAs($connection, 'server', fn () => CheckedNote::create(['user_id' => 'user-1', 'title' => 'First'])->id);

    $settings = config("database.connections.{$connection}");
    $errors = tempnam(sys_get_temp_dir(), 'website-writer-');

    $writer = proc_open([PHP_BINARY, __DIR__.'/Fixtures/website-writer.php', json_encode([
        ...array_intersect_key($settings, array_flip(['host', 'port', 'database', 'username', 'password'])),
        'id' => $id,
        'writes' => WRITES_EACH,
    ])], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errors, 'w']], $pipes);

    try {
        expect(trim((string) fgets($pipes[1])))->toBe('ready', (string) file_get_contents($errors));

        fwrite($pipes[0], "go\n");
        fclose($pipes[0]);

        $here = test()->runAs($connection, 'server', fn () => $write($id));

        $website = json_decode((string) stream_get_contents($pipes[1]), true);

        expect($website)->not->toBeNull((string) file_get_contents($errors));

        return ['website' => $website, 'here' => $here];
    } finally {
        proc_terminate($writer);
        proc_close($writer);
        @unlink($errors);
    }
}

it('batch-updates a row on the server while the website writes it, a hundred times each, and neither deadlocks', function () {
    ['website' => $website, 'here' => $here] = writeAlongsideTheWebsite(function (string $id): array {
        $updated = 0;
        $deadlocks = 0;

        for ($update = 1; $update <= WRITES_EACH; $update++) {
            try {
                $updated += CheckedNote::query()->whereKey($id)->updateSynced(['title' => "From a batch update {$update}"]);
            } catch (QueryException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) !== MYSQL_DEADLOCK_ERROR) {
                    throw $exception;
                }

                $deadlocks++;
            }
        }

        return ['updated' => $updated, 'deadlocks' => $deadlocks];
    });

    expect($website)->toBe(['writes' => WRITES_EACH, 'deadlocks' => 0])
        ->and($here)->toBe(['updated' => WRITES_EACH, 'deadlocks' => 0]);
});
