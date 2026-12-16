<?php

namespace Lightwalker\Sync\Http\Controllers;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lightwalker\Sync\Server\SyncServer;
use Lightwalker\Sync\SyncRegistry;
use Throwable;

class PushController
{
    /**
     * `POST sync/push` with `{type, records: [{id, deleted, ...fields}]}`.
     *
     * Reads the raw JSON body, so host middleware such as `TrimStrings` and
     * `ConvertEmptyStringsToNull` can't change pushed values.
     *
     * Validation and authentication answer as Laravel does. Anything the server's sync work throws
     * answers a bare 500 (`ServerError`), so no message reaches the phone.
     *
     * @throws AuthenticationException
     * @throws ValidationException
     */
    public function __invoke(Request $request, SyncServer $server, SyncRegistry $registry): JsonResponse|Response
    {
        $user = $request->user() ?? throw new AuthenticationException;

        $payload = json_decode($request->getContent(), true);
        $payload = is_array($payload) ? $payload : [];

        // A ULID or a UUID, as the type's `key` says. An unknown type fails on `type` anyway.
        $type = $payload['type'] ?? null;
        $key = is_string($type) && $registry->hasType($type) ? $registry->definition($type)['key'] : 'ulid';

        $validated = Validator::make($payload, [
            'type' => [
                'required',
                'string',
                Rule::in($registry->types()),
                function (string $attribute, mixed $type, Closure $fail) use ($registry): void {
                    if (is_string($type) && $registry->hasType($type) && $registry->isPullOnly($registry->modelFor($type))) {
                        $fail("The [{$type}] type is pull-only.");
                    }
                },
            ],
            'records' => ['required', 'array', 'list', 'max:'.config('sync.server.max_push_records')],
            'records.*' => ['array'],
            'records.*.id' => ['required', 'string', $key, 'distinct'],
            'records.*.deleted' => ['sometimes', 'boolean'],
        ])->validate();

        try {
            $result = $server->push($validated['type'], $user->getAuthIdentifier(), $payload['records']);
        } catch (Throwable $exception) {
            return ServerError::answer($exception);
        }

        return new JsonResponse(['data' => ['type' => $validated['type'], ...$result]]);
    }
}
