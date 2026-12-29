<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Invoices;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\References\ExternalReference;
use Elcreator\aZoho\Differences\InvoiceComparison;
use Elcreator\aZoho\Differences\InvoiceLedger;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\ConfigurationException;
use Elcreator\aZoho\Exceptions\DeferredException;
use Elcreator\aZoho\Exceptions\MappingException;
use Elcreator\aZoho\Exceptions\PolicyException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Exceptions\ValidationException;
use Elcreator\aZoho\Http\ZohoClientFactory;
use Elcreator\aZoho\Operations\ZohoOperations;
use Elcreator\aZoho\Refunds\RefundExporter;
use Elcreator\aZoho\Routing\ConnectionRouter;
use Elcreator\aZoho\Support\Decimal;
use Elcreator\aZoho\Support\Settings;

/**
 * Voids the unpaid invoice of a cancelled order (§18). Every run decides by the invoice as Zoho has it then, never by
 * what is stored here; whatever is not plainly unpaid and unchanged waits for a person.
 */
final class InvoiceCanceller
{
    /** The shop status of a cancelled order. */
    public const CANCELLED = 9;

    /** Zoho statuses of a finalized invoice nothing was paid on. */
    private const UNPAID = ['sent', 'viewed', 'overdue', 'unpaid'];
    private const PAID = ['partially_paid', 'paid'];

    /** Shop payment statuses that tell of received money: partially paid, paid, refund requested, refunded, partially refunded, disputed. */
    private const MONEY_RECEIVED = [2, 3, 5, 6, 7, 8];

    private const VOIDING_RETRY_SECONDS = 60;

    /** @param array<string, mixed> $package `cms.settings.aZoho` */
    public function __construct(
        private readonly InvoiceExporter $invoices,
        private readonly InvoiceDocuments $documents,
        private readonly RefundExporter $refunds,
        private readonly ZohoClientFactory $clients,
        private readonly ZohoOperations $operations,
        private readonly InvoiceLedger $ledger,
        private readonly array $package,
    ) {
    }

    /**
     * @param IntegrationEvent $event the cancellation; a second one of the same order is another void
     * @param bool $confirmed whether the event is known to have cancelled the order, and not to report one cancelled long ago
     * @return array<string, mixed> what was done, for the delivery receipt; no personal data
     * @throws AZohoException
     */
    public function cancel(OrderSnapshot $order, Connection $connection, IntegrationEvent $event, bool $confirmed): array
    {
        $reference = $this->invoices->adoptLost($order, $connection);

        if ($reference === null) {
            return ['skipped' => 'no_invoice', 'order' => $order->localId];
        }

        // Makes sure of the stored invoice.
        $this->invoices->describe($order, $connection);
        $row = $this->documents->find($connection, $reference->externalId);
        // Asked before the invoice is read: a run that starts to send the draft later sees the cancelled order.
        $finalizing = $this->invoices->finalizing($order, $connection);
        [$invoice, $seen] = $this->invoices->look($order, $connection, $reference);

        if ($finalizing && ($invoice['status'] ?? null) === InvoiceDocuments::DRAFT) {
            throw new TransientException(TransientException::UNKNOWN, "Zoho invoice {$row->zoho_number} of the cancelled order {$order->localId} is being sent; try again later.",
                context: ['order' => $order->localId, 'invoice_id' => $reference->externalId]);
        }

        if ($invoice === null) {
            $this->documents->status($row, InvoiceDocuments::DELETED);

            return $this->receipt($order, $connection, InvoiceDocuments::DELETED);
        }

        if (($invoice['status'] ?? null) !== InvoiceDocuments::VOID) {
            $this->documents->status($row, (string) ($invoice['status'] ?? $row->status), is_numeric($invoice['balance'] ?? null) ? Decimal::of($invoice['balance']) : null);

            $credited = $this->refunds->credited($connection, $reference->externalId, $invoice);

            if ($credited !== true && $confirmed && $this->creditRest($order, $connection, $event, $reference, $row)) {
                [$invoice, $seen] = $this->invoices->look($order, $connection, $reference);
                $invoice ??= [];
                $credited = $this->refunds->credited($connection, $reference->externalId, $invoice);
            }

            if ($credited === true) {
                return $this->receipt($order, $connection, 'credit_note');
            }

            if ($credited === null) {
                throw new PolicyException(PolicyException::CANCEL_WITH_PAYMENTS, "Zoho invoice {$row->zoho_number} of the cancelled order {$order->localId} has a credit note that is not settled yet.",
                    ['order' => $order->localId, 'invoice_id' => $reference->externalId]);
            }

            $this->assertVoidable($order, $connection, $reference, $row, $invoice, $seen, $confirmed);
        }

        if (!$this->void($order, $connection, $event, $reference, $row, $invoice, $seen)) {
            return ['skipped' => InvoiceExporter::SKIPPED_STATUS, 'order' => $order->localId];
        }

        $this->documents->status($row, InvoiceDocuments::VOID, '0');
        $this->documents->register($connection, $order, $reference, $this->documents->find($connection, $reference->externalId));

        return $this->receipt($order, $connection, InvoiceDocuments::VOID);
    }

