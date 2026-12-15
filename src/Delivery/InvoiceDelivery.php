<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Delivery;

use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Http\OutcomeMapper;
use Elcreator\aZoho\Invoices\InvoiceDocuments;
use Elcreator\aZoho\Invoices\InvoiceExporter;
use Elcreator\aZoho\Invoices\InvoiceTrigger;
use Elcreator\aZoho\Orders\OrderSource;
use Elcreator\aZoho\Routing\ConnectionRouter;

/**
 * What an event does to the invoices of one connection (§9.2, §14.1). The event only says which
 * order; the order is always read from the shop. An order another connection takes is skipped.
 */
final class InvoiceDelivery
{
    public function __construct(
        private readonly ZohoConnections $connections,
        private readonly OrderSource $orders,
        private readonly ConnectionRouter $router,
        private readonly InvoiceTrigger $trigger,
        private readonly InvoiceExporter $exporter,
        private readonly OutcomeMapper $outcomes = new OutcomeMapper(),
    ) {
    }

    /** `OrderCreated` invoices an `on_order` order; `OrderUpdated` goes to the invoice there is. */
    public function order(string $connectionId, IntegrationEvent $event): DeliveryOutcome
    {
        $created = $event->event_type === OrdersSubscriber::CREATED;

        if ($event->source === InvoiceDocuments::SOURCE || $event->source_entity_type !== 'order') {
            return self::skipped('not_an_order');
        }

        // Orders aFina imports when it is installed are history, not new orders to invoice.
        if ($created && ($event->payload['backfill'] ?? false) === true) {
            return self::skipped('backfill');
        }

        return $this->run($connectionId, [[$event->source, $event->source_entity_id]], fn (OrderSnapshot $order, Connection $connection): array => match (true) {
            !$created => $this->exporter->orderChanged($order, $connection, $event),
            $this->trigger->for($order, $connection) !== InvoiceTrigger::ON_ORDER => ['skipped' => 'trigger', 'order' => $order->localId],
            default => $this->exporter->export($order, $connection, InvoiceTrigger::ON_ORDER, null, $event),
        });
    }

    /** `PaymentCaptured` invoices the `on_payment` orders its money belongs to. */
    public function payment(string $connectionId, IntegrationEvent $event): DeliveryOutcome
    {
        if ($event->source === InvoiceDocuments::SOURCE) {
            return self::skipped('own_event');
        }

        // A capture a provider imports later is history, as are the orders aFina imports.
        if (($event->payload['backfill'] ?? false) === true) {
            return self::skipped('backfill');
        }

        $orders = [];

        foreach ((array) ($event->payload['allocations'] ?? []) as $allocation) {
            $id = is_array($allocation) ? (string) ($allocation['order_local_id'] ?? '') : '';

            if ($id !== '') {
                $orders[$allocation['commerce_source'] . "\n" . $id] = [(string) $allocation['commerce_source'], $id];
            }
        }

        $method = is_string($event->payload['method_code'] ?? null) ? $event->payload['method_code'] : null;
        $paidAt = Timestamp::parse((string) ($event->payload['captured_at'] ?? $event->occurred_at)) ?? Timestamp::parse($event->occurred_at);

        return $orders === [] ? self::skipped('no_order') : $this->run($connectionId, array_values($orders),
            fn (OrderSnapshot $order, Connection $connection): array => $this->trigger->for($order, $connection, $method) !== InvoiceTrigger::ON_PAYMENT
                ? ['skipped' => 'trigger', 'order' => $order->localId]
                : $this->exporter->export($order, $connection, InvoiceTrigger::ON_PAYMENT, $paidAt, $event));
    }

    /**
     * Each order on its own: one that waits or fails does not hold back the others, which are found
     * done when the delivery runs again.
     *
     * @param list<array{0: string, 1: string}> $orders source and local id
     * @param \Closure(OrderSnapshot, Connection): array<string, mixed> $export
     */
    private function run(string $connectionId, array $orders, \Closure $export): DeliveryOutcome
    {
        $connection = $this->connections->get($connectionId);

        if ($connection->status() !== 'active') {
            return DeliveryOutcome::wait(DeliveryOutcome::INACTIVE, 'AZOHO_AUTH_NOT_CONNECTED: the Zoho connection is not active.', OutcomeMapper::AUTH_WAIT_SECONDS);
        }

        $receipts = [];
        $failures = [];

        foreach ($orders as [$source, $id]) {
            try {
                $order = $this->orders->get($id);

                $receipts[] = match (true) {
                    $order->source !== $source => ['skipped' => 'other_source', 'order' => $id],
                    $order->environment !== $connection->environment() => ['skipped' => 'other_environment', 'order' => $id],
                    $this->router->forOrder($order)->id() !== $connection->id() => ['skipped' => 'routed_elsewhere', 'order' => $id],
                    default => $export($order, $connection),
                };
            } catch (NotFoundException) {
                $receipts[] = ['skipped' => 'order_not_found', 'order' => $id];
            } catch (\Throwable $e) {
                $failures[] = $this->outcomes->map($e, null, [Consumers::mappingSubject($connection->environment()), ['source' => $source, 'entity_type' => 'order', 'entity_id' => $id]]);
            }
        }

        return self::combine($failures) ?? DeliveryOutcome::succeeded(count($receipts) === 1 ? $receipts[0] : ['orders' => $receipts]);
    }

    /**
     * One outcome for the orders that did not end: every run takes all of them again, so the delivery ends as
     * refused only once no order is left that may still succeed.
     *
     * @param list<DeliveryOutcome> $failures
     */
    private static function combine(array $failures): ?DeliveryOutcome
    {
        foreach ([static fn (DeliveryOutcome $o) => $o->kind === DeliveryOutcome::RETRY && !$o->waits, static fn (DeliveryOutcome $o) => $o->waits] as $first) {
            if (($found = array_values(array_filter($failures, $first))) !== []) {
                return $found[0];
            }
        }

        $parked = array_values(array_filter($failures, static fn (DeliveryOutcome $o) => $o->kind === DeliveryOutcome::PARKED));

        if ($parked === []) {
            return $failures[0] ?? null;
        }

        // Any of the orders being corrected wakes it.
        $subjects = array_map(static fn (Subject $s) => $s->toArray(), array_merge(...array_map(static fn (DeliveryOutcome $o) => $o->wakeOn, $parked)));

        return DeliveryOutcome::park($parked[0]->code, $parked[0]->error, $subjects, remedy: $parked[0]->remedy);
    }

    private static function skipped(string $reason): DeliveryOutcome
    {
        return DeliveryOutcome::succeeded(['skipped' => $reason]);
    }
}
