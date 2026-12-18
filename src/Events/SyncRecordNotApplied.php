<?php

namespace Lightwalker\Sync\Events;

use Throwable;

/**
 * A row from the server the client's database refused (a clash on a unique index, say). Fired
 * after the transaction it was skipped in commits, so the host can log it.
 *
 * - A pulled row (`returned` false): skipped, and the cursor moved past it, so it is not fetched
 *   again until it changes on the server.
 * - A row returned with a push's acknowledgement (`returned` true: the server's row stood over a
 *   record marked as seeding's alone): skipped, and the phone's row kept as it was, still unsent.
 *   The next push offers it again, and it is announced again each run it is refused.
 */
class SyncRecordNotApplied
{
    public function __construct(
        public string $type,
        public string $id,
        public Throwable $exception,
        public bool $returned = false,
    ) {}
}