    /**
     * Refunds that returned all the money leave the unpaid part of the invoice open; only the cancellation can credit it.
     *
     * @return bool whether a credit note for the rest was settled
     */
    private function creditRest(OrderSnapshot $order, Connection $connection, IntegrationEvent $event, ExternalReference $reference, object $row): bool
    {
        try {
            return $this->refunds->creditRest($connection, $event, $order, $reference->externalId);
        } catch (PolicyException|ValidationException|MappingException|ConfigurationException $e) {
            if ($e->errorCode === PolicyException::CANCEL_MANUAL) {
                throw $e;
            }

            // One code for a cancellation that waits for its credit notes, with the reason in the details.
            throw new PolicyException(PolicyException::CANCEL_WITH_PAYMENTS, "Zoho invoice {$row->zoho_number} of the cancelled order {$order->localId} is not credited to the end: {$e->getMessage()}",
                ['order' => $order->localId, 'invoice_id' => $reference->externalId, 'reason' => $e->errorCode]);
        }
    }

    /**
     * An order taken back from its cancellation: its void invoice is not replaced by a second one.
     *
     * @throws DeferredException ORDER_INVOICE_VOIDING while a void may be on the way
     * @throws PolicyException ORDER_REINSTATED while the invoice is void or deleted in Zoho
     */
    public function reinstated(OrderSnapshot $order, Connection $connection): void
    {
        $reference = $this->invoices->reference($order, $connection);

        if ($reference === null) {
            return;
        }

        $this->invoices->describe($order, $connection);
        $row = $this->documents->find($connection, $reference->externalId);
        $now = $this->clients->clock()->now();
        // Asked before the invoice is read: a void that begins later sees that the order is no longer cancelled.
        $voiding = $row->status !== InvoiceDocuments::VOID && InvoiceDocuments::voidingAfter($row, $now);
        $invoice = $this->invoices->current($connection, $reference->externalId);
        $status = $invoice['status'] ?? InvoiceDocuments::DELETED;
        $this->documents->status($row, $status, $invoice['balance'] ?? null);

        if (in_array($status, [InvoiceDocuments::VOID, InvoiceDocuments::DELETED], true)) {
            throw new PolicyException(PolicyException::ORDER_REINSTATED, "Order {$order->localId} is no longer cancelled, but its Zoho invoice {$row->zoho_number} is "
                . ($invoice === null ? 'deleted' : 'void') . '.', ['order' => $order->localId, 'invoice_id' => $reference->externalId]);
        }

        if ($voiding) {
            throw new DeferredException(DeferredException::ORDER_INVOICE_VOIDING, "The Zoho invoice of order {$order->localId} may still become void.",
                ['order' => $order->localId, 'invoice_id' => $reference->externalId], retryAt: $now->modify('+' . self::VOIDING_RETRY_SECONDS . ' seconds'));
        }
    }

