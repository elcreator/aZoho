<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Delivery;

use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Commerce\OrderStatusHistoryInterface;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Documents\Corrections\MirroredRefunds;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Contacts\CustomerLinks;
use Elcreator\aZoho\Exceptions\DeferredException;
use Elcreator\aZoho\Exceptions\MappingException;
use Elcreator\aZoho\Exceptions\NotOurOrder;
use Elcreator\aZoho\Exceptions\PolicyException;
use Elcreator\aZoho\Http\OutcomeMapper;
use Elcreator\aZoho\Invoices\InvoiceCanceller;
use Elcreator\aZoho\Invoices\InvoiceDocuments;
use Elcreator\aZoho\Invoices\InvoiceExporter;
use Elcreator\aZoho\Invoices\InvoiceTrigger;
use Elcreator\aZoho\Issuer\OrderClaims;
use Elcreator\aZoho\Orders\OrderSource;
use Elcreator\aZoho\Payments\ExternalMoney;
use Elcreator\aZoho\Payments\PaymentExporter;
use Elcreator\aZoho\Payments\PaymentRows;
use Elcreator\aZoho\Refunds\RefundExporter;
use Elcreator\aZoho\Review\Reviews;
use Elcreator\aZoho\Routing\ConnectionRouter;
use Elcreator\aZoho\Vouchers\VoucherUses;
use Illuminate\Support\Facades\DB;

/**
 * What an event does to the invoices, payments and credit notes of one connection (§9.2, §14.1, §16, §17). The event only says which
 * order; the order is always read from the shop. An order another connection takes is skipped, and so is one aFina gave to
 * another invoicing service, unless Zoho has an invoice of it.
 */
final class InvoiceDelivery
{
    private const ELSEWHERE = 'routed_elsewhere';

    public function __construct(
        private readonly ZohoConnections $connections,
        private readonly OrderSource $orders,
        private readonly ConnectionRouter $router,
        private readonly InvoiceTrigger $trigger,
        private readonly InvoiceExporter $exporter,
        private readonly PaymentExporter $payments,
        private readonly RefundExporter $refunds,
        private readonly InvoiceCanceller $canceller,
        private readonly OrderStatusHistoryInterface $history,
        private readonly OrderClaims $claims,
        private readonly OutcomeMapper $outcomes = new OutcomeMapper(),
        private readonly ?Reviews $reviews = null,
        private readonly ?CustomerLinks $links = null,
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

        $fires = fn (OrderSnapshot $order, Connection $connection): bool => $created && $this->trigger->for($order, $connection) === InvoiceTrigger::ON_ORDER;

        return $this->run($connectionId, [[$event->source, $event->source_entity_id]], fn (OrderSnapshot $order, Connection $connection): array => match (true) {
            // A deleted order voids nothing, also one that was cancelled first.
            $order->status === InvoiceCanceller::CANCELLED && !$order->deleted => $this->cancelled($order, $connection, $event),
            !$created => $this->changed($order, $connection, $event),
            !$fires($order, $connection) => ['skipped' => 'trigger', 'order' => $order->localId],
            default => $this->exporter->export($order, $connection, InvoiceTrigger::ON_ORDER, null, $event),
        }, $fires);
    }

    /**
     * A person asked for the order: its invoice is made, or brought up to date, with the same keys an event has. A new one stays a draft.
     *
     * @param string $actor who asked, such as `manager:5`
     */
    public function push(string $connectionId, string $source, string $orderId, string $actor = ''): DeliveryOutcome
    {
        return $this->run($connectionId, [[$source, $orderId]], fn (OrderSnapshot $order, Connection $connection): array => $this->exporter->export($order, $connection, InvoiceTrigger::MANUAL, actor: $actor),
            static fn (): bool => true, actor: $actor);
    }

    /**
     * Only the event that cancelled the order acts on the invoice. Any other change of a cancelled order is skipped, so
     * editing old orders voids nothing.
     *
     * @return array<string, mixed>
     */
    private function cancelled(OrderSnapshot $order, Connection $connection, IntegrationEvent $event): array
    {
        $change = $this->history->change($event);
        // Nothing else looks at a cancelled order again.
        $this->exporter->accepted($order, $connection);

        return $change->entered([InvoiceCanceller::CANCELLED]) === false
            ? ['skipped' => InvoiceExporter::SKIPPED_STATUS, 'order' => $order->localId]
            : $this->unlessForeign($order, fn (): array => $this->canceller->cancel($order, $connection, $event, $change->entered([InvoiceCanceller::CANCELLED]) === true));
    }

