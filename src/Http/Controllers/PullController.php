<?php

namespace Lightwalker\Sync\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lightwalker\Sync\Server\SyncServer;
use Lightwalker\Sync\SyncRegistry;

class PullController
{
    /**
     * `GET sync/pull?type=&after=&limit=`
     *
     * @throws AuthenticationException
     * @throws ValidationException
     */
    public function __invoke(Request $request, SyncServer $server, SyncRegistry $registry): JsonResponse
    {
        $user = $request->user() ?? throw new AuthenticationException;

        $validated = $request->validate([
            'type' => ['required', 'string', Rule::in($registry->types())],
            'after' => ['sometimes', 'integer', 'min:0'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.config('sync.server.max_pull_limit')],
        ]);

        $page = $server->pull(
            $validated['type'],
            $user->getAuthIdentifier(),
            (int) ($validated['after'] ?? 0),
            (int) ($validated['limit'] ?? config('sync.server.pull_limit')),
        );

        return new JsonResponse(['data' => ['type' => $validated['type'], ...$page]]);
    }
}