    /**
     * @param object $row the invoice as last stored, before this run
     * @param array<string, mixed> $invoice as Zoho has it now
     * @param InvoiceComparison|null $seen how it compares with the order and with what was exported
     */
    private function assertVoidable(OrderSnapshot $order, Connection $connection, ExternalReference $reference, object $row, array $invoice, ?InvoiceComparison $seen, bool $confirmed): void
    {
        $status = (string) ($invoice['status'] ?? '');
        $label = "Zoho invoice {$row->zoho_number} of the cancelled order {$order->localId}";
        $refuse = static fn (string $code, string $why) => throw new PolicyException($code, "{$label} {$why}.", ['order' => $order->localId, 'invoice_id' => $reference->externalId]);

        if (!in_array($status, [InvoiceDocuments::DRAFT, ...self::UNPAID, ...self::PAID], true)) {
            $refuse(PolicyException::CANCEL_STATUS, $status === '' ? 'has no status' : "has the status {$status}");
        }

        if (in_array($status, self::PAID, true) || self::hasMoney($invoice)) {
            $refuse(PolicyException::CANCEL_WITH_PAYMENTS, 'has payments or credits');
        }

        // Captured, but not in Zoho yet or by design (`payments.export`).
        if (in_array($order->paymentStatus, self::MONEY_RECEIVED, true)) {
            $refuse(PolicyException::CANCEL_WITH_PAYMENTS, 'is unpaid in Zoho, but the shop received money for the order');
        }

        if (!$confirmed) {
            $refuse(PolicyException::CANCEL_UNCONFIRMED, 'is open, and aFina does not tell when the order was cancelled');
        }

        $mode = Settings::get($connection, $this->package, $status === InvoiceDocuments::DRAFT ? 'cancel.draft' : 'cancel.unpaid', 'void');

        if ($mode === 'manual') {
            $refuse(PolicyException::CANCEL_MANUAL, 'is left to you');
        }

        if ($mode !== 'void') {
            throw new ConfigurationException(ConfigurationException::CANCEL_MODE, 'cancel.draft and cancel.unpaid take void or manual.', ['order' => $order->localId]);
        }

        if ($this->changed($order, $connection, $reference, $row, $invoice)) {
            $refuse(PolicyException::CANCEL_CHANGED, 'differs from the order or from what aZoho exported');
        }

        if ($seen?->writable() !== true) {
            $refuse(PolicyException::CANCEL_CHANGED, $seen?->accepted === true ? 'has a difference somebody accepted'
                : ($seen?->refused === null ? 'was changed in Zoho or cannot be compared with the order' : "cannot be compared with the order ({$seen->refused->errorCode})"));
        }
    }

    /** A balance Zoho does not tell counts as money. */
    private static function hasMoney(array $invoice): bool
    {
        if (!is_numeric($invoice['total'] ?? null) || !is_numeric($invoice['balance'] ?? null) || Decimal::cmp(Decimal::of($invoice['total']), Decimal::of($invoice['balance'])) !== 0) {
            return true;
        }

        foreach (['payment_made', 'credits_applied', 'write_off_amount'] as $field) {
            if (is_numeric($invoice[$field] ?? null) && Decimal::cmp(Decimal::of($invoice[$field]), '0') !== 0) {
                return true;
            }
        }

        return false;
    }

