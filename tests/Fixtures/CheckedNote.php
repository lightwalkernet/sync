<?php

namespace Lightwalker\Sync\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Lightwalker\Sync\Concerns\Syncable;

/**
 * A note whose refusal hook takes a moment, as a host's does when it asks for the row a record
 * points at. Used by the lock-order test in place of `Note`, on the same table.
 */
class CheckedNote extends Model
{
    use Syncable;

    /** How long the hook's own query takes, in microseconds. */
    public const CHECK_US = 2000;

    protected $table = 'notes';

    protected $guarded = [];

    public function acceptsSyncPush(string|int $userId): bool
    {
        usleep(self::CHECK_US);

        return true;
    }
}
