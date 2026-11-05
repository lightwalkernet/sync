<?php

namespace Lightwalker\Sync\Events;

/**
 * The server refused a pushed record: its id belongs to a row the user doesn't own. The row stays
 * dirty on the client, so it is offered again on the next push.
 */
class SyncRecordRejected
{
    public function __construct(
        public string $type,
        public string $id,
        public string $reason,
    ) {}
}
