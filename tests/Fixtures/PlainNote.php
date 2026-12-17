<?php

namespace Lightwalker\Sync\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Lightwalker\Sync\Concerns\Syncable;

/**
 * A synced model on a table that has none of the sync columns, on a database with no
 * `sync_sequence`: what a host has before its sync migration. Only the off role can write it.
 */
class PlainNote extends Model
{
    use Syncable;

    protected $connection = 'plain';

    protected $guarded = [];
}
