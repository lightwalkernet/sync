<?php

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Lightwalker\Sync\Client\HttpTransport;
use Lightwalker\Sync\Client\ServerEndpoint;
use Lightwalker\Sync\Tests\TestCase;
use Psr\Http\Message\RequestInterface;

/*
 * One run's requests go through one Guzzle handler, so the run keeps one connection to the server
 * open rather than opening one for each type's pull and each push batch. A transport is bound
 * fresh for each `SyncClient`, so the next run makes its own.
 */

/** What the handlers saw: one list of request paths for each handler a transport made. */
function transportCountingItsHandlers(ArrayObject $handlers): HttpTransport
{
    return new class(app(ServerEndpoint::class), $handlers) extends HttpTransport
    {
        public function __construct(ServerEndpoint $endpoint, private ArrayObject $handlers)
        {
            parent::__construct($endpoint);
        }

        protected function newHandler(): callable
        {
            $made = count($this->handlers);
            $this->handlers[$made] = [];

            return function (RequestInterface $request) use ($made) {
                $this->handlers[$made] = [...$this->handlers[$made], $request->getUri()->getPath()];
                $data = str_ends_with($request->getUri()->getPath(), '/pull')
                    ? ['records' => [], 'next_cursor' => 0, 'has_more' => false]
                    : ['records' => [], 'rejected' => []];

                return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], json_encode(['data' => $data])));
            };
        }
    };
}

beforeEach(fn () => config(['sync.client.base_url' => TestCase::SYNC_URL, 'sync.client.token' => 'user-1']));

it('sends one run\'s pulls and pushes through one handler, and the next run through its own', function () {
    $handlers = new ArrayObject;

    $run = transportCountingItsHandlers($handlers);
    $run->pull('notes', 0, 10);
    $run->pull('universals', 0, 10);
    $run->push('notes', []);

    transportCountingItsHandlers($handlers)->pull('notes', 0, 10);

    expect($handlers->getArrayCopy())->toBe([
        ['/api/sync/pull', '/api/sync/pull', '/api/sync/push'],
        ['/api/sync/pull'],
    ]);
});
