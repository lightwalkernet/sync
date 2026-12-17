<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Role
    |--------------------------------------------------------------------------
    |
    | "server" assigns change numbers on every write. "client" tracks local
    | changes for push. "off" does nothing: synced models write as plain
    | ones, the endpoints answer 503 and the client does not run. A missing
    | value means "server": it must never give client behaviour by accident.
    |
    */

    'role' => env('SYNC_ROLE', 'server'),

    /*
    |--------------------------------------------------------------------------
    | Synced models
    |--------------------------------------------------------------------------
    |
    | Every model using the Syncable trait must be registered here, keyed by
    | its sync type:
    |
    | 'itps'       => ['model' => Itp::class, 'scope' => 'user', 'fields' => ['name', ...]],
    | 'universals' => ['model' => UniversalItp::class, 'scope' => 'global', 'pull_every' => '1 day'],
    |
    | A "global" scope, or a "user" scope with no fields, is pull-only.
    | 'seeding' => true keeps the seeding mark for a two-way type: rows its
    | client writes inside Sync::seeding() do not replace a server row the
    | phone has not seen. Give its client table $table->syncableSeedingMark().
    | 'key' => 'uuid' gives a type UUID keys instead of the default ULIDs;
    | create its table with $table->syncable('uuid'), or add the sync
    | columns to an existing table with $table->syncableColumns().
    | Registration order is pull order: register a parent type before the
    | types that reference it.
    |
    */

    'models' => [],

    /*
    |--------------------------------------------------------------------------
    | Server endpoints
    |--------------------------------------------------------------------------
    |
    | Used by Route::sync(). Requests are rate limited per signed-in user.
    |
    */

    'server' => [
        'pull_limit' => 200,
        'max_pull_limit' => 500,
        'max_push_records' => 500,
        'requests_per_minute' => 120,
    ],

    /*
    |--------------------------------------------------------------------------
    | Client
    |--------------------------------------------------------------------------
    |
    | The base URL and token come from the bound Credentials (the defaults
    | below read them from config). A host binds its own to supply the token
    | from secure storage.
    |
    */

    'client' => [
        'base_url' => env('SYNC_BASE_URL'),
        'token' => null,
        'headers' => [],
        'push_batch' => 100,
        'pull_limit' => 200,
        'timeout' => 15,
        'retries' => 2,
        'retry_sleep_ms' => 500,
        'lock_seconds' => 300,
    ],

];
