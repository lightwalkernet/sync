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
