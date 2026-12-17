<?php

namespace Lightwalker\Sync\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lightwalker\Sync\Server\SyncServer;
use Lightwalker\Sync\SyncRegistry;
use Lightwalker\Sync\SyncRole;
use Throwable;

class PullController
{
    /**
     * `GET sync/pull?type=&after=&limit=`
     *
     * Validation and authentication answer as Laravel does. Anything the server's sync work throws
     * answers a bare 500 (`ServerError`), so no message reaches the phone. In the off role it answers
     * a bare 503: sync is switched off here.
     *
     * @throws AuthenticationException
     * @throws ValidationException
     */
    public function __invoke(Request $request, SyncServer $server, SyncRegistry $registry): JsonResponse|Response
    {
        if (SyncRole::current()->isOff()) {
            return new Response('', Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $user = $request->user() ?? throw new AuthenticationException;

        $validated = $request->validate([
            'type' => ['required', 'string', Rule::in($registry->types())],
            'after' => ['sometimes', 'integer', 'min:0'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.config('sync.server.max_pull_limit')],
        ]);

        try {
            $page = $server->pull(
                $validated['type'],
                $user->getAuthIdentifier(),
                (int) ($validated['after'] ?? 0),
                (int) ($validated['limit'] ?? config('sync.server.pull_limit')),
            );
        } catch (Throwable $exception) {
            return ServerError::answer($exception);
        }

        return new JsonResponse(['data' => ['type' => $validated['type'], ...$page]]);
    }
}