    /** @return array<string, mixed> */
    private function changed(OrderSnapshot $order, Connection $connection, IntegrationEvent $event): array
    {
        if (InvoiceExporter::exportable($order)) {
            $change = $this->history->change($event);

            if ($change->before === InvoiceCanceller::CANCELLED && $change->after !== InvoiceCanceller::CANCELLED) {
                $this->claims->refuseForeign($order);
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

        $fires = fn (OrderSnapshot $order, Connection $connection): bool => $this->trigger->for($order, $connection, $method) === InvoiceTrigger::ON_PAYMENT;

        return $orders === [] ? self::skipped('no_order') : $this->run($connectionId, $orders,
            fn (OrderSnapshot $order, Connection $connection): array => $fires($order, $connection) ? $this->exporter->export($order, $connection, InvoiceTrigger::ON_PAYMENT, $paidAt, $event)
                : $this->unlessForeign($order, static fn (): array => ['skipped' => 'trigger', 'order' => $order->localId]),
            $fires,
            // Money entered or collected in Zoho is there already; only its order needs an invoice. A policy of the site may hide the provider.
            ($event->payload['provider'] ?? null) === ZohoConnections::PROVIDER || PaymentRows::imported($event->source_entity_id)
                || !ExternalMoney::mayExport($connectionId, $event->source_entity_id) ? null : $event);
    }

    /**
     * Whether the refund of the event only takes money out of aFina that an accounting service took away already: nothing was sold back, so no
     * credit note is due. An aFina before 0.1.96 cannot tell.
     */
    public static function mirrored(IntegrationEvent $event): bool
    {
        return class_exists(MirroredRefunds::class) && (new MirroredRefunds())->follows($event);
    }

    /** Whether the payment of the event was entered in Zoho and recorded from there, also when a person chose its order in aFina. */
    private static function imported(string $connectionId, IntegrationEvent $event): bool
    {
        return PaymentRows::imported($event->source_entity_id) || ExternalMoney::adoptedFrom($connectionId, $event->source_entity_id);
    }

    /**
     * `PaymentRefunded` corrects the invoice of every order it returns money of with a credit note, or leaves that to the accountant.
     * It never invoices an order.
     */
    public function refund(string $connectionId, IntegrationEvent $event): DeliveryOutcome
    {
        $orders = self::orders($event);

        if ($event->source === 'afina' && ($event->payload['backfill'] ?? false) !== true && class_exists(MirroredRefunds::class) && !MirroredRefunds::installed(DB::connection())) {
            return $this->outcomes->map(new DeferredException(DeferredException::REFUND_AFINA_NOT_MIGRATED, "aFina's migrations have not run, so it cannot tell whether the refund needs a credit note.",
                retryAt: $this->payments->migrationRetryAt()), null, [['source' => 'afina', 'entity_type' => 'payment', 'entity_id' => $event->source_entity_id]]);
        }

        $skipped = match (true) {
            $event->source === InvoiceDocuments::SOURCE => 'own_event',
            ($event->payload['backfill'] ?? false) === true => 'backfill',
            // Before the next one: RefundBacklog takes up later what was skipped because the export was off.
            self::mirrored($event) => 'follows_accounting_service',
            $this->refunds->mode($this->connections->get($connectionId)) === RefundExporter::OFF => 'refund_export_off',
            // Zoho does not know of a refund the shop made of a payment entered there.
            ($event->payload['provider'] ?? null) === ZohoConnections::PROVIDER && !self::imported($connectionId, $event) => 'collected_by_zoho',
            $orders === [] => 'no_order',
            default => null,
        };

        return $skipped !== null ? self::skipped($skipped)
            : $this->run($connectionId, $orders, fn (OrderSnapshot $order, Connection $connection): array => $this->unlessForeign($order, function () use ($connection, $event, $order): array {
                $voucher = $this->payments->voucher($connection, $event);
                $voucher === null || $this->payments->assertVoucher($event, $voucher, [$order]);

                // Nobody paid the discount, so nothing of the invoice is given back with it.
                return $voucher === VoucherUses::PROMOTIONAL ? ['skipped' => 'voucher_discount', 'order' => $order->localId] : $this->refunds->record($connection, $event, $order);
            }));
    }

    /**
     * Work that is no reason to choose the service of an order. Whenever it ends without an invoice in Zoho for an order of another
     * service, aFina is told so, and runs the delivery again when the order is given to Zoho.
     *
     * @param \Closure(): array<string, mixed> $work
     * @return array<string, mixed>
     * @throws NotOurOrder
     */
    private function unlessForeign(OrderSnapshot $order, \Closure $work): array
    {
        $this->claims->refuseForeign($order);
        $receipt = $work();

        // A create without an answer was looked up meanwhile, and there is no invoice.
        if (isset($receipt['skipped'])) {
            $this->claims->refuseForeign($order);
        }

        return $receipt;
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
     * @param (\Closure(OrderSnapshot, Connection): bool)|null $fires whether this is when the order gets its invoice
     * @param IntegrationEvent|null $payment the capture to record once every order is done
     * @param string $actor who asked for it by hand
     */
    private function run(string $connectionId, array $orders, \Closure $export, ?\Closure $fires = null, ?IntegrationEvent $payment = null, string $actor = ''): DeliveryOutcome
    {
        $connection = $this->connections->get($connectionId);

        if ($connection->status() !== 'active') {
            return $this->inactive($connection, $orders, $fires, $actor);
        }

        // A gift card may change the invoice also when payments are not exported.
        $voucher = $payment === null ? null : $this->payments->voucher($connection, $payment);
        $payment = $payment !== null && ($voucher !== null || $this->payments->enabled($connection)) ? $payment : null;

        if ($payment !== null && ($held = $this->held($connection, $payment, $orders, $voucher)) !== null) {
            return $held;
        }

        $receipts = [];
        $failures = [];
        $mine = [];
        $foreign = [];
        $elsewhere = [];

        foreach ($orders as $at => [$source, $id]) {
            $order = null;

            try {
                $order = $this->orders->get($id);
                $skipped = $this->notMine($order, $source, $connection, $fires, $actor);

                if ($payment !== null && count($orders) > 1 && ($skipped['skipped'] ?? null) === self::ELSEWHERE) {
                    $this->assertOfZoho($order, $fires);
                    $elsewhere[] = $order;
                }

                $receipts[$at] = $skipped ?? $export($order, $connection);

                if ($skipped === null) {
                    $mine[$at] = $order;
                }
            } catch (NotFoundException) {
                $receipts[$at] = ['skipped' => 'order_not_found', 'order' => $id];
            } catch (\Throwable $e) {
                if ($e instanceof NotOurOrder && !$e->undecided()) {
                    $receipts[$at] = self::foreign($e, $id);
                    $foreign[] = $order;

                    continue;
                }

                $this->links?->ask($connection, $e);
                $wakeOn = [Consumers::mappingSubject($connection->environment()), ['source' => $source, 'entity_type' => 'order', 'entity_id' => $id]];
                $failures[] = $this->outcomes->map($e, null, $e instanceof DeferredException ? [...$wakeOn, ...self::invoiceWakes($e, [$order])] : $wakeOn,
                    $this->payments->deadline($connection));
            }
        }

        $failed = self::combine($failures);

        if ($failed !== null) {
            return $failed;
        }

        return $payment === null || $mine === [] ? DeliveryOutcome::succeeded(self::receipt($receipts))
            : $this->recordPayment($connection, $payment, $mine, $foreign, $elsewhere, $receipts);
    }

    /**
     * @return array{skipped: string, order: string}|null why this connection does not take the order
     * @throws NotOurOrder also instead of waiting for a route or a connection
     */
    private function notMine(OrderSnapshot $order, string $source, Connection $connection, ?\Closure $fires = null, string $actor = ''): ?array
    {
        try {
            $why = match (true) {
                $order->source !== $source => 'other_source',
                $order->environment !== $connection->environment() => 'other_environment',
                $this->router->forOrder($order)->id() !== $connection->id() => self::ELSEWHERE,
                default => null,
            };
        } catch (MappingException $e) {
            $this->assertOurs($order, $connection, $fires, $actor);

            throw $e;
        }

        return $why === null ? null : ['skipped' => $why, 'order' => $order->localId];
    }

    /**
     * One order of a payment for several, which the routes lead to another connection: that stops the whole payment, unless another
     * service has the order or gets it now.
     *
     * @throws NotOurOrder
     */
    private function assertOfZoho(OrderSnapshot $order, ?\Closure $fires): void
    {
        $routed = $this->router->forOrder($order);
        $expected = $this->claims->expected($order);

        if ($expected !== null && !$expected->undecided() && $fires !== null && InvoiceExporter::exportable($order) && $fires($order, $routed)) {
            $this->claims->claim($order, $routed);
        }

        $this->claims->refuseForeign($order);
    }

    /**
     * Before the delivery waits for a connection: only an order of Zoho waits for it, and nobody else's holds up the others.
     *
     * @throws NotOurOrder
     */
    private function assertOurs(OrderSnapshot $order, Connection $connection, ?\Closure $fires, string $actor): void
    {
        $routed = $this->router->fit($order)->connection;

        if ($fires !== null && InvoiceExporter::exportable($order) && ($routed === null || $routed->id() === $connection->id()) && !$this->claims->held($order) && $fires($order, $connection)) {
            $this->claims->claim($order, $routed, $actor);
        }

        $this->claims->refuseForeign($order, $actor);
    }

    /** @param list<array{0: string, 1: string}> $orders source and local id */
    private function inactive(Connection $connection, array $orders, ?\Closure $fires, string $actor): DeliveryOutcome
    {
        $receipts = [];
        $undecided = [];

        foreach ($orders as [$source, $id]) {
            try {
                $order = $this->orders->get($id);
                $order->source !== $source || $order->environment !== $connection->environment() || $this->assertOurs($order, $connection, $fires, $actor);
            } catch (NotOurOrder $e) {
                $e->undecided() ? $undecided[] = $this->outcomes->map($e) : $receipts[] = self::foreign($e, $id);

                continue;
            } catch (\Throwable) {
                // Looked at again once the connection is back.
            }

            return DeliveryOutcome::wait(DeliveryOutcome::INACTIVE, 'AZOHO_AUTH_NOT_CONNECTED: the Zoho connection is not active.', OutcomeMapper::AUTH_WAIT_SECONDS);
        }

        return self::combine($undecided) ?? DeliveryOutcome::succeeded(self::receipt($receipts));
    }

    /** @return array<string, mixed> aFina's receipt for an order of another service */
    private static function foreign(NotOurOrder $e, string $order): array
    {
        return (array) $e->decision->outcome()?->receipt + ['order' => $order];
    }

    /**
     * @param list<array<string, mixed>> $receipts one per order
     * @return array<string, mixed>
     */
    private static function receipt(array $receipts): array
    {
        return count($receipts) === 1 ? $receipts[0] : ['orders' => $receipts];
    }

    /**
     * Before the export of the first order may create its invoice or send its draft: the treatment of a gift card must be known, and
     * the invoice of none of the orders may belong to somebody else.
     *
     * @param list<array{0: string, 1: string}> $orders source and local id
     */
    private function held(Connection $connection, IntegrationEvent $payment, array $orders, ?string $voucher): ?DeliveryOutcome
    {
        $mine = [];

        foreach ($orders as [$source, $id]) {
            try {
                $order = $this->orders->get($id);
                $this->notMine($order, $source, $connection) !== null || $this->claims->foreign($order) || $mine[] = $order;
            } catch (\Throwable) {
                // The export tells what is wrong with the order.
            }
        }

        try {
            if ($voucher !== null && array_filter($mine, fn (OrderSnapshot $order) => InvoiceExporter::exportable($order) || $this->exporter->reference($order, $connection) !== null) !== []) {
                $this->askVoucher($connection, $payment, $voucher, $mine);
                $this->payments->assertVoucher($payment, $voucher, $mine);
            }

            if ($this->payments->assertCustomers($connection, $payment, $mine)) {
                $this->links?->agree($connection, array_map(static fn (OrderSnapshot $order) => $order->localId, $mine));
            }

            return null;
        } catch (\Throwable $e) {
            $this->links?->ask($connection, $e);

            return $this->outcomes->map($e, null, self::paymentWakes($connection, $mine), $this->payments->deadline($connection));
        }
    }

    /**
     * Asks a person in aFina's Reviews how the gift card is treated, or closes the question once it is known or no answer would help.
     *
     * @param list<OrderSnapshot> $orders
     */
    private function askVoucher(Connection $connection, IntegrationEvent $payment, string $voucher, array $orders): void
    {
        $known = $voucher !== VoucherUses::UNKNOWN;

        if ($known || VoucherUses::foreign($payment, $orders)) {
            $this->reviews?->settled($connection, Reviews::voucher($payment->source_entity_id),
                $known ? 'The treatment is known.' : 'The card paid in another currency than the order, so no treatment helps.', Reviews::VOUCHER_TREATMENT);

            return;
        }

        $amount = PaymentExporter::amount($payment);
        $this->reviews?->raise($connection, Reviews::VOUCHER_TREATMENT, Reviews::voucher($payment->source_entity_id), [
            'payment_id' => $payment->source_entity_id,
            'order' => implode(', ', array_map(static fn (OrderSnapshot $order) => $order->localId, $orders)),
            'amount' => $amount->toDecimalString() . ' ' . $amount->currency,
            'movement' => is_array($payment->payload['treatment'] ?? null) && is_string($payment->payload['treatment']['movement_ref'] ?? null) ? $payment->payload['treatment']['movement_ref'] : null,
        ]);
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
     * @param array<int, OrderSnapshot> $orders the orders of the payment this connection takes, under the keys of their receipts
     * @param list<OrderSnapshot> $foreign its orders that other services invoice; their share is left out
     * @param list<OrderSnapshot> $elsewhere its orders that go to another Zoho connection, as far as a service is chosen for them
     * @param array<int, array<string, mixed>> $receipts one per order of the payment
     */
    private function recordPayment(Connection $connection, IntegrationEvent $payment, array $orders, array $foreign, array $elsewhere, array $receipts): DeliveryOutcome
    {
        try {
            // A cancelled order never gets an invoice, so its money has nothing to wait for and its share is left out; one on the way counts.
            $invoiced = array_filter($orders, fn (OrderSnapshot $order) => InvoiceExporter::exportable($order) || $this->exporter->adoptLost($order, $connection) !== null);

            if ($invoiced === []) {
                return DeliveryOutcome::succeeded(self::receipt($receipts));
            }

            if (count($orders) + count($foreign) !== count($receipts)) {
                throw new PolicyException(PolicyException::SPLIT_PAYMENT, 'The payment also covers orders this Zoho connection does not take.');
            }

            $checked = !$this->payments->recorded($connection, $payment);
            $recorded = $this->payments->record($connection, $payment, array_values($invoiced), array_values(array_diff_key($orders, $invoiced)), $foreign);
            // The payment was put on these invoices just now, so they are the customer's.
            $checked && !isset($recorded['skipped']) && $this->links?->agree($connection, array_values(array_map(static fn (OrderSnapshot $order) => $order->localId, $invoiced)));
        } catch (\Throwable $e) {
            $this->links?->ask($connection, $e);
            $wakeOn = [...self::paymentWakes($connection, array_values($orders)), ...array_map(OrderClaims::subject(...), $elsewhere)];

            if ($e instanceof DeferredException) {
                array_push($wakeOn, ...self::invoiceWakes($e, array_values($orders)));
            }

            return $this->outcomes->map($e, null, $wakeOn, $this->payments->deadline($connection));
        }

        // As the invoices are now, with the payment on them.
        $receipts = array_filter(array_map(fn (OrderSnapshot $order) => $this->exporter->describe($order, $connection), $orders)) + $receipts;
        ksort($receipts);

        return DeliveryOutcome::succeeded(self::receipt($receipts) + ['payment' => $recorded]);
    }

    /**
     * What ends the wait for an invoice: that one, and the choice of another service. Not every invoice: a run tells of all it exported,
     * so waiting for such would wake it again and again.
     *
     * @param list<OrderSnapshot> $orders
     * @return list<array{source: string, entity_type: string, entity_id: string}>
     */
    private static function invoiceWakes(DeferredException $e, array $orders): array
    {
        return [...array_filter([$e->subject]), ...array_map(OrderClaims::subject(...), $orders)];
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
