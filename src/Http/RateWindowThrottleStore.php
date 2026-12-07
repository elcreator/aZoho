<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Http;

use Elcreator\aZoho\Support\Clock;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Interim ThrottleStore on aZoho's own `azoho_rate_windows`: a row of kind `t` per organization
 * whose `window_start` is the end of the throttle.
 *
 * TODO(K33): replace with an adapter over the kernel's `ConnectionRepository::throttle()` and
 * `Connection::throttledUntil()` once aFina ships them, so the kernel and its UI see the state.
 */
final class RateWindowThrottleStore implements ThrottleStore
{
    public const KIND = 't';

    public function __construct(private readonly Clock $clock = new Clock(), private readonly ?string $connection = null)
    {
    }

    public function throttledUntil(string $connectionId, string $organizationId): ?\DateTimeImmutable
    {
        $now = $this->clock->now()->format(RateLimiter::FORMAT);
        $until = $this->db()->table(RateLimiter::TABLE)
            ->where('organization_id', $organizationId)
            ->where('window_kind', self::KIND)
            ->where('window_start', '>', $now)
            ->max('window_start');

        return $until !== null ? new \DateTimeImmutable((string) $until, new \DateTimeZone('UTC')) : null;
    }

    public function throttle(string $connectionId, string $organizationId, \DateTimeImmutable $until, string $reason): void
    {
        $this->db()->table(RateLimiter::TABLE)->insertOrIgnore([
            'organization_id' => $organizationId,
            'window_kind' => self::KIND,
            'window_start' => $until->setTimezone(new \DateTimeZone('UTC'))->format(RateLimiter::FORMAT),
            'used' => 0,
            'updated_at' => $this->clock->now()->format(RateLimiter::FORMAT),
        ]);
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }
}
