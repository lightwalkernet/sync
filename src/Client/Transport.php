<?php

namespace Lightwalker\Sync\Client;

use Lightwalker\Sync\Exceptions\SyncFailed;

/**
 * Carries push and pull requests to the server role.
 */
interface Transport
{
    /**
     * @param  list<array<string, mixed>>  $records
     * @return array{records: list<array{id: string, sync_seq: int}>, rejected: list<array{id: string, reason: string}>}
     *
     * @throws SyncFailed
     */
    public function push(string $type, array $records): array;

    /**
     * @return array{records: list<array<string, mixed>>, next_cursor: int, has_more: bool}
     *
     * @throws SyncFailed
     */
    public function pull(string $type, int $after, int $limit): array;
}
