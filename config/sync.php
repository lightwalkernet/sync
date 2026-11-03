<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Role
    |--------------------------------------------------------------------------
    |
    | "server" assigns change numbers on every write. "client" tracks local
    | changes for push. A missing value means "server": it must never give
    | client behaviour by accident.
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
    |
    */

    'models' => [],

];
