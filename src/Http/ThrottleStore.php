<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Http;

/**
 * Where a connection's "throttled until" lives once its daily Zoho budget is spent (KR-3).
 * While throttled the client sends nothing but health checks.
 *
 * Both ids are passed so an adapter can key by either: the kernel keeps throttling per
 * connection, Zoho counts the daily limit per organization.
 */
interface ThrottleStore
{
    /** The end of the current throttle, or null when the connection is not throttled now. */
    public function throttledUntil(string $connectionId, string $organizationId): ?\DateTimeImmutable;

    /** Throttles until `$until`; never shortens a longer throttle already set. */
    public function throttle(string $connectionId, string $organizationId, \DateTimeImmutable $until, string $reason): void;
}
