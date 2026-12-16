<?php

namespace Lightwalker\Sync\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Lightwalker\Sync\Concerns\Syncable;

/**
 * A two-way, user-scoped parent with its own owner column on both sides.
 */
class Notebook extends Model
{
    use Syncable;

    protected $guarded = [];

    /**
     * @return HasMany<Page, $this>
     */
    public function pages(): HasMany
    {
        return $this->hasMany(Page::class);
    }
}
