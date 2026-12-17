<?php

use Illuminate\Support\Facades\Exceptions;
use Lightwalker\Sync\Server\SyncServer;
use Lightwalker\Sync\SyncServiceProvider;
use Lightwalker\Sync\Tests\Fixtures\CheckedNote;

/*
 * A push takes the counter's lock before the row's (.ai/specs/seeding-mark-and-off-role.md,
 * part 2). Every other server write takes the counter first and then the row; a push that locked
 * the row first and then waited for the counter could deadlock with one of them. The likely case
 * is a phone pushing a day it made while the person opens the website and the same day is made
 * there, with the same calculated id.
 *
 * On MySQL only: SQLite serialises writers with one lock for the whole database, so the order
 * cannot matter there. Skipped when no MySQL server answers (`SYNC_TEST_MYSQL_*`).
 */

/** How many times each side writes the row. */
const WRITES_EACH = 100;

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
