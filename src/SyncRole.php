<?php

namespace Lightwalker\Sync;

use InvalidArgumentException;

enum SyncRole: string
{
    case Server = 'server';
    case Client = 'client';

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
            "Unknown sync role [{$role}]. Use \"server\" or \"client\"."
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
}
