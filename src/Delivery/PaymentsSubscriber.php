<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Delivery;

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Events\IntegrationEvent;

/**
 * `azoho/<connection>/payments.v1`: the captures and refunds of one connection's orders. One consumer takes both,
 * because aFina then holds a refund back while the capture of the same payment waits or is parked.
 */
final class PaymentsSubscriber implements EventSubscriberInterface
{
    public const CAPTURED = 'PaymentCaptured';
    public const REFUNDED = 'PaymentRefunded';
    public const TYPES = [self::CAPTURED, self::REFUNDED];

    /** @param \Closure(): InvoiceDelivery $delivery built on first use, not at registration */
    public function __construct(private readonly string $connectionId, private readonly \Closure $delivery)
    {
    }

    public function id(): string
    {
        return self::consumer($this->connectionId);
    }

    public static function consumer(string $connectionId): string
    {
        return 'azoho/' . $connectionId . '/payments.v1';
    }

    public function eventTypes(): array
    {
        return self::TYPES;
    }

    public function handle(IntegrationEvent $event): DeliveryOutcome
    {
        $delivery = ($this->delivery)();

        return $event->event_type === self::REFUNDED ? $delivery->refund($this->connectionId, $event) : $delivery->payment($this->connectionId, $event);
    }
}
