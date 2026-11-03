<?php

namespace Lightwalker\Sync\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Lightwalker\Sync\Concerns\Syncable;

/**
 * A global, pull-only type.
 */
class LibraryItem extends Model
{
    use Syncable;

    protected $guarded = [];
}
