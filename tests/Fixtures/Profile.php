<?php

namespace Lightwalker\Sync\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Lightwalker\Sync\Concerns\Syncable;

/**
 * A user-scoped type with no writable fields, so pull-only.
 */
class Profile extends Model
{
    use Syncable;

    protected $guarded = [];
}
