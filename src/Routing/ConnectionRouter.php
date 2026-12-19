<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Routing;

use Elcreator\aFina\Addresses\Countries;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Mappings\MappingValue;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\MappingException;
use Elcreator\aZoho\Issuer\OrderInvoices;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Mappings\Mappings;
use Elcreator\aZoho\Orders\OrderSource;

/**
 * Picks the one Zoho connection that exports an order (§10). Only connections of the order's
 * environment take part; `azoho.route` rows are read from the default scope of that environment.
 *
 * 1. the connection that already holds the order's invoice reference (the decision recorded at
 *    the first export stays, whatever the mappings say later), or where its create got no answer
 *    yet, as a second one elsewhere might be a second invoice;
 * 2. the first exact `azoho.route` key of `order:{id}`, `domain:{site_key}`, `country:{ISO2}`
 *    (billing country), `currency:{ISO3}`, `default`;
 * 3. without any `azoho.route` row: the only active connection.
 *
 * The connection must be `active` with `export_enabled`; otherwise, and when nothing matches,
 * `azoho.routing.no_connection` defers the delivery. Never a silent drop.
 */
final class ConnectionRouter
{
    /** Entity of the invoice reference whose metadata records `routed_connection_key` (Z06). */
    public const INVOICE_ENTITY = 'zoho.books.invoice';

    public function __construct(
        private readonly ZohoConnections $connections,
        private readonly Mappings $mappings,
        private readonly ExternalReferenceRepository $references,
        private readonly OrderInvoices $invoices,
        private readonly ?OrderSource $orders = null,
    ) {
    }

    /** The local type of an order in references and operation keys, e.g. `scommerce.order`. */
    public static function orderType(OrderSnapshot $order): string
    {
        return $order->source . '.order';
    }

    /** @throws MappingException ROUTING */
    public function forOrderId(string $localId): Connection
    {
        return $this->forOrder(($this->orders ?? new OrderSource())->get($localId));
    }

    /** @throws MappingException ROUTING */
    public function forOrder(OrderSnapshot $order): Connection
    {
        $candidates = array_values(array_filter($this->connections->all(), static fn (Connection $c) => $c->environment() === $order->environment));

        foreach ($candidates as $connection) {
            $recorded = $this->references->find(new ReferenceQuery(ZohoConnections::PROVIDER, self::INVOICE_ENTITY, self::orderType($order), $order->localId,
                $connection->id(), $connection->environment()));

            if ($recorded !== null || $this->invoices->creating($connection, $order->source, $order->localId)) {
                return $this->usable($connection, $order, 'recorded');
            }
        }

        foreach (self::keys($order) as $key) {
            $target = $this->mappings->exact(MappingDomains::ROUTE, $key, '', $order->environment);

            if ($target === null) {
                continue;
            }

            foreach ($candidates as $connection) {
                if ($connection->accountKey() === (string) $target) {
                    return $this->usable($connection, $order, $key);
                }
            }

            throw self::none($order, 'the route ' . $key . ' names no Zoho connection of this environment', ['connection_key' => (string) $target]);
        }

        if ($this->mappings->anyIn(MappingDomains::ROUTE, '', $order->environment)) {
            throw self::none($order, 'no azoho.route mapping matches the order');
        }

        $active = array_values(array_filter($candidates, static fn (Connection $c) => $c->status() === 'active'));
        $exporting = array_values(array_filter($active, static fn (Connection $c) => ($c->config()['export_enabled'] ?? false) === true));

        if (count($exporting) === 1) {
            return $exporting[0];
        }

        if ($exporting === [] && count($active) === 1) {
            // Names the one connection and why it does not take the order.
            return $this->usable($active[0], $order, 'only');
        }

        throw self::none($order, $exporting === [] ? "no active Zoho connection with export enabled in the {$order->environment} environment" : 'several active Zoho connections with export enabled and no azoho.route mapping',
            ['connections' => array_map(static fn (Connection $c) => $c->accountKey(), $exporting === [] ? $active : $exporting)]);
    }

