<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Documents\Issuers\DocumentIssuer;
use Elcreator\aFina\Documents\Issuers\IssuerAnswer;
use Elcreator\aFina\Documents\Issuers\IssuerHolding;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;

/** A stub of another invoicing package, with holdings a test can change. */
final class AzohoOtherIssuer implements DocumentIssuer
{
    /** @var array<string, IssuerHolding> by order id */
    public array $holdings = [];

    public function provider(): string
    {
        return 'fakturoid';
    }

    public function label(): string
    {
        return 'Fakturoid';
    }

    public function issuesIn(string $environment): bool
    {
        return true;
    }

    public function accepts(OrderSnapshot $order): IssuerAnswer
    {
        return IssuerAnswer::yes();
    }

    public function holds(OrderIdentity $order): ?IssuerHolding
    {
        return $this->holdings[$order->localId] ?? null;
    }
}
