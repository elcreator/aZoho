<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Delivery;

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Events\IntegrationEvent;

/** `azoho/<connection>/orders.v1`: new and changed orders of one connection (InvoiceDelivery::order). */
final class OrdersSubscriber implements EventSubscriberInterface
{
    public const CREATED = 'OrderCreated';
    public const TYPES = [self::CREATED, 'OrderUpdated'];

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
        return 'azoho/' . $connectionId . '/orders.v1';
    }

    public function eventTypes(): array
    {
        return self::TYPES;
    }

    public function handle(IntegrationEvent $event): DeliveryOutcome
    {
        return ($this->delivery)()->order($this->connectionId, $event);
    }
}
