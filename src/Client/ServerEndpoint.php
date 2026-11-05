<?php

namespace Lightwalker\Sync\Client;

/**
 * Where the client sends sync requests, and as whom. A host binds its own implementation, e.g.
 * ITP: the API host, the Sanctum token from SecureStorage and the X-App-Version header.
 */
interface ServerEndpoint
{
    /**
     * The URL `sync/push` and `sync/pull` are relative to.
     */
    public function baseUrl(): string;

    /**
     * The bearer token, or null when signed out.
     */
    public function token(): ?string;

    /**
     * Extra headers for every sync request.
     *
     * @return array<string, string>
     */
    public function headers(): array;
}
