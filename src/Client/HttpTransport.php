<?php

namespace Lightwalker\Sync\Client;

use GuzzleHttp\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Lightwalker\Sync\Exceptions\SyncFailed;
use Throwable;

/**
 * Laravel's HTTP client. Connection failures and server errors are retried, which is safe because
 * push is idempotent and pull only reads. A 4xx is not retried.
 *
 * Every request a transport sends goes through one Guzzle handler, made with the first of them,
 * so one run (a transport is bound fresh for each `SyncClient`) keeps its connection to the server
 * open between calls rather than opening one for each: each type's pull and each push batch.
 * The handler sits under Laravel's own layers, so `Http::fake()` and its recording work as before.
 */
class HttpTransport implements Transport
{
    /** The handler every request goes through, kept for the transport's life. */
    protected mixed $handler = null;

    public function __construct(protected ServerEndpoint $endpoint) {}

    public function push(string $type, array $records): array
    {
        $data = $this->send(fn (PendingRequest $request) => $request->post('sync/push', [
            'type' => $type,
            'records' => $records,
        ]));

        if (! is_array($data['records'] ?? null)) {
            throw new SyncFailed('The sync server sent a malformed push response.');
        }

        return ['records' => $data['records'], 'rejected' => $data['rejected'] ?? []];
    }

    public function pull(string $type, int $after, int $limit): array
    {
        $data = $this->send(fn (PendingRequest $request) => $request->get('sync/pull', [
            'type' => $type,
            'after' => $after,
            'limit' => $limit,
        ]));

        if (! is_array($data['records'] ?? null) || ! isset($data['next_cursor'], $data['has_more'])) {
            throw new SyncFailed('The sync server sent a malformed pull response.');
        }

        return [
            'records' => $data['records'],
            'next_cursor' => (int) $data['next_cursor'],
            'has_more' => (bool) $data['has_more'],
        ];
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     * @return array<string, mixed> the response's `data`
     *
     * @throws SyncFailed
     */
    protected function send(callable $call): array
    {
        try {
            $response = $call($this->request());
        } catch (RequestException $exception) {
            throw new SyncFailed(
                "The sync server answered {$exception->response->status()}.",
                $exception->response->status(),
                $exception,
            );
        } catch (ConnectionException $exception) {
            throw new SyncFailed('The sync server could not be reached.', previous: $exception);
        }

        return (array) $response->json('data', []);
    }

    protected function request(): PendingRequest
    {
        $config = config('sync.client');
        $token = $this->endpoint->token();

        return Http::baseUrl($this->endpoint->baseUrl())
            ->setHandler($this->handler())
            ->acceptJson()
            ->asJson()
            ->withHeaders($this->endpoint->headers())
            ->when($token !== null, fn (PendingRequest $request) => $request->withToken($token))
            ->timeout($config['timeout'])
            ->throw()
            ->retry(
                $config['retries'] + 1,
                $config['retry_sleep_ms'],
                fn (Throwable $exception) => $exception instanceof ConnectionException
                    || ($exception instanceof RequestException && $exception->response->serverError()),
            );
    }

    /**
     * The one handler, made on first use: Guzzle's choice for the platform (curl where PHP has it),
     * whose curl handles, and so their open connections, are reused from one request to the next.
     */
    protected function handler(): callable
    {
        return $this->handler ??= $this->newHandler();
    }

    protected function newHandler(): callable
    {
        return Utils::chooseHandler();
    }
}
