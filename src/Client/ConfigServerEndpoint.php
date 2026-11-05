<?php

namespace Lightwalker\Sync\Client;

use LogicException;

/**
 * The default endpoint: `sync.client.base_url`, `sync.client.token` and `sync.client.headers`.
 */
class ConfigServerEndpoint implements ServerEndpoint
{
    /**
     * @throws LogicException when no base URL is configured
     */
    public function baseUrl(): string
    {
        return config('sync.client.base_url')
            ?? throw new LogicException('Set sync.client.base_url, or bind your own '.ServerEndpoint::class.'.');
    }

    public function token(): ?string
    {
        return config('sync.client.token');
    }

    public function headers(): array
    {
        return config('sync.client.headers', []);
    }
}
