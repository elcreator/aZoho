<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Delivery;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Mappings\MappingSaved;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aZoho\Mappings\MappingDomains;
use Illuminate\Contracts\Config\Repository;

/**
 * Registers the consumers of every Zoho connection with `export_enabled` that is not disabled, in
 * every process. A connection without exports has none: what happens meanwhile is not exported
 * later by itself. Each consumer gets the allowlist below unless the site configured a policy for
 * its id; aZoho reads the order from the shop, so no personal data is in the view.
 */
final class Consumers
{
    public const ORDERS_ALLOW = ['/environment', '/backfill'];
    public const PAYMENTS_ALLOW = ['/allocations', '/environment', '/method_code', '/captured_at', '/backfill',
        '/fact_id', '/provider', '/provider_ref', '/amount_minor', '/currency', '/refunded_at', '/lines', '/refund_id',
        '/treatment/role', '/treatment/voucher_treatment', '/treatment/movement_ref'];

    /** @param \Closure(): InvoiceDelivery $delivery */
    public function __construct(private readonly \Closure $delivery)
    {
    }

    /**
     * @param list<Connection> $connections
     * @return list<string> the consumer ids registered
     */
    public function register(SubscriptionRegistry $registry, Repository $config, array $connections): array
    {
        $ids = [];

        foreach ($connections as $connection) {
            if ($connection->status() === 'disabled' || ($connection->config()['export_enabled'] ?? false) !== true) {
                continue;
            }

            foreach ([[new OrdersSubscriber($connection->id(), $this->delivery), self::ORDERS_ALLOW], [new PaymentsSubscriber($connection->id(), $this->delivery), self::PAYMENTS_ALLOW]] as [$subscriber, $allow]) {
                self::allow($config, $subscriber->id(), $allow);
                $registry->register($subscriber, $connection->id(), $connection->environment());
                $ids[] = $subscriber->id();
            }
        }

        return $ids;
    }

    /** The subject a delivery parked on a mapping or setting waits for; no event carries it. */
    public static function mappingSubject(string $environment): array
    {
        return ['source' => 'azoho', 'entity_type' => 'azoho_mapping', 'entity_id' => $environment];
    }

    /** The subject a payment or refund waits for that came before the invoice of its order. */
    public static function invoiceSubject(string $source, string $orderId): array
    {
        $id = $source . '-' . $orderId;

        // aFina takes ids up to 191 characters, and an order id alone may have as many.
        return ['source' => 'azoho', 'entity_type' => 'azoho_order_invoice', 'entity_id' => strlen($id) <= 191 ? $id : hash('sha256', $id)];
    }

    /** A saved aZoho mapping makes the deliveries parked on one run again at once. */
    public static function wakeOnMapping(MappingRepository $mappings, Parking $parking): void
    {
        $mappings->onSaved(static function (MappingSaved $saved) use ($parking): void {
            if (MappingDomains::known($saved->domain)) {
                $parking->wake(self::mappingSubject($saved->environment));
            }
        });
    }

    /**
     * The whole map is written: consumer ids hold slashes and dots, which config keys would split.
     *
     * @param list<string> $allow
     */
    private static function allow(Repository $config, string $consumerId, array $allow): void
    {
        $recipients = (array) $config->get('cms.settings.aFina.minimisation.recipients', []);

        if (!isset($recipients[$consumerId])) {
            $recipients[$consumerId] = ['mode' => Minimiser::ALLOWLIST, 'allow' => $allow, 'mask' => []];
            $config->set('cms.settings.aFina.minimisation.recipients', $recipients);
        }
    }
}
