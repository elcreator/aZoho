<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Http;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aZoho\Support\Clock;

/**
 * ThrottleStore on the kernel's connection throttle (KR-3, aFina K33): the window lives in
 * `afina_connections.throttled_until`, so the kernel and its UI see it. Throttling is per
 * connection; the organization id is not needed, a connection has exactly one.
 *
 * `throttle()` takes the connection's row lock in its own short transaction. Call it only
 * outside a caller's transaction and outside `OperationRunner::run`.
 */
final class KernelThrottleStore implements ThrottleStore
{
    public function __construct(private readonly ConnectionRepository $connections, private readonly Clock $clock = new Clock())
    {
    }

    public function throttledUntil(string $connectionId, string $organizationId): ?\DateTimeImmutable
    {
        $connection = $this->connections->get($connectionId);

        return $connection->isThrottled($this->clock->now()) ? $connection->throttledUntil() : null;
    }

    public function throttle(string $connectionId, string $organizationId, \DateTimeImmutable $until, string $reason): void
    {
        // The kernel compares with the system time; this keeps the window monotonic on our clock too.
        $current = $this->throttledUntil($connectionId, $organizationId);

        if ($current !== null && $current >= $until) {
            return;
        }

        $this->connections->throttle($connectionId, $until);
    }
}
