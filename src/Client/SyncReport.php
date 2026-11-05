<?php

namespace Lightwalker\Sync\Client;

/**
 * What one sync run did.
 */
final readonly class SyncReport
{
    /**
     * @param  int  $pushed  records the server acknowledged
     * @param  int  $pulled  pulled rows written locally
     * @param  int  $skipped  pulled rows skipped because they were dirty locally
     */
    public function __construct(
        public int $pushed,
        public int $pulled,
        public int $skipped,
    ) {}
}