    /**
     * Where the routes lead an order nothing was exported of, for aFina's choice between the invoicing services: also to a
     * connection that cannot export right now. A route that needs something the order does not say makes it unclear, also
     * when a later one matches: the order may belong to another organization, and aFina keeps the choice for good.
     */
    public function fit(OrderSnapshot $order): RouteFit
    {
        $candidates = array_values(array_filter($this->connections->all(), static fn (Connection $c) => $c->environment() === $order->environment));
        $routes = array_map(static fn (MappingValue $row) => strtolower($row->sourceKey), $this->mappings->every('', $order->environment, [MappingDomains::ROUTE]));

        if ($routes === []) {
            $issuing = array_values(array_filter($candidates, self::issues(...)));
            $active = array_values(array_filter($issuing, self::exports(...)));

            return match (1) {
                count($active) => RouteFit::to($active[0]),
                count($issuing) => RouteFit::to($issuing[0]),
                default => RouteFit::unclear($issuing === [] ? 'no Zoho connection exports orders' : 'several Zoho connections export orders, and no azoho.route mapping chooses one'),
            };
        }

        foreach (self::steps($order) as $kind => $key) {
            if ($key === null) {
                if (array_filter($routes, static fn (string $route) => str_starts_with($route, $kind . ':')) !== []) {
                    return RouteFit::unclear("an azoho.route mapping depends on the {$kind}, which the order does not say clearly");
                }

                continue;
            }

            if (($target = $this->mappings->exact(MappingDomains::ROUTE, $key, '', $order->environment)) === null) {
                continue;
            }

            foreach ($candidates as $connection) {
                if (is_scalar($target) && $connection->accountKey() === (string) $target && self::issues($connection)) {
                    return RouteFit::to($connection);
                }
            }

            return RouteFit::unclear("the azoho.route mapping {$key} names no Zoho connection that exports orders");
        }

        return RouteFit::none('no azoho.route mapping matches the order');
    }

    /** @return list<string> route keys in §10 order */
    public static function keys(OrderSnapshot $order): array
    {
        return array_values(array_filter([
            'order:' . $order->localId,
            $order->domain !== null && $order->domain !== '' ? 'domain:' . $order->domain : null,
            $order->billingAddress?->country !== null ? 'country:' . $order->billingAddress->country : null,
            'currency:' . strtoupper($order->currency),
            'default',
        ]));
    }

    /** @return array<string, ?string> the keys by kind; null for what the order does not say, or says in two ways */
    private static function steps(OrderSnapshot $order): array
    {
        $country = $order->billingAddress?->country;
        $text = trim((string) $order->billingAddress?->countryText);
        $currency = strtoupper($order->currency);

        return [
            'order' => 'order:' . $order->localId,
            'domain' => trim((string) $order->domain) === '' ? null : 'domain:' . $order->domain,
            'country' => Countries::has($country) && ($text === '' || in_array(Countries::code($text), [null, $country], true)) ? 'country:' . $country : null,
            'currency' => preg_match('/^[A-Z]{3}$/D', $currency) === 1 && $currency === strtoupper($order->total->currency) ? 'currency:' . $currency : null,
            'default' => 'default',
        ];
    }

    /** Whether the connection issues documents at all, also while it cannot right now. */
    public static function issues(Connection $connection): bool
    {
        return $connection->status() !== 'disabled' && ($connection->config()['export_enabled'] ?? false) === true;
    }

    /** Whether the connection takes orders at all. */
    public static function exports(Connection $connection): bool
    {
        return $connection->status() === 'active' && ($connection->config()['export_enabled'] ?? false) === true;
    }

    private function usable(Connection $connection, OrderSnapshot $order, string $rule): Connection
    {
        if (self::exports($connection)) {
            return $connection;
        }

        throw self::none($order, "the connection {$connection->accountKey()} ({$rule}) is not active with export enabled", [
            'connection_key' => $connection->accountKey(),
            'status' => $connection->status(),
        ]);
    }

    /** @param array<string, mixed> $context */
    private static function none(OrderSnapshot $order, string $why, array $context = []): MappingException
    {
        return new MappingException(MappingException::ROUTING, "No Zoho connection takes order {$order->localId}: {$why}.", [
            'order' => $order->localId,
            'environment' => $order->environment,
        ] + $context);
    }
}
