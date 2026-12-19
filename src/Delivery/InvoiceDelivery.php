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
use Elcreator\aZoho\Exceptions\DeferredException;
use Elcreator\aZoho\Exceptions\PolicyException;
use Elcreator\aZoho\Http\OutcomeMapper;
use Elcreator\aZoho\Invoices\InvoiceCanceller;
use Elcreator\aZoho\Invoices\InvoiceDocuments;
use Elcreator\aZoho\Invoices\InvoiceExporter;
use Elcreator\aZoho\Invoices\InvoiceTrigger;
use Elcreator\aZoho\Orders\OrderJournal;
use Elcreator\aZoho\Orders\OrderSource;
use Elcreator\aZoho\Payments\PaymentExporter;
use Elcreator\aZoho\Payments\PaymentRows;
use Elcreator\aZoho\Refunds\RefundExporter;
use Elcreator\aZoho\Routing\ConnectionRouter;

/**
 * What an event does to the invoices, payments and credit notes of one connection (§9.2, §14.1, §16, §17). The event only says which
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
        private readonly PaymentExporter $payments,
        private readonly RefundExporter $refunds,
        private readonly InvoiceCanceller $canceller,
        private readonly OrderJournal $journal = new OrderJournal(),
        private readonly OutcomeMapper $outcomes = new OutcomeMapper(),
    ) {
    }

    /** `OrderCreated` invoices an `on_order` order; `OrderUpdated` goes to the invoice there is, which a cancellation voids. */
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
            // A deleted order voids nothing, also one that was cancelled first.
            $order->status === InvoiceCanceller::CANCELLED && !$order->deleted => $this->cancelled($order, $connection, $event),
            !$created => $this->changed($order, $connection, $event),
            $this->trigger->for($order, $connection) !== InvoiceTrigger::ON_ORDER => ['skipped' => 'trigger', 'order' => $order->localId],
            default => $this->exporter->export($order, $connection, InvoiceTrigger::ON_ORDER, null, $event),
        });
    }

    /** A person asked for the order: its invoice is made, or brought up to date, with the same keys an event has. A new one stays a draft. */
    public function push(string $connectionId, string $source, string $orderId): DeliveryOutcome
    {
        return $this->run($connectionId, [[$source, $orderId]], fn (OrderSnapshot $order, Connection $connection): array => $this->exporter->export($order, $connection, InvoiceTrigger::MANUAL));
    }

    /**
     * Only the event that cancelled the order acts on the invoice. Any other change of a cancelled order is skipped, so
     * editing old orders voids nothing.
     *
     * @return array<string, mixed>
     */
    private function cancelled(OrderSnapshot $order, Connection $connection, IntegrationEvent $event): array
    {
        ['before' => $before, 'after' => $after] = $this->journal->statuses($event);
        // Nothing else looks at a cancelled order again.
        $this->exporter->accepted($order, $connection);

        return $before === InvoiceCanceller::CANCELLED || ($after !== null && $after !== InvoiceCanceller::CANCELLED)
            ? ['skipped' => InvoiceExporter::SKIPPED_STATUS, 'order' => $order->localId]
            : $this->canceller->cancel($order, $connection, $event, $before !== null && $after !== null);
    }

    /** @return array<string, mixed> */
    private function changed(OrderSnapshot $order, Connection $connection, IntegrationEvent $event): array
    {
        if (InvoiceExporter::exportable($order)) {
            ['before' => $before, 'after' => $after] = $this->journal->statuses($event);

            if ($before === InvoiceCanceller::CANCELLED && $after !== InvoiceCanceller::CANCELLED) {
                $this->canceller->reinstated($order, $connection);
            }
        }

        return $this->exporter->orderChanged($order, $connection, $event);
    }

    /** `PaymentCaptured` invoices the `on_payment` orders its money belongs to, then records the money on their invoices. */
    public function payment(string $connectionId, IntegrationEvent $event): DeliveryOutcome
    {
        if ($event->source === InvoiceDocuments::SOURCE) {
            return self::skipped('own_event');
        }

        // A capture a provider imports later is history, as are the orders aFina imports.
        if (($event->payload['backfill'] ?? false) === true) {
            return self::skipped('backfill');
        }

        $orders = self::orders($event);
        $method = is_string($event->payload['method_code'] ?? null) ? $event->payload['method_code'] : null;
        $paidAt = Timestamp::parse((string) ($event->payload['captured_at'] ?? $event->occurred_at)) ?? Timestamp::parse($event->occurred_at);

        return $orders === [] ? self::skipped('no_order') : $this->run($connectionId, $orders,
            fn (OrderSnapshot $order, Connection $connection): array => $this->trigger->for($order, $connection, $method) !== InvoiceTrigger::ON_PAYMENT
                ? ['skipped' => 'trigger', 'order' => $order->localId]
                : $this->exporter->export($order, $connection, InvoiceTrigger::ON_PAYMENT, $paidAt, $event),
            // Money entered or collected in Zoho is there already; only its order needs an invoice. A policy of the site may hide the provider.
            ($event->payload['provider'] ?? null) === ZohoConnections::PROVIDER || PaymentRows::imported($event->source_entity_id) ? null : $event);
    }

    /** `PaymentRefunded` corrects the invoice of every order it returns money of with a credit note. It never invoices an order. */
    public function refund(string $connectionId, IntegrationEvent $event): DeliveryOutcome
    {
        $orders = self::orders($event);
        $skipped = match (true) {
            $event->source === InvoiceDocuments::SOURCE => 'own_event',
            ($event->payload['backfill'] ?? false) === true => 'backfill',
            !$this->refunds->enabled($this->connections->get($connectionId)) => 'refund_export_off',
            // Zoho does not know of a refund the shop made of a payment entered there.
            ($event->payload['provider'] ?? null) === ZohoConnections::PROVIDER && !PaymentRows::imported($event->source_entity_id) => 'collected_by_zoho',
            $orders === [] => 'no_order',
            default => null,
        };

        return $skipped !== null ? self::skipped($skipped)
            : $this->run($connectionId, $orders, fn (OrderSnapshot $order, Connection $connection): array => $this->refunds->record($connection, $event, $order));
    }

    /** @return list<array{0: string, 1: string}> source and local id of the orders of a payment event */
    private static function orders(IntegrationEvent $event): array
    {
        $orders = [];

        foreach ((array) ($event->payload['allocations'] ?? []) as $allocation) {
            $id = is_array($allocation) ? (string) ($allocation['order_local_id'] ?? '') : '';

            if ($id !== '') {
                $orders[$allocation['commerce_source'] . "\n" . $id] = [(string) $allocation['commerce_source'], $id];
            }
        }

        return array_values($orders);
    }

    /**
     * Each order on its own: one that waits or fails does not hold back the others, which are found
     * done when the delivery runs again.
     *
     * @param list<array{0: string, 1: string}> $orders source and local id
     * @param \Closure(OrderSnapshot, Connection): array<string, mixed> $export
     * @param IntegrationEvent|null $payment the capture to record once every order is done
     */
    private function run(string $connectionId, array $orders, \Closure $export, ?IntegrationEvent $payment = null): DeliveryOutcome
    {
        $connection = $this->connections->get($connectionId);

        if ($connection->status() !== 'active') {
            return DeliveryOutcome::wait(DeliveryOutcome::INACTIVE, 'AZOHO_AUTH_NOT_CONNECTED: the Zoho connection is not active.', OutcomeMapper::AUTH_WAIT_SECONDS);
        }

        $payment = $payment !== null && $this->payments->enabled($connection) ? $payment : null;

        if ($payment !== null && ($held = $this->heldCustomer($connection, $payment, $orders)) !== null) {
            return $held;
        }

        $receipts = [];
        $failures = [];
        $mine = [];

        foreach ($orders as [$source, $id]) {
            try {
                $order = $this->orders->get($id);
                $skipped = $this->notMine($order, $source, $connection);
                $receipts[] = $skipped ?? $export($order, $connection);

                if ($skipped === null) {
                    $mine[] = $order;
                }
            } catch (NotFoundException) {
                $receipts[] = ['skipped' => 'order_not_found', 'order' => $id];
            } catch (\Throwable $e) {
                $wakeOn = [Consumers::mappingSubject($connection->environment()), ['source' => $source, 'entity_type' => 'order', 'entity_id' => $id]];
                $failures[] = $this->outcomes->map($e, null, $e instanceof DeferredException && $e->subject !== null ? [...$wakeOn, $e->subject] : $wakeOn,
                    $this->payments->deadline($connection));
            }
        }

        $failed = self::combine($failures);

        if ($failed !== null) {
            return $failed;
        }

        $done = static fn (array $receipts): array => count($receipts) === 1 ? $receipts[0] : ['orders' => $receipts];

        return $payment === null || $mine === [] ? DeliveryOutcome::succeeded($done($receipts))
            : $this->recordPayment($connection, $payment, $mine, $receipts, $done);
    }

    /** @return array{skipped: string, order: string}|null why this connection does not take the order */
    private function notMine(OrderSnapshot $order, string $source, Connection $connection): ?array
    {
        $why = match (true) {
            $order->source !== $source => 'other_source',
            $order->environment !== $connection->environment() => 'other_environment',
            $this->router->forOrder($order)->id() !== $connection->id() => 'routed_elsewhere',
            default => null,
        };

        return $why === null ? null : ['skipped' => $why, 'order' => $order->localId];
    }

    /**
     * Before the export of the first order may send its draft: the invoice of none of them may belong to somebody else.
     *
     * @param list<array{0: string, 1: string}> $orders source and local id
     */
    private function heldCustomer(Connection $connection, IntegrationEvent $payment, array $orders): ?DeliveryOutcome
    {
        $mine = [];

        foreach ($orders as [$source, $id]) {
            try {
                $order = $this->orders->get($id);
                $this->notMine($order, $source, $connection) !== null || $mine[] = $order;
            } catch (\Throwable) {
                // The export tells what is wrong with the order.
            }
        }

        try {
            $this->payments->assertCustomers($connection, $payment, $mine);

            return null;
        } catch (\Throwable $e) {
            return $this->outcomes->map($e, null, self::paymentWakes($connection, $mine), $this->payments->deadline($connection));
        }
    }

    /**
     * @param list<OrderSnapshot> $orders
     * @return list<array{source: string, entity_type: string, entity_id: string}>
     */
    private static function paymentWakes(Connection $connection, array $orders): array
    {
        return [Consumers::mappingSubject($connection->environment()),
            ...array_map(static fn (OrderSnapshot $order) => ['source' => $order->source, 'entity_type' => 'order', 'entity_id' => $order->localId], $orders)];
    }

    /**
     * @param list<OrderSnapshot> $orders the orders of the payment this connection takes
     * @param list<array<string, mixed>> $receipts one per order of the payment
     * @param \Closure(list<array<string, mixed>>): array<string, mixed> $done
     */
    private function recordPayment(Connection $connection, IntegrationEvent $payment, array $orders, array $receipts, \Closure $done): DeliveryOutcome
    {
        try {
            // A cancelled order never gets an invoice, so its money has nothing to wait for and its share is left out; one on the way counts.
            $invoiced = array_filter($orders, fn (OrderSnapshot $order) => InvoiceExporter::exportable($order) || $this->exporter->adoptLost($order, $connection) !== null);

            if ($invoiced === []) {
                return DeliveryOutcome::succeeded($done($receipts));
            }

            if (count($orders) !== count($receipts)) {
                throw new PolicyException(PolicyException::SPLIT_PAYMENT, 'The payment also covers orders this Zoho connection does not take.');
            }

            $recorded = $this->payments->record($connection, $payment, array_values($invoiced), array_values(array_diff_key($orders, $invoiced)));
        } catch (\Throwable $e) {
            $wakeOn = self::paymentWakes($connection, $orders);

            // Only the missing invoice: this run tells of every one it exported, so waiting for such would wake it again and again.
            if ($e instanceof DeferredException && $e->subject !== null) {
                $wakeOn[] = $e->subject;
            }

            return $this->outcomes->map($e, null, $wakeOn, $this->payments->deadline($connection));
        }

        // As the invoices are now, with the payment on them.
        $receipts = array_map(fn (OrderSnapshot $order, array $receipt) => $this->exporter->describe($order, $connection) ?? $receipt, $orders, $receipts);

        return DeliveryOutcome::succeeded($done($receipts) + ['payment' => $recorded]);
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

        // aFina ends the whole delivery at one deadline: the latest, or only its own limit when an order has none.
        $deadlines = array_map(static fn (DeliveryOutcome $o) => $o->until, $parked);

        $wakes = array_filter(array_map(static fn (DeliveryOutcome $o) => $o->wakeAt, $parked));

        return DeliveryOutcome::park($parked[0]->code, $parked[0]->error, $subjects, in_array(null, $deadlines, true) ? null : max($deadlines), $parked[0]->remedy,
            $wakes === [] ? null : min($wakes));
    }

    private static function skipped(string $reason): DeliveryOutcome
    {
        return DeliveryOutcome::succeeded(['skipped' => $reason]);
    }
}
