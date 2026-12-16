<?php

namespace Lightwalker\Sync\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Lightwalker\Sync\Concerns\Syncable;

/**
 * A two-way child that reaches its owner through its notebook. Its `user_id` is on the server's
 * table only, as Cura's daily entries will be: the phone's table has no owner column.
 */
class Page extends Model
{
    use Syncable;

    protected $guarded = [];

    /**
     * Taken only into a notebook of the same user. A notebook that does not exist gets the same
     * answer as another user's, and nothing here throws.
     */
    public function acceptsSyncPush(string|int $userId): bool
    {
        return Notebook::query()
            ->withTrashed()
            ->whereKey($this->getAttribute('notebook_id'))
            ->where('user_id', $userId)
            ->exists();
    }

    /**
     * @return BelongsTo<Notebook, $this>
     */
    public function notebook(): BelongsTo
    {
        return $this->belongsTo(Notebook::class);
    }
}
