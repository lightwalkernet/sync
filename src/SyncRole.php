<?php

namespace Lightwalker\Sync;

use InvalidArgumentException;

enum SyncRole: string
{
    case Server = 'server';
    case Client = 'client';

    /**
     * Sync does nothing: a synced model writes as a plain model does, the endpoints answer 503
     * and the client refuses to run. For a host that has the package before its tables have the
     * sync columns, or that keeps sync switched off.
     */
    case Off = 'off';

    /**
     * Resolve the role from `sync.role`. A missing or empty value is the server role.
     *
     * @throws InvalidArgumentException
     */
    public static function current(): self
    {
        $role = config('sync.role');

        if ($role === null || $role === '') {
            return self::Server;
        }

        return self::tryFrom($role) ?? throw new InvalidArgumentException(
            "Unknown sync role [{$role}]. Use \"server\", \"client\" or \"off\"."
        );
    }

    public function isServer(): bool
    {
        return $this === self::Server;
    }

    public function isClient(): bool
    {
        return $this === self::Client;
    }

    public function isOff(): bool
    {
        return $this === self::Off;
    }
}
