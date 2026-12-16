<?php

namespace Lightwalker\Sync\Events;

/**
 * The server refused a pushed record. The row stays dirty on the client, so it is offered again on
 * the next push, and while it stays dirty the server's version of it is not pulled over it.
 *
 * The reason is one of `SyncServer`'s:
 *
 * - `not_found` (`SyncServer::REJECTED_NOT_FOUND`): its id is a row another user owns;
 * - `refused` (`SyncServer::REJECTED_REFUSED`): the model's `acceptsSyncPush()` said no;
 * - `invalid` (`SyncServer::REJECTED_INVALID`): the server's database refused the write, or it
 *   deadlocked (that one usually goes through on the next push).
 */
class SyncRecordRejected
{
    public function __construct(
        public string $type,
        public string $id,
        public string $reason,
    ) {}
}
