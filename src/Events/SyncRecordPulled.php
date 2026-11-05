<?php

namespace Lightwalker\Sync\Events;

use Illuminate\Database\Eloquent\Model;

/**
 * A pulled row was written to the client's database. Fired after its page commits, for app-side
 * work such as downloading the files a record refers to.
 */
class SyncRecordPulled
{
    public function __construct(
        public string $type,
        public Model $model,
        public bool $wasDeleted,
    ) {}
}
