<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Support;

/** The current UTC time; one instance is shared by the limiter, the throttle and retry times. */
final class Clock
{
    /** @var \Closure(): \DateTimeInterface */
    private \Closure $now;

    /** @param (callable(): \DateTimeInterface)|null $now replaceable in tests, e.g. with the fake's clock */
    public function __construct(?callable $now = null)
    {
        $this->now = $now !== null ? \Closure::fromCallable($now) : static fn () => new \DateTimeImmutable('now');
    }

    public function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface(($this->now)())->setTimezone(new \DateTimeZone('UTC'));
    }
}
