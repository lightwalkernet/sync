<?php

namespace Lightwalker\Sync\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Lightwalker\Sync\Concerns\Syncable;

/**
 * A two-way type that keeps the seeding mark, as a day's entries will: a device makes its rows
 * itself, with calculated ids, and a person then fills them in.
 */
class Entry extends Model
{
    use Syncable;

    protected $guarded = [];
}
