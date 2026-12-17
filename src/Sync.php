<?php

namespace Lightwalker\Sync;

use Closure;

/**
 * The seeding block: code that makes or writes rows a device works out for itself (a day's rows
 * made from a template, a default schedule) runs inside `Sync::seeding()`.
 *
 * On the client, a type that keeps the seeding mark (`'seeding' => true` in `sync.models`) marks
 * a row whose unsent changes were all made inside the block, and the push tells the server. The
 * server then takes the record only if its own row is the one the phone last saw, or it has none.
 * Otherwise its row stands and comes back in the answer. So a row a phone seeded offline never
 * replaces what was changed on the server meanwhile.
 *
 * On the server, in the off role and for a type without the mark, the block only runs the code.
 */
class Sync
{
    /**
     * How many seeding blocks are open: they may nest.
     */
    protected static int $depth = 0;

    /**
     * Run the code as seeding and return what it returns.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public static function seeding(Closure $callback): mixed
    {
        static::$depth++;

        try {
            return $callback();
        } finally {
            static::$depth--;
        }
    }

    /**
     * Whether the code running now is inside a seeding block.
     */
    public static function isSeeding(): bool
    {
        return static::$depth > 0;
    }
}
