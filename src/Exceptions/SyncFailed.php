<?php

namespace Lightwalker\Sync\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A sync request failed after its retries. Nothing local was changed for the failed batch or page,
 * so the next run picks up where this one stopped.
 *
 * `status` is the server's HTTP status, or null when the server couldn't be reached. A host can act
 * on it, e.g. 401 (signed out elsewhere) or 426 (app update required).
 */
class SyncFailed extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $status = null, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
