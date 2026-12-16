<?php

namespace Lightwalker\Sync\Events;

use Throwable;

/**
 * A pulled row the client's database refused (a clash on a unique index, say). It was skipped and
 * the cursor moved past it, so it is not fetched again until it changes on the server. Fired after
 * its page commits, so the host can log it.
 */
class SyncRecordNotApplied
{
    public function __construct(
        public string $type,
        public string $id,
        public Throwable $exception,
    ) {}
}
