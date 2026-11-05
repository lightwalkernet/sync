<?php

namespace Lightwalker\Sync\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

/**
 * A note whose play count never goes down: overrides the last-write-wins default.
 */
class TalliedNote extends Note
{
    protected $table = 'notes';

    public static function resolveSyncConflict(array $incoming, ?Model $existing): array
    {
        if ($existing !== null && isset($incoming['plays'])) {
            $incoming['plays'] = max((int) $incoming['plays'], (int) $existing->getRawOriginal('plays'));
        }

        return $incoming;
    }
}
