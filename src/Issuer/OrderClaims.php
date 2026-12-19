<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Issuer;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;
use Elcreator\aFina\Documents\Issuers\IssuerDecision;
use Elcreator\aFina\Documents\Issuers\IssuerRegistry;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\MappingException;
use Elcreator\aZoho\Exceptions\NotOurOrder;
use Elcreator\aZoho\Routing\ConnectionRouter;

/** Asks aFina whether Zoho issues the documents of an order. What an order already has in Zoho is looked after whoever issues. */
final class OrderClaims
{
    /**
     * @param \Closure(): DocumentIssuers $issuers
     * @param \Closure(): IssuerRegistry $registry
     */
    public function __construct(private readonly ZohoIssuer $issuer, private readonly \Closure $issuers, private readonly \Closure $registry)
    {
    }

    /**
     * Before every attempt to create the invoice, once the trigger has fired: the first claim fixes the service of the order for good.
     *
     * @param Connection|null $connection the one that exports it; null while the routes name none
     * @param string $actor who exports by hand, such as `manager:5`
     * @throws NotOurOrder
     */
    public function claim(OrderSnapshot $order, ?Connection $connection, string $actor = ''): void
    {
        $this->refuse(($this->issuers)()->claim($order, ZohoConnections::PROVIDER, $connection?->id() ?? '', $actor));
    }

    /**
     * For what is no reason to choose a service, such as a refund: refuses an order that another service has already and Zoho has
     * nothing of. The claim changes nothing then; aFina keeps the delivery and runs it again when somebody gives the order to Zoho.
     *
     * @throws NotOurOrder
     */
    public function refuseForeign(OrderSnapshot $order, string $actor = ''): void
    {
        !$this->foreign($order) || $this->claim($order, null, $actor);
    }

    /** Whether another service, or nobody by an operator's decision, issues for the order, and Zoho has nothing of it. */
    public function foreign(OrderSnapshot $order): bool
    {
        $stored = ($this->issuers)()->assignment(OrderIdentity::of($order));

        return $stored !== null && $stored->isAssigned() && $stored->provider !== ZohoConnections::PROVIDER && !$this->held($order);
    }

    /** Whether the order has an invoice in Zoho, or one that may be there. */
    public function held(OrderSnapshot $order): bool
    {
        return $this->issuer->holds(OrderIdentity::of($order)) !== null;
    }

    /**
     * The connection for an export by hand. A missing route of another service's order is not what stops it.
     *
     * @throws NotOurOrder|MappingException
     */
    public function route(OrderSnapshot $order, ConnectionRouter $router): Connection
    {
        try {
            return $router->forOrder($order);
        } catch (MappingException $e) {
            throw $this->expected($order) ?? $e;
        }
    }

    /** What a claim would answer now, for a page or a message; null when the order is Zoho's. */
    public function expected(OrderSnapshot $order): ?NotOurOrder
    {
        try {
            $this->refuse(($this->issuers)()->preview($order, ZohoConnections::PROVIDER));
        } catch (NotOurOrder $e) {
            return $e;
        }

        return null;
    }

    /**
     * The stored choice, for a list of orders that have an invoice in Zoho.
     *
     * @return string|null the name of the other service that has the order
     */
    public function otherService(string $environment, string $source, string $localId): ?string
    {
        $stored = ($this->issuers)()->assignment(new OrderIdentity($environment, $source, $localId));

        return $stored !== null && $stored->isAssigned() && !in_array($stored->provider, [ZohoConnections::PROVIDER, IssuerDecision::NOBODY], true) ? $this->name($stored->provider) : null;
    }

    /** Whether the shop has another invoicing service installed. */
    public function besideOthers(): bool
    {
        return count(($this->registry)()->all()) > 1;
    }

    /** @return array{source: string, entity_type: string, entity_id: string} what wakes a delivery when the service of the order is chosen */
    public static function subject(OrderSnapshot $order): array
    {
        return OrderIdentity::of($order)->issuerSubject()->toArray();
    }

    private function refuse(IssuerDecision $decision): void
    {
        $decision->isMine() || throw new NotOurOrder($decision, $this->name($decision->owner));
    }

    private function name(string $provider): string
    {
        return ($this->registry)()->get($provider)?->label() ?? $provider;
    }
}
