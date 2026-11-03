<?php

namespace Lightwalker\Sync\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Lightwalker\Sync\Concerns\Syncable;

/**
 * Uses Syncable without a `sync.models` entry.
 */
class UnregisteredNote extends Model
{
    use Syncable;

    protected $table = 'notes';
}
