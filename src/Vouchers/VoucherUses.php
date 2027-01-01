<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Vouchers;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Delivery\DeliveryFilter;
use Elcreator\aFina\Delivery\DeliveryQueries;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Finance\Internal\CaptureTreatment;
use Elcreator\aFina\Finance\Payments\PaymentQueries;
use Elcreator\aFina\Finance\Payments\PaymentRecord;
use Elcreator\aZoho\Delivery\PaymentsSubscriber;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Mappings\Mappings;
use Elcreator\aZoho\Payments\PaymentExporter;
use Illuminate\Container\Container;

/**
 * How the gift cards that paid an order are treated (aFina's `PaymentCaptured.treatment`). The capture that makes an invoice is
 * often not the one of the card, so all payments of the order are read: the amounts from aFina's payments, the treatment from
 * the payment deliveries of the connection. A treatment that is not known is never guessed: a person decides it for that one
 * payment (`azoho.voucher_treatment`).
 */
final class VoucherUses
{
    public const SINGLE_PURPOSE = 'single_purpose';
    public const MULTI_PURPOSE = 'multi_purpose';
    public const PROMOTIONAL = 'promotional';
    public const CUSTOMER_CREDIT = 'customer_credit';
    public const UNKNOWN = 'unknown';

    /** What a person can decide for a payment. */
    public const DECISIONS = [self::MULTI_PURPOSE, self::SINGLE_PURPOSE, self::PROMOTIONAL, self::CUSTOMER_CREDIT];

    /** aFina's internal payment source of gift cards, and the method code of their payments. */
    public const SOURCE = 'giftcard';

    public function __construct(private readonly Mappings $mappings)
    {
    }

    /** The cards in use now: an amount that went back onto its card counts no more. */
    public function ofOrder(OrderSnapshot $order, Connection $connection): OrderVouchers
    {
        // An aFina before 0.1.85 carries no treatment: every card is a plain payment.
        if (!class_exists(CaptureTreatment::class)) {
            return new OrderVouchers();
        }

        // Only a payment source inside the shop, which has no connection, gives a treatment.
        $payments = array_filter(self::payments($order, $connection->environment()),
            static fn (PaymentRecord $payment) => $payment->connectionId === '' && $payment->capturedMinor > $payment->refundedMinor);
        $captures = $this->captures($connection, array_values(array_map(static fn (PaymentRecord $payment) => $payment->id, $payments)));
        $uses = $unknown = $foreign = [];

        foreach ($payments as $payment) {
            // No delivery: captured before the connection exported, and a plain payment as before.
            $treatment = array_key_exists($payment->id, $captures) ? $this->treatment($connection, $payment->id, $captures[$payment->id]) : null;

            // First: deciding the treatment of such a card would not help.
            if ($treatment !== null && strcasecmp($payment->currency, $order->currency) !== 0) {
                $foreign[] = $payment->id;
            } elseif ($treatment === self::UNKNOWN) {
                $unknown[] = $payment->id;
            } elseif (in_array($treatment, [self::PROMOTIONAL, self::SINGLE_PURPOSE], true)) {
                $uses[$payment->id] = ['treatment' => $treatment, 'amount_minor' => $payment->capturedMinor - $payment->refundedMinor];
            }
        }

        ksort($uses);

        return new OrderVouchers($uses, $unknown, $foreign);
    }

    /** @param list<OrderSnapshot> $orders those a capture or refund is about: whether one has another currency than its money */
    public static function foreign(IntegrationEvent $event, array $orders): bool
    {
        $currency = PaymentExporter::amount($event)->currency;

        return array_filter($orders, static fn (OrderSnapshot $order) => strcasecmp($order->currency, $currency) !== 0) !== [];
    }

    /** @return string|null the treatment of the payment a capture or refund is about; null for one that is no gift card with a treatment */
    public function ofEvent(Connection $connection, IntegrationEvent $event): ?string
    {
        $payment = $event->source_entity_id;

        if ($event->event_type !== PaymentsSubscriber::REFUNDED) {
            return $this->treatment($connection, $payment, $event->payload);
        }

        // A refund carries no treatment: its capture does.
        if ($payment === '' || !class_exists(CaptureTreatment::class)) {
            return null;
        }

        $captures = $this->captures($connection, [$payment]);

        return array_key_exists($payment, $captures) ? $this->treatment($connection, $payment, $captures[$payment]) : null;
    }

    /** @param array<string, mixed>|null $capture as the consumer sees it; null when that cannot be read */
    private function treatment(Connection $connection, string $payment, ?array $capture): ?string
    {
        if ($capture !== null && !array_key_exists('treatment', $capture)) {
            return null;
        }

        $given = is_array($capture['treatment'] ?? null) ? $capture['treatment'] : [];
        $role = $given['role'] ?? null;
        $kind = $given['voucher_treatment'] ?? null;

        // Anything else, such as members a policy of the site hides, is not known.
        if (($role === 'discount' && $kind === self::PROMOTIONAL) || ($role === 'payment' && in_array($kind, [self::SINGLE_PURPOSE, self::MULTI_PURPOSE, self::CUSTOMER_CREDIT], true))) {
            return $kind;
        }

        $decided = $this->mappings->exact(MappingDomains::VOUCHER_TREATMENT, $payment, $connection->id(), $connection->environment());

        return in_array($decided, self::DECISIONS, true) ? $decided : self::UNKNOWN;
    }

    /** @return array<string, PaymentRecord> every payment of the order by id, newest first */
    public static function payments(OrderSnapshot $order, string $environment): array
    {
        $queries = new PaymentQueries();
        $type = OrderIdentity::of($order)->localType;
        $payments = [];

        for ($offset = 0; ; $offset += PaymentQueries::MAX_LIMIT) {
            $page = $queries->forOrder($order->localId, $environment, $order->source, $type, PaymentQueries::MAX_LIMIT, $offset);

            foreach ($page as $payment) {
                // By id: a payment created meanwhile shifts the pages, and none may count twice.
                $payments[$payment->id] = $payment;
            }

            if (count($page) < PaymentQueries::MAX_LIMIT) {
                return $payments;
            }
        }
    }

    /**
     * @param list<string> $payments
     * @return array<string, array<string, mixed>|null> the newest capture of each payment; no key when the connection got none
     */
    private function captures(Connection $connection, array $payments): array
    {
        $captures = [];

        if ($payments === []) {
            return $captures;
        }

        $app = Container::getInstance();
        $queries = $app->bound(DeliveryQueries::class) ? $app->make(DeliveryQueries::class) : new DeliveryQueries();
        $filter = new DeliveryFilter(PaymentsSubscriber::consumer($connection->id()), eventType: PaymentsSubscriber::CAPTURED, entityType: 'payment', entityIds: $payments, withPayload: true);

        for ($offset = 0; ; $offset += DeliveryQueries::MAX_LIMIT) {
            $page = $queries->list($filter, DeliveryQueries::MAX_LIMIT, $offset);

            foreach ($page as $record) {
                if (!array_key_exists($record->entityId, $captures)) {
                    $captures[$record->entityId] = $record->payload;
                }
            }

            if (count($page) < DeliveryQueries::MAX_LIMIT) {
                return $captures;
            }
        }
    }
}
