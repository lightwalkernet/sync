<?php

use Illuminate\Support\Facades\DB;
use Lightwalker\Sync\Tests\TestCase;

pest()->extend(TestCase::class)->in(__DIR__);

/**
 * A row as stored on one side (the server or a phone), without casts.
 */
function storedRow(string $connection, string $table, string $id): ?object
{
    return DB::connection($connection)->table($table)->where('id', $id)->first();
}

/**
 * A MySQL connection for the tests that need one (the schema tests, the lock order), from
 * `SYNC_TEST_MYSQL_*` (default: Herd's local MySQL, root without a password). The test is skipped
 * when no server answers.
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
