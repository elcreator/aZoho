<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Routing;

use Elcreator\aFina\Connections\Connection;

/** What the routes say about an order nothing was exported of: its connection, usable now or not, that no connection ever takes it, or that this cannot be told. */
final readonly class RouteFit
{
    private function __construct(public ?Connection $connection, public bool $unclear, public string $reason)
    {
    }

    public static function to(Connection $connection): self
    {
        return new self($connection, false, '');
    }

    /** No route matches, and none could: every fact the routes look at is known. */
    public static function none(string $reason): self
    {
        return new self(null, false, $reason);
    }

    public static function unclear(string $reason): self
    {
        return new self(null, true, $reason);
    }
}
