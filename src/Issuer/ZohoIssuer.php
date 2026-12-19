<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Issuer;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\Issuers\DocumentIssuer;
use Elcreator\aFina\Documents\Issuers\IssuerAnswer;
use Elcreator\aFina\Documents\Issuers\IssuerHolding;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Routing\ConnectionRouter;

/**
 * Zoho Books among the invoicing services of the shop. Reads local data only, as aFina asks it inside the claims of
 * other packages, too. Zoho has no legal duty to issue, so it never answers `required` or `mayBeRequired`.
 */
final class ZohoIssuer implements DocumentIssuer
{
    public function __construct(
        private readonly ZohoConnections $connections,
        private readonly ConnectionRouter $router,
        private readonly OrderInvoices $invoices,
    ) {
    }

    public function provider(): string
    {
        return ZohoConnections::PROVIDER;
    }

    public function label(): string
    {
        return 'Zoho Books';
    }

    public function issuesIn(string $environment): bool
    {
        return array_filter($this->in($environment), ConnectionRouter::issues(...)) !== [];
    }

    /** `no` only when the routes surely lead to no connection; `yes` also while the connection of the order cannot export. */
    public function accepts(OrderSnapshot $order): IssuerAnswer
    {
        $fit = $this->router->fit($order);

        return match (true) {
            $fit->unclear => IssuerAnswer::unclear($fit->reason),
            $fit->connection === null => IssuerAnswer::no($fit->reason),
            default => IssuerAnswer::yes(),
        };
    }

    public function holds(OrderIdentity $order): ?IssuerHolding
    {
        if ($order->localType !== 'order') {
            return null;
        }

        $unfinished = null;

        foreach ($this->in($order->environment) as $connection) {
            if ($this->invoices->live($connection, $order->source, $order->localId)) {
                return IssuerHolding::document($connection->id());
            }

            if ($unfinished === null && $this->invoices->unfinished($connection, $order->source, $order->localId)) {
                $unfinished = IssuerHolding::unfinished($connection->id());
            }
        }

        return $unfinished;
    }

    /** @return list<Connection> a disabled one, too */
    private function in(string $environment): array
    {
        return array_values(array_filter($this->connections->all(), static fn (Connection $c) => $c->environment() === $environment));
    }
}
