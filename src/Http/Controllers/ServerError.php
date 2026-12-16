<?php

namespace Lightwalker\Sync\Http\Controllers;

use Illuminate\Http\Response;
use Throwable;

/**
 * What a phone hears when the server's sync work fails: a bare 500, with no message and no trace,
 * whatever `app.debug` says. The message can carry the database's own words, a statement and its
 * values, another person's among them. The host's log gets the whole exception.
 */
final class ServerError
{
    public static function answer(Throwable $exception): Response
    {
        report($exception);

        return new Response('', Response::HTTP_INTERNAL_SERVER_ERROR);
    }
}
