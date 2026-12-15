<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Delivery;

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Events\IntegrationEvent;

/** `azoho/<connection>/payments.v1`: the captures of one connection's orders (InvoiceDelivery::payment). */
final class PaymentsSubscriber implements EventSubscriberInterface
{
    public const TYPES = ['PaymentCaptured'];

    /** @param \Closure(): InvoiceDelivery $delivery built on first use, not at registration */
    public function __construct(private readonly string $connectionId, private readonly \Closure $delivery)
    {
    }

    public function id(): string
    {
        return 'azoho/' . $this->connectionId . '/payments.v1';
    }

    public function eventTypes(): array
    {
        return self::TYPES;
    }

    public function handle(IntegrationEvent $event): DeliveryOutcome
    {
        return ($this->delivery)()->payment($this->connectionId, $event);
    }
}
