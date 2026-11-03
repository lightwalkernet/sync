<?php

namespace Lightwalker\Sync\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Lightwalker\Sync\Concerns\Syncable;

/**
 * A two-way, user-scoped type.
 */
class Note extends Model
{
    use Syncable;

    protected $guarded = [];
}
