<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Invoices;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Mappings\Mappings;
use Elcreator\aZoho\Support\Settings;

/**
 * When an order is invoiced (§14.1): `azoho.trigger` of the payment method the buyer chose, then its
 * `default` row, then `invoice.trigger`. `on_shipment` and `on_completion` are valid values no
 * event acts on yet: the order waits for a manual export.
 */
final class InvoiceTrigger
{
    public const ON_ORDER = 'on_order';
    public const ON_PAYMENT = 'on_payment';
    public const MANUAL = 'manual';

    /** @param array<string, mixed> $package `cms.settings.aZoho` */
    public function __construct(private readonly Mappings $mappings, private readonly array $package)
    {
    }

    /** @param string|null $method the method of the payment, for an order that names none */
    public function for(OrderSnapshot $order, Connection $connection, ?string $method = null): string
    {
        $method = $order->paymentMethod?->code ?? $method;
        $keys = array_values(array_unique(array_filter([$method, 'default'], static fn ($key) => $key !== null && $key !== '')));
        $mapped = $this->mappings->first(MappingDomains::TRIGGER, $keys, $connection)['value'] ?? null;

        if (is_string($mapped) && in_array($mapped, MappingDomains::ALL[MappingDomains::TRIGGER], true)) {
            return $mapped;
        }

        return (string) Settings::get($connection, $this->package, 'invoice.trigger', self::ON_PAYMENT);
    }
}