    /** Whether the amount, currency, customer or reference is another than aZoho last saw or the order has. */
    private function changed(OrderSnapshot $order, Connection $connection, ExternalReference $reference, object $row, array $invoice): bool
    {
        $total = Decimal::of($invoice['total']);
        $same = static fn (string $now, string $known): bool => $now === '' || $known === '' || $now === $known;

        return Decimal::cmp($total, InvoiceDocuments::exportedTotal($row)) !== 0
            || !$this->invoices->agrees($order, $connection, $total)
            || !$same(strtoupper((string) ($invoice['currency_code'] ?? '')), strtoupper($order->currency))
            || !$same((string) ($invoice['customer_id'] ?? ''), (string) ($reference->metadata['contact_id'] ?? ''))
            || !$same((string) ($invoice['reference_number'] ?? ''), (string) ($reference->metadata['reference'] ?? ''));
    }

    /**
     * @param array<string, mixed> $invoice as Zoho has it now
     * @param InvoiceComparison|null $seen not null unless the invoice is void already
     * @return bool false when the order was taken back meanwhile and nothing was sent
     */
    private function void(OrderSnapshot $order, Connection $connection, IntegrationEvent $event, ExternalReference $reference, object $row, array $invoice, ?InvoiceComparison $seen): bool
    {
        $client = $this->clients->forConnection($connection);
        $id = $reference->externalId;
        $void = ['status' => InvoiceDocuments::VOID];
        // Also for an invoice that is void already, which settles a void whose answer was lost.
        $done = ($invoice['status'] ?? null) === InvoiceDocuments::VOID;
        $back = new PolicyException(PolicyException::ORDER_REINSTATED, "Order {$order->localId} is no longer cancelled; its Zoho invoice is not voided.", ['order' => $order->localId, 'invoice_id' => $id]);
        $key = ZohoOperations::key($connection->id(), 'invoice.void', ConnectionRouter::orderType($order) . '-' . $order->localId, $event->event_id);
        $ticket = $done ? null : $this->ledger->begin($seen, $key);

        try {
            $this->operations->write($connection, 'invoice.void', $key,
                ['invoice_id' => $id],
                function () use ($client, $order, $row, $id, $done, $void, $back): array {
                    $done || $this->documents->voiding($row, function () use ($client, $order, $id, $back): void {
                        // The void is on record by now: an order taken back after this finds it and waits.
                        $this->invoices->stillCancelled($order) || throw $back;
                        $client->post('/invoices/' . rawurlencode($id) . '/status/void');
                    });

                    return $void;
                },
                fn (): Recovery => in_array($this->invoices->current($connection, $id)['status'] ?? InvoiceDocuments::DELETED, [InvoiceDocuments::VOID, InvoiceDocuments::DELETED], true)
                    ? Recovery::found($void) : Recovery::absent(),
                OperationClass::FINANCIAL_WRITE);
        } catch (PolicyException|ValidationException|TransientException $e) {
            if ($e === $back) {
                return false;
            }

            if (!in_array($e->errorCode, [PolicyException::ZOHO, ValidationException::ZOHO], true) && !($e->errorCode === TransientException::UNKNOWN && isset($e->context['http_status']))) {
                throw $e;
            }

            throw new PolicyException(PolicyException::CANCEL_REFUSED, $e->getMessage(), ['order' => $order->localId, 'invoice_id' => $id] + $e->context);
        } finally {
            $ticket === null || $this->ledger->end($ticket, 'Voided or not, the invoice is compared at the next reading.');
        }

        // A void done before is not repeated, so an invoice someone opened again in Zoho stays open.
        if (!$done && ($this->invoices->current($connection, $id)['status'] ?? InvoiceDocuments::VOID) !== InvoiceDocuments::VOID) {
            throw new PolicyException(PolicyException::CANCEL_CHANGED, "The Zoho invoice of the cancelled order {$order->localId} is open again after it was voided.",
                ['order' => $order->localId, 'invoice_id' => $id]);
        }

        return true;
    }

    /** @return array<string, mixed> */
    private function receipt(OrderSnapshot $order, Connection $connection, string $cancelled): array
    {
        return ['cancelled' => $cancelled] + ($this->invoices->describe($order, $connection) ?? []);
    }
}
