<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Invoices;

use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\References\ExternalReference;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Contacts\ContactIdentity;
use Elcreator\aZoho\Contacts\CustomerLinks;
use Elcreator\aZoho\Delivery\Consumers;
use Elcreator\aZoho\Differences\AcceptedDifferences;
use Elcreator\aZoho\Differences\Content;
use Elcreator\aZoho\Differences\InvoiceComparison;
use Elcreator\aZoho\Differences\InvoiceLedger;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\ConflictException;
use Elcreator\aZoho\Exceptions\DeferredException;
use Elcreator\aZoho\Exceptions\InDoubtException;
use Elcreator\aZoho\Exceptions\MappingException;
use Elcreator\aZoho\Exceptions\NotOurOrder;
use Elcreator\aZoho\Exceptions\PolicyException;
use Elcreator\aZoho\Http\ZohoClientFactory;
use Elcreator\aZoho\Http\ZohoHttpClient;
use Elcreator\aZoho\Issuer\OrderClaims;
use Elcreator\aZoho\Operations\ZohoOperations;
use Elcreator\aZoho\Orders\OrderSource;
use Elcreator\aZoho\Routing\ConnectionRouter;
use Elcreator\aZoho\Support\Decimal;
use Elcreator\aZoho\Support\References;
use Elcreator\aZoho\Support\Settings;
use Elcreator\aZoho\Sync\StatusPoller;
use Elcreator\aZoho\Vouchers\OrderVouchers;
use Elcreator\aZoho\Vouchers\VoucherUses;

/**
 * Exports one order as one Zoho invoice (§14, §21): create, keep the reference, finalize, record,
 * announce. Each step is safe to run again and continues where an earlier run stopped, so a
 * redelivered event or a crash never makes a second invoice.
 *
 * An invoice whose Zoho total differs from the order by more than the tolerance stays a draft
 * with `drift_flag`: aZoho does not finalize an amount the order does not have.
 *
 * Before it rewrites or sends an invoice, its content is compared with the order and with what both agreed on
 * ({@see InvoiceLedger}); one somebody changed in Zoho is left alone, also when its total is the same.
 */
final class InvoiceExporter
{
    /** Shop statuses never exported (§14.1): deleted, cancelled, failed. */
    public const NOT_EXPORTABLE = [0, 9, 13];

    public const SKIPPED_STATUS = 'azoho.order.not_exportable';

    /**
     * A reference kept before the create: what was sent, so a lost answer is looked up by that and not by the order as it is later.
     * The order is read once more after it is kept: either that shows a cancellation, or the cancellation finds this and waits.
     */
    public const ATTEMPT = 'azoho.invoice_attempt';

    private const MARK_SENT = 'invoice.mark_sent';
    private const EMAIL = 'invoice.email';

    /**
     * @param array<string, mixed> $package `cms.settings.aZoho`
     * @param (\Closure(OrderSnapshot): void)|null $onCreated runs whenever an export left the order with its invoice
     * @param InvoiceMails|null $mails while active, aFina decides about e-mails and none finalizes an invoice
     */
    public function __construct(
        private readonly InvoiceBuilder $builder,
        private readonly InvoiceDocuments $documents,
        private readonly ZohoClientFactory $clients,
        private readonly ExternalReferenceRepository $references,
        private readonly ZohoOperations $operations,
        private readonly OrderSource $orders,
        private readonly array $package,
        private readonly OrderClaims $claims,
        private readonly InvoiceLedger $ledger,
        private readonly ?\Closure $onCreated = null,
        private readonly ?InvoiceMails $mails = null,
    ) {
    }

    /** The key of the write that creates the invoice of an order. */
    public static function operation(Connection $connection, string $source, string $localId): string
    {
        return ZohoOperations::key($connection->id(), 'invoice.create', $source . '.order-' . $localId);
    }

    public static function exportable(OrderSnapshot $order): bool
    {
        return !$order->deleted && !in_array($order->status, self::NOT_EXPORTABLE, true);
    }

    public function reference(OrderSnapshot $order, Connection $connection): ?ExternalReference
    {
        return $this->references->find($this->query($order, $connection));
    }

    /** @return array<string, mixed>|null the receipt of the order's invoice as last stored; null when it has none */
    public function describe(OrderSnapshot $order, Connection $connection): ?array
    {
        $reference = $this->reference($order, $connection);

        return $reference === null ? null : $this->receipt($reference, $this->row($order, $connection, $reference));
    }

    /**
     * The invoice as Zoho has it now; null when it was deleted.
     *
     * @return array{zoho_id: string, number: string, status: string, total: string, balance: string, date: string, exchange_rate: ?string, currency: string, customer_id: string}|null
     */
    public function current(Connection $connection, string $invoiceId): ?array
    {
        $invoice = $this->raw($connection, $invoiceId);

        return $invoice === null ? null : self::described($invoice);
    }

    /**
     * Reads the invoice before it may be written, and compares it with its order.
     *
     * @return array{0: array<string, mixed>|null, 1: InvoiceComparison|null} Zoho's own answer, null when it no longer has the invoice;
     *     and the comparison, null when there is none: nothing may be written then
     * @throws AZohoException also while another run is writing the invoice
     */
    public function look(OrderSnapshot $order, Connection $connection, ExternalReference $reference): array
    {
        foreach ([1, 2] as $try) {
            $token = $this->ledger->token();
            $invoice = $this->raw($connection, $reference->externalId);
            $seen = $invoice === null ? null : $this->ledger->observe($order, $connection, $reference, $invoice, $token);

            if ($seen === null || (!$seen->busy() && !$seen->stale())) {
                return [$invoice, $seen];
            }

            if ($seen->busy()) {
                break;
            }
        }

        throw InvoiceLedger::busy($reference->externalId);
    }

    /** @throws AZohoException why no invoice can be made of the order, so that its delivery tells it */
    private static function writable(?InvoiceComparison $seen): bool
    {
        return $seen?->refused === null ? $seen?->writable() === true : throw $seen->refused;
    }

    /**
     * That the invoice Zoho returned is the one of the order and belongs to the contact of its customer. Asked before
     * money is put on it and before a draft is sent; reads only, so no binding follows what Zoho shows.
     *
     * The contact aZoho keeps for the customer decides, so an invoice moved to it in Zoho is right again. When it keeps
     * none, e.g. after an erasure, the contact the invoice was exported for does, unless the order has another customer since.
     *
     * @param array{zoho_id: string, number: string, status: string, customer_id: string} $current as {@see current()} returned it just now
     * @return string the Zoho contact id
     * @throws PolicyException INVOICE_CUSTOMER
     */
    public function assertCustomer(OrderSnapshot $order, Connection $connection, array $current): string
    {
        // Not the caller's copy: a draft that followed its order has another contact since.
        $reference = $this->reference($order, $connection);
        $id = (string) $reference?->externalId;
        $exported = (string) ($reference?->metadata['contact_id'] ?? '');
        $contacts = $this->builder->knownContacts($order, $connection)
            ?: ($exported !== '' && self::sameCustomer($order, $reference->metadata) ? [$exported] : []);
        $expected = $contacts[0] ?? '';
        $customer = $current['customer_id'];
        $label = 'Zoho invoice ' . ($current['number'] !== '' ? $current['number'] : $id) . " of order {$order->localId}";
        $hold = static fn (string $reason, string $message) => throw new PolicyException(PolicyException::INVOICE_CUSTOMER, $message,
            ['reason' => $reason, 'order' => $order->localId, 'invoice_id' => $id, 'customer_id' => $customer, 'expected' => $expected,
                'customer' => CustomerLinks::fingerprint($order)]);

        if ($id === '' || $current['zoho_id'] !== $id) {
            $hold('invoice', "Zoho returned invoice " . ($current['zoho_id'] !== '' ? $current['zoho_id'] : '(no id)') . " instead of {$id} of order {$order->localId}.");
        }

        if ($customer === '') {
            $hold('customer_missing', "Zoho does not tell the customer of {$label}.");
        }

        // A draft that has yet to follow its changed order may still be the one of the customer before.
        $follows = $customer === $exported && $current['status'] === InvoiceDocuments::DRAFT && ($reference->metadata['order_hash'] ?? null) !== self::hash($order);

        if ($expected === '' && !$follows) {
            $hold('contact_unknown', "{$label} belongs to the Zoho contact {$customer}, and aZoho keeps no contact for the customer of the order.");
        }

        if (!in_array($customer, $contacts, true) && !$follows) {
            $hold($customer === $exported ? 'contact_changed' : 'customer_changed', "{$label} belongs to the Zoho contact {$customer}, the customer of the order is {$expected}.");
        }

        return $customer;
    }

    /** Whether an export or a payment may still create the invoice of the order or mark it as sent, by what aZoho last saw of it. */
    public function isOpen(OrderSnapshot $order, Connection $connection): bool
    {
        $reference = $this->reference($order, $connection);

        return $reference === null ? self::exportable($order) : $this->row($order, $connection, $reference)->status === InvoiceDocuments::DRAFT;
    }

    /**
     * Stores the status and balance after a payment.
     *
     * @throws AZohoException when Zoho does not answer; the delivery runs again then, as nothing else would read it
     */
    public function refresh(Connection $connection, string $invoiceId): void
    {
        $row = $this->documents->find($connection, $invoiceId);

        if ($row === null) {
            return;
        }

        $current = $this->read($connection, $invoiceId);
        $current === null ? $this->documents->status($row, InvoiceDocuments::DELETED) : $this->documents->status($row, $current['status'], $current['balance']);

        if ($this->mails?->active() === true && InvoiceDocuments::issued($current['status'] ?? '') && ($row->mail_told ?? null) !== $current['status']) {
            try {
                $order = $this->orders->get((string) $row->local_id);
            } catch (NotFoundException) {
                return;
            }

            $reference = $this->reference($order, $connection);
            $reference === null || $this->register($order, $connection, $reference, $this->documents->find($connection, $invoiceId));
        }
    }

    /** Records the invoice in aFina's documents and tells its ledger of e-mails when it is issued. */
    private function register(OrderSnapshot $order, Connection $connection, ExternalReference $reference, object $row, ?\DateTimeInterface $causedAt = null, bool $paymentFollows = false): void
    {
        $this->documents->register($connection, $order, $reference, $row);
        $this->mails?->tell($connection, $order, $row, $causedAt, $paymentFollows);
    }

    /**
     * Whether the invoice of a paid order is a draft that may be marked as sent, because Zoho takes no payment for
     * a draft. It follows the order first: the change may not have been delivered yet. One that still differs
     * from its order, or whose total was changed in Zoho, stays a draft for the accountant.
     */
    public function opensForPayment(OrderSnapshot $order, Connection $connection, ?IntegrationEvent $cause = null): bool
    {
        $reference = $this->reference($order, $connection);

        if ($reference === null || !self::exportable($order) || ($row = $this->row($order, $connection, $reference))->status !== InvoiceDocuments::DRAFT) {
            return false;
        }

        // As Zoho has it now, before any invoice of the payment is marked as sent.
        [$invoice, $seen] = $this->look($order, $connection, $reference);
        $current = $invoice === null ? null : self::state($invoice);

        if ($current === null || $current['status'] !== InvoiceDocuments::DRAFT) {
            $this->register($order, $connection, $reference, $this->noLongerDraft($order, $connection, $reference, $row, $current));

            return false;
        }

        if ($this->keepEdited($order, $connection, $reference, $row, $current) || !self::writable($seen)) {
            return false;
        }

        if ($this->outOfDate($order, $connection, $reference, $row)) {
            $this->orderChanged($order, $connection, $cause);
            $reference = $this->reference($order, $connection) ?? $reference;
        }

        $row = $this->row($order, $connection, $reference);

        return $row->status === InvoiceDocuments::DRAFT && !(bool) $row->drift_flag;
    }

    /** Marks a draft {@see opensForPayment()} agreed to as sent. */
    public function openForPayment(OrderSnapshot $order, Connection $connection): void
    {
        $reference = $this->reference($order, $connection);
        $row = $reference === null ? null : $this->row($order, $connection, $reference);

        if ($row === null || $row->status !== InvoiceDocuments::DRAFT || (bool) $row->drift_flag) {
            return;
        }

        $this->finalize($order, $connection, $reference, $row, true);
        $this->register($order, $connection, $reference, $this->documents->find($connection, $reference->externalId), paymentFollows: true);
    }

    /**
     * @param string $trigger an InvoiceTrigger value; kept from the first export
     * @param \DateTimeImmutable|null $paidAt when the payment that triggered it was captured
     * @param IntegrationEvent|null $cause the event that triggered it; null for a manual export
     * @param string $actor who exports by hand, such as `manager:5`
     * @return array<string, mixed> what was done, for the delivery receipt; no personal data
     * @throws AZohoException NotOurOrder when aFina gives the order to another service, or to none yet
     */
    public function export(OrderSnapshot $order, Connection $connection, string $trigger, ?\DateTimeImmutable $paidAt = null, ?IntegrationEvent $cause = null, string $actor = ''): array
    {
        if (!self::exportable($order)) {
            return ['skipped' => self::SKIPPED_STATUS, 'order' => $order->localId];
        }

        $reference = $this->reference($order, $connection);

        if ($reference === null) {
            $refused = null;

            try {
                $this->claims->claim($order, $connection, $actor);
            } catch (NotOurOrder $e) {
                $refused = $e;
            }

            // A create whose answer was lost is looked up whoever has the order now: its invoice may be in Zoho.
            $reference = $refused === null ? $this->create($order, $connection, $trigger, $paidAt) : ($this->adoptLost($order, $connection) ?? throw $refused);

            if ($reference === null) {
                return ['skipped' => self::SKIPPED_STATUS, 'order' => $order->localId];
            }

            // An order update handled while the invoice was being created found no reference to act on.
            $order = $this->orders->get($order->localId);
        } else {
            $this->claims->refuseForeign($order, $actor);
        }

        // Before it is finalized: a draft follows the order, anything else is flagged and stays as it is.
        if ($this->outOfDate($order, $connection, $reference, $this->row($order, $connection, $reference))) {
            $this->orderChanged($order, $connection, $cause);
            $reference = $this->reference($order, $connection) ?? $reference;
        } else {
            $this->accepted($order, $connection);
        }

        return $this->finish($order, $connection, $reference, $cause);
    }

    /** The accepted difference of the order and its invoice, when it still holds for the order as it is; one made for another content of the order ends here. */
    public function accepted(OrderSnapshot $order, Connection $connection): ?object
    {
        $reference = $this->reference($order, $connection);
        $row = $reference === null ? null : $this->documents->find($connection, $reference->externalId);

        return $row === null ? null : $this->documents->accepted->orderSeen($row, $order, $this->agrees($order, $connection, (string) $row->total));
    }

    /**
     * An order changed after its export (§9.2): a draft follows it while `policy.update_draft`; an
     * invoice finalized in Zoho is never rewritten, only flagged. An accepted difference stays as it was accepted.
     *
     * @return array<string, mixed>
     * @throws AZohoException
     */
    public function orderChanged(OrderSnapshot $order, Connection $connection, ?IntegrationEvent $cause = null): array
    {
        $reference = $this->reference($order, $connection);
        $accepted = $this->accepted($order, $connection);

        if ($reference === null || !self::exportable($order)) {
            return ['skipped' => $reference === null ? 'no_invoice' : self::SKIPPED_STATUS, 'order' => $order->localId];
        }

        $row = $this->row($order, $connection, $reference);
        $total = $this->total($order, $connection, $reference);

        if (!$this->outOfDate($order, $connection, $reference, $row)) {
            $this->documents->current($row, $total, $this->tolerance($order, $connection));

            return ['skipped' => 'unchanged', 'order' => $order->localId];
        }

        if ($accepted !== null) {
            return $this->receipt($reference, $row);
        }

        if (!(bool) $row->finalized && (bool) $this->setting($connection, 'policy.update_draft', true)) {
            // The accountant may have finalized or deleted it since aZoho last looked.
            [$invoice, $seen] = $this->look($order, $connection, $reference);
            $current = $invoice === null ? null : self::state($invoice);

            if ($current !== null && $current['status'] === InvoiceDocuments::DRAFT) {
                if ($this->keepEdited($order, $connection, $reference, $row, $current)) {
                    return $this->receipt($reference, $this->documents->find($connection, $reference->externalId));
                }

                $revised = self::writable($seen) ? $this->revise($order, $connection, $reference, $seen) : null;

                if ($revised !== null) {
                    return $this->finish($order, $connection, $revised, $cause);
                }

                $row = $this->documents->find($connection, $reference->externalId);
            } elseif ($current === null) {
                $this->documents->status($row, InvoiceDocuments::DELETED);
            } else {
                $row = $this->documents->store($connection, $order, $reference, ['zoho_id' => $reference->externalId] + $current, $total, $this->tolerance($order, $connection));
                $this->register($order, $connection, $reference, $row);
            }
        }

        $this->documents->outdated($row, $total);

        return $this->receipt($reference, $this->documents->find($connection, $reference->externalId));
    }

    /**
     * Stores what became in Zoho of an invoice last seen as a draft. Sending it does not make it follow a change of the order.
     *
     * @param array<string, mixed>|null $current null when it was deleted
     */
    private function noLongerDraft(OrderSnapshot $order, Connection $connection, ExternalReference $reference, object $row, ?array $current): object
    {
        if ($current !== null) {
            return $this->documents->store($connection, $order, $reference, ['zoho_id' => $reference->externalId] + $current, (string) $row->local_total, $this->tolerance($order, $connection),
                outdated: $row->drift_note === InvoiceDocuments::ORDER_CHANGED);
        }

        $this->documents->status($row, InvoiceDocuments::DELETED);

        return $this->documents->find($connection, $reference->externalId);
    }

    /**
     * Whether the total of a draft was changed in Zoho since aZoho last saw it. Such a draft is flagged and left
     * to the accountant until its total is the one of the order.
     *
     * @param array<string, mixed> $current the draft as Zoho has it now
     */
    private function keepEdited(OrderSnapshot $order, Connection $connection, ExternalReference $reference, object $row, array $current): bool
    {
        $total = $this->total($order, $connection, $reference);
        $tolerance = $this->tolerance($order, $connection);
        $differs = static fn (string $other): bool => Decimal::cmp(Decimal::abs(Decimal::sub($current['total'], $other)), $tolerance) > 0;

        $edited = $row->drift_note === InvoiceDocuments::EDITED;

        if (!$differs($total)) {
            // Corrected since: takes the flag back.
            $edited && $this->documents->store($connection, $order, $reference, ['zoho_id' => $reference->externalId] + $current, $total, $tolerance);

            return false;
        }

        if (!$edited && !$differs(InvoiceDocuments::exportedTotal($row))) {
            return false;
        }

        $this->documents->edited($row, $current, $total);

        return true;
    }

    /**
     * The invoice of an order that may get no new one: also the one a create left in Zoho whose answer was lost.
     *
     * @throws AZohoException while it is not known whether that create made one
     */
    public function adoptLost(OrderSnapshot $order, Connection $connection): ?ExternalReference
    {
        $reference = $this->reference($order, $connection);

        if ($reference !== null || $this->attempt($order, $connection) === null) {
            return $reference;
        }

        return $this->create($order, $connection, InvoiceTrigger::MANUAL, null, true);
    }

    /**
     * Creates the invoice, or finds the one an interrupted run created, and keeps its reference.
     *
     * @param bool $adopt only finds one, for an order that may get no new one
     * @return ExternalReference|null null when there is none and the order may not get one, also when that changed since it was read
     */
    private function create(OrderSnapshot $order, Connection $connection, string $trigger, ?\DateTimeImmutable $paidAt, bool $adopt = false): ?ExternalReference
    {
        $none = new PolicyException(self::SKIPPED_STATUS, 'The order is not exportable.');
        $refused = $adopt ? $none : null;
        $key = self::operation($connection, $order->source, $order->localId);
        $draft = null;

        try {
            $draft = $refused !== null ? null : $this->builder->build($order, $connection, $this->clients->clock()->now(), $paidAt, null, $key,
                $this->assertVouchersKnown($order, $this->vouchers()->ofOrder($order, $connection)));
        } catch (AZohoException $e) {
            // An invoice sent before is still looked up; only a new one needs the order to be right.
            $refused = $this->attempt($order, $connection) === null ? throw $e : $e;
        }

        $client = $this->clients->forConnection($connection);
        $ambiguous = [];
        $answer = null;

        try {
            // One create per order: an order corrected after a refusal is not another request.
            $invoice = $this->operations->write($connection, 'invoice.create', $key, ['order' => ConnectionRouter::orderType($order) . '-' . $order->localId],
                function () use ($order, $client, $draft, $refused, $none, $connection, &$answer): array {
                    if ($draft === null) {
                        throw $refused;
                    }

                    References::attach($this->references, new ReferenceBinding($this->query($order, $connection, self::ATTEMPT), self::attemptId($order, $connection), self::sent($order, $draft)));

                    if (!$this->stillExportable($order)) {
                        throw $none;
                    }

                    return self::state($answer = $this->send($client, $draft, $connection));
                },
                function (OperationContext $context) use ($order, $client, $draft, $connection, $key, &$ambiguous): Recovery {
                    $found = $this->search($client, $this->attempt($order, $connection) ?? self::sent($order, $draft), $connection, $key);

                    if ($found === null) {
                        return Recovery::inconclusive('Zoho returned more invoices than one page for the reference.');
                    }

                    // Neither a second one nor the end of a cancellation may come before it.
                    if ($found === [] && ZohoOperations::mayStillLand($context->lastDispatchedAt ?? $context->createdAt)) {
                        return Recovery::inconclusive('The invoice was sent a moment ago and may still appear in Zoho.');
                    }

                    $ambiguous = count($found) > 1 ? array_column($found, 'zoho_id') : [];

                    return match (count($found)) {
                        0 => Recovery::absent(),
                        1 => Recovery::found($found[0] + ['adopted' => true]),
                        default => Recovery::inconclusive('Zoho holds several invoices with the reference.'),
                    };
                });
        } catch (PolicyException $e) {
            return $e === $none ? null : throw $e;
        } catch (InDoubtException $e) {
            if ($ambiguous === []) {
                throw $e;
            }

            throw new ConflictException(ConflictException::AMBIGUOUS, "Zoho holds several invoices with the reference of the order.", [
                'order' => $order->localId,
                'candidates' => $ambiguous,
            ]);
        }

        $sent = $this->attempt($order, $connection) ?? self::sent($order, $draft);
        $reference = $this->attach($order, $connection, (string) $invoice['zoho_id'], [
            'trigger' => $trigger,
            'routed_connection_key' => $connection->accountKey(),
            'order_hash' => $sent['order_hash'],
            'contact_id' => $sent['contact_id'],
            'customer_hash' => $sent['customer_hash'] ?? null,
            'number' => (string) ($invoice['number'] ?? ''),
            'reference' => $sent['reference'],
            'date' => (string) ($invoice['date'] ?? '') ?: $sent['date'],
            'adopted' => (bool) ($invoice['adopted'] ?? false),
            'revision' => 0,
        ] + self::used($sent[OrderVouchers::KEY] ?? []));
        // Against what was sent: the caller compares it with the order as it is now. Who adopted the invoice meanwhile, such as its cancellation, knows it better.
        $row = $this->documents->store($connection, $order, $reference, $invoice, $sent['order_total'], $sent['tolerance'], true);

        if ($answer !== null) {
            $this->ledger->written($order, $connection, $reference, $draft, $answer);
        } elseif (isset($sent['content']) && !(bool) $row->drift_flag) {
            $this->ledger->adopted($order, $connection, $reference, $sent['content'], $this->raw($connection, $reference->externalId) ?? []);
        }

        return $reference;
    }

    /** Whether the shop has the order as one to invoice right now, whatever it was when this run read it. */
    private function stillExportable(OrderSnapshot $order): bool
    {
        try {
            return self::exportable($this->orders->get($order->localId));
        } catch (NotFoundException) {
            return false;
        }
    }

    /** Whether the shop has the order as cancelled right now, whatever it was when this run read it. */
    public function stillCancelled(OrderSnapshot $order): bool
    {
        try {
            $now = $this->orders->get($order->localId);

            return $now->status === InvoiceCanceller::CANCELLED && !$now->deleted;
        } catch (NotFoundException) {
            return false;
        }
    }

    /** @return array{order_hash: string, contact_id: string, customer_hash: ?string, reference: string, date: string, order_total: string, tolerance: string, content: ?string} */
    private static function sent(OrderSnapshot $order, InvoiceDraft $draft): array
    {
        return ['order_hash' => self::hash($order), 'contact_id' => $draft->customerId(), 'customer_hash' => self::customerHash($order), 'reference' => $draft->reference(), 'date' => $draft->date(),
            'order_total' => $draft->orderTotal, 'tolerance' => $draft->tolerance, 'content' => InvoiceLedger::digest($order, $draft)] + self::used($draft->vouchers);
    }

    /**
     * @param array<string, array{treatment: string, amount_minor: int}> $vouchers
     * @return array<string, mixed> nothing for an invoice without such gift cards, whose reference stays as it was
     */
    private static function used(array $vouchers): array
    {
        return $vouchers === [] ? [] : [OrderVouchers::KEY => $vouchers];
    }

    /**
     * What the last create sent, as {@see sent()}; null when nothing was sent yet.
     *
     * @return array{order_hash: string, contact_id: string, customer_hash?: ?string, reference: string, date: string, order_total: string, tolerance: string, content?: ?string}|null
     */
    private function attempt(OrderSnapshot $order, Connection $connection): ?array
    {
        return $this->references->find($this->query($order, $connection, self::ATTEMPT))?->metadata;
    }

    private static function attemptId(OrderSnapshot $order, Connection $connection): string
    {
        return 'attempt-' . hash('sha256', $connection->id() . "\n" . ConnectionRouter::orderType($order) . "\n" . $order->localId);
    }

    /** @return array<string, mixed> the invoice as Zoho made it */
    private function send(ZohoHttpClient $client, InvoiceDraft $draft, Connection $connection): array
    {
        try {
            $invoice = (array) $client->post('/invoices', $draft->payload, $draft->query)->json('invoice', []);
        } catch (AZohoException $e) {
            // Which code Zoho gives a taken number is to verify, so ask for the number instead.
            if (isset($draft->payload['invoice_number']) && in_array($e->context['http_status'] ?? null, [400, 409, 422], true)
                && $this->numberTaken($client, (string) $draft->payload['invoice_number'])) {
                throw new ConflictException(ConflictException::DUPLICATE_NUMBER, "Zoho already has an invoice {$draft->payload['invoice_number']}.", ['invoice_number' => $draft->payload['invoice_number']]);
            }

            throw $e;
        }

        if (self::state($invoice)['zoho_id'] === '') {
            throw new InDoubtException('Zoho accepted the invoice without returning its id.');
        }

        return $invoice;
    }

    private function numberTaken(ZohoHttpClient $client, string $number): bool
    {
        foreach ((array) $client->get('/invoices', ['invoice_number' => $number])->json('invoices', []) as $row) {
            if (is_array($row) && (string) ($row['invoice_number'] ?? '') === $number) {
                return true;
            }
        }

        return false;
    }

    /**
     * The invoices that can be the one a lost answer left behind (§21.3). Zoho may ignore a filter
     * it does not take, so reference and customer are compared here too.
     *
     * @param array{contact_id: string, reference: string} $sent
     * @return list<array<string, mixed>>|null null when the list is longer than one page
     */
    private function search(ZohoHttpClient $client, array $sent, Connection $connection, string $key): ?array
    {
        $response = $client->get('/invoices', ['reference_number' => $sent['reference'], 'customer_id' => $sent['contact_id']]);

        if ((bool) $response->json('page_context.has_more_page', false)) {
            return null;
        }

        $rows = array_values(array_filter((array) $response->json('invoices', []), static fn ($row) => is_array($row)
            && (string) ($row['reference_number'] ?? '') === $sent['reference'] && (string) ($row['customer_id'] ?? '') === $sent['contact_id']));
        $field = $this->setting($connection, 'dedupe.custom_field_api_name');

        if (is_string($field) && $field !== '') {
            $rows = array_values(array_filter($rows, fn (array $row) => $this->carries($client, (string) $row['invoice_id'], $field, $key)));
        }

        return array_map(self::state(...), $rows);
    }

    /** Whether the invoice carries the operation key in the configured custom field. */
    private function carries(ZohoHttpClient $client, string $invoiceId, string $field, string $key): bool
    {
        foreach ((array) $client->get('/invoices/' . rawurlencode($invoiceId))->json('invoice.custom_fields', []) as $row) {
            if (is_array($row) && ($row['api_name'] ?? null) === $field && (string) ($row['value'] ?? '') === $key) {
                return true;
            }
        }

        return false;
    }

    /**
     * Rewrites a draft from the order as it is now; the date and number stay. Null when the answer was
     * lost and the invoice is no draft any more: whether it got the change cannot be known. Null also when
     * somebody accepted the difference meanwhile.
     *
     * @param InvoiceComparison $seen the draft as it was just read
     */
    private function revise(OrderSnapshot $order, Connection $connection, ExternalReference $reference, InvoiceComparison $seen): ?ExternalReference
    {
        $metadata = $reference->metadata ?? [];
        $hash = self::hash($order);
        $draft = $this->builder->build($order, $connection, $this->clients->clock()->now(), null, (string) ($metadata['date'] ?? '') ?: null, $this->key($order, $connection, 'invoice.create'),
            $this->assertVouchersKnown($order, $this->vouchers()->ofOrder($order, $connection)));
        $written = $draft->vouchers === [] ? $hash : hash('sha256', $hash . json_encode($draft->vouchers, JSON_THROW_ON_ERROR));
        $payload = array_diff_key($draft->payload, ['invoice_number' => true]);
        $client = $this->clients->forConnection($connection);
        $path = '/invoices/' . rawurlencode($reference->externalId);
        // The revision tells A→B from a later A→B again, which the runner would otherwise replay without sending.
        $revision = (int) ($metadata['revision'] ?? 0) + 1;
        $accepted = new PolicyException(PolicyException::DIFFERENCE_ACCEPTED, 'The difference of the draft was accepted.');
        $key = $this->key($order, $connection, 'invoice.update_draft', "r{$revision}/" . substr($written, 0, 16));
        $ticket = $this->ledger->begin($seen, $key);
        $answer = null;

        try {
            $invoice = $this->operations->write($connection, 'invoice.update_draft', $key,
                ['invoice_id' => $reference->externalId, 'order_hash' => $written],
                function () use ($order, $connection, $client, $path, $payload, $accepted, &$answer): array {
                    if ($this->accepted($order, $connection) !== null) {
                        throw $accepted;
                    }

                    return self::state($answer = (array) $client->put($path, $payload)->json('invoice', []));
                },
                function () use ($connection, $reference): Recovery {
                    $current = $this->read($connection, $reference->externalId);

                    // The same full update is safe to send again while the invoice is a draft.
                    return $current === null || $current['status'] === InvoiceDocuments::DRAFT ? Recovery::absent() : Recovery::found($current + ['unproven' => true]);
                });
        } catch (\Throwable $e) {
            $this->ledger->end($ticket, 'The draft was not rewritten, or nobody knows.');

            return $e === $accepted ? null : throw $e;
        }

        // Before the reference: its new hash says the change is done, and a crash in between is repeated from the stored result.
        $row = $this->documents->store($connection, $order, $reference, ['zoho_id' => $reference->externalId] + $invoice, $draft->orderTotal, $draft->tolerance);
        $unproven = (bool) ($invoice['unproven'] ?? false);
        $this->ledger->written($order, $connection, $reference, $draft, $answer, $ticket);
        $this->recheckAccepted($connection, $row, !$unproven && !(bool) $row->drift_flag);

        if ($unproven) {
            return null;
        }

        return $this->attach($order, $connection, $reference->externalId, ['order_hash' => $hash, 'contact_id' => $draft->customerId(), 'customer_hash' => self::customerHash($order), 'reference' => $draft->reference(), 'revision' => $revision] + self::used($draft->vouchers)
            + array_diff_key($metadata, [OrderVouchers::KEY => true]));
    }

    /**
     * Ends an acceptance made while a draft was being rewritten, unless it was made for the new content. Only the content tells
     * which, also when the total is the same; it is read as the acceptance read it, as an answer to a write may hold other fields.
     *
     * @param bool $equal whether the invoice follows the order now, so that nothing is left to accept
     */
    private function recheckAccepted(Connection $connection, object $row, bool $equal): void
    {
        $open = $this->documents->accepted->open((int) $row->id);

        if ($open === null) {
            return;
        }

        if ($equal) {
            $this->documents->accepted->end($open, AcceptedDifferences::EQUAL);

            return;
        }

        $readAt = $this->clients->clock()->now();

        try {
            $invoice = $this->raw($connection, (string) $row->zoho_id) ?? [];
        } catch (AZohoException) {
            $invoice = [];
        }

        // Accepting once more costs less than a difference nobody sees.
        if (Content::invoice($invoice) === null) {
            $this->documents->accepted->end($open, AcceptedDifferences::INVOICE_CHANGED);

            return;
        }

        $this->documents->accepted->invoiceRead($open, $invoice, StatusPoller::seen($invoice)['modified'], $readAt);
    }

    /** Finalizes, records and announces an invoice that has its reference. */
    private function finish(OrderSnapshot $order, Connection $connection, ExternalReference $reference, ?IntegrationEvent $cause): array
    {
        $row = $this->row($order, $connection, $reference);

        if ($row->status === InvoiceDocuments::DRAFT && $row->drift_note === InvoiceDocuments::EDITED) {
            // The accountant may have corrected, sent or deleted it since.
            $current = $this->read($connection, $reference->externalId);

            if ($current === null || $current['status'] !== InvoiceDocuments::DRAFT) {
                $row = $this->noLongerDraft($order, $connection, $reference, $row, $current);
            } else {
                $this->keepEdited($order, $connection, $reference, $row, $current);
                $row = $this->documents->find($connection, $reference->externalId);
            }
        }

        if ($row->status === InvoiceDocuments::DRAFT && !(bool) $row->drift_flag && self::exportable($order) && ($reference->metadata['trigger'] ?? null) !== InvoiceTrigger::MANUAL
            && !(bool) $this->setting($connection, 'invoice.create_as_draft_only', false)) {
            $this->finalize($order, $connection, $reference, $row);
            $row = $this->documents->find($connection, $reference->externalId);
        }

        $this->register($order, $connection, $reference, $row, InvoiceMails::causedAt($cause));
        $this->documents->announce($connection, $order, $reference, $row, $cause);

        // On every run, so one that ended right before this is made up for.
        if ($this->onCreated !== null) {
            ($this->onCreated)($order);
        }

        return $this->receipt($reference, $row);
    }

    /**
     * Marks the invoice as sent (§14.9), which finalizes it. Only with an aFina without a ledger of e-mails may Zoho email it
     * instead, which finalizes it too.
     */
    private function finalize(OrderSnapshot $order, Connection $connection, ExternalReference $reference, object $row, bool $always = false): void
    {
        $email = trim((string) $order->customer?->email);
        $ledger = $this->mails?->active() === true;
        $mail = !$ledger && (bool) $this->setting($connection, 'invoice.send_email', false) && $email !== '';
        $marks = $always || (bool) $this->setting($connection, 'invoice.mark_sent', true);
        // Begun before aFina decided about e-mails, and its answer never came.
        $lingers = $ledger && $this->operations->unanswered($this->key($order, $connection, self::EMAIL));

        if (!$mail && !$marks && !$lingers) {
            return;
        }

        if ($lingers && ($this->settleEmail($order, $connection, $reference, $row) || !$marks)) {
            return;
        }

        // The accountant may have edited, sent or deleted the draft since it was stored.
        [$invoice, $seen] = $this->look($order, $connection, $reference);

        if ($invoice === null) {
            $this->documents->status($row, InvoiceDocuments::DELETED);

            return;
        }

        $current = self::described($invoice);
        $open = $current['status'] === InvoiceDocuments::DRAFT;

        if ($open && $this->keepEdited($order, $connection, $reference, $row, $current)) {
            return;
        }

        // A sent invoice cannot be taken back, and the customer may get it by email.
        !$open || $this->assertVouchersKnown($order, $this->vouchers()->ofOrder($order, $connection));
        !$open || $this->assertCustomer($order, $connection, $current);

        $row = $this->documents->store($connection, $order, $reference, ['zoho_id' => $reference->externalId] + $current, (string) $row->local_total, $this->tolerance($order, $connection));

        // Somebody changed its content in Zoho, or that cannot be told: it stays a draft, and aFina's Reviews tab asks about it.
        if ($open && ((bool) $row->drift_flag || !self::writable($seen))) {
            return;
        }

        $operation = $mail ? self::EMAIL : self::MARK_SENT;

        // Somebody finalized it in Zoho. An operation would say that aZoho did, and InvoiceMails goes by that.
        if (!$open && !$this->operations->unsettled([$this->key($order, $connection, $operation)])) {
            return;
        }

        $client = $this->clients->forConnection($connection);
        $path = '/invoices/' . rawurlencode($reference->externalId);
        $ticket = $open ? $this->ledger->begin($seen, $this->key($order, $connection, $operation)) : null;
        $cancelled = new PolicyException(self::SKIPPED_STATUS, 'The order is not exportable any more.');
        $lost = false;

        try {
            $result = $this->operations->write($connection, $operation, $this->key($order, $connection, $operation), ['invoice_id' => $reference->externalId],
                function () use ($order, $client, $path, $mail, $email, $open, $current, $cancelled, &$lost): array {
                    if (!$open) {
                        return ['status' => $current['status']];
                    }

                    // The operation is on record as running by now: a cancellation this does not show yet finds it and waits.
                    if (!$this->stillExportable($order)) {
                        throw $lost ? new InDoubtException('The order is not exportable any more, and its invoice may still become sent.') : $cancelled;
                    }

                    $mail ? $client->post($path . '/email', ['to_mail_ids' => [$email]]) : $client->post($path . '/status/sent');

                    return ['status' => 'sent'];
                },
                function (OperationContext $context) use ($connection, $reference, &$lost): Recovery {
                    $current = $this->read($connection, $reference->externalId);
                    $lost = ZohoOperations::mayStillLand($context->lastDispatchedAt ?? $context->createdAt);

                    return $current !== null && $current['status'] !== InvoiceDocuments::DRAFT ? Recovery::found(['status' => $current['status']]) : Recovery::absent();
                }, OperationClass::FINANCIAL_WRITE);
        } catch (PolicyException $e) {
            if ($e !== $cancelled) {
                throw $e;
            }

            // The cancellation may have voided it since it was read above.
            $this->refresh($connection, $reference->externalId);

            return;
        } finally {
            $ticket === null || $this->ledger->end($ticket, 'Sent or not, the content is compared at the next reading.');
        }

        // A recovery may find it paid or void meanwhile.
        $this->documents->status($row, (string) ($result['status'] ?? 'sent'));
    }

    /**
     * Ends an e-mail of the time before aFina decided about them, which Zoho may have sent. It is never sent again.
     *
     * @return bool whether the invoice is no draft any more
     * @throws AZohoException while Zoho may still send it
     */
    private function settleEmail(OrderSnapshot $order, Connection $connection, ExternalReference $reference, object $row): bool
    {
        $absent = new PolicyException(self::SKIPPED_STATUS, 'The invoice is still a draft, so Zoho did not email it.');

        try {
            $result = $this->operations->write($connection, self::EMAIL, $this->key($order, $connection, self::EMAIL), ['invoice_id' => $reference->externalId],
                static fn (): array => throw $absent,
                function (OperationContext $context) use ($connection, $reference): Recovery {
                    $current = $this->read($connection, $reference->externalId);

                    return match (true) {
                        ($current['status'] ?? InvoiceDocuments::DELETED) !== InvoiceDocuments::DRAFT => Recovery::found(['status' => $current['status'] ?? InvoiceDocuments::DELETED]),
                        ZohoOperations::mayStillLand($context->lastDispatchedAt ?? $context->createdAt) => Recovery::inconclusive('The invoice was sent a moment ago and may still be emailed.'),
                        default => Recovery::absent(),
                    };
                }, OperationClass::FINANCIAL_WRITE);
        } catch (PolicyException $e) {
            return $e === $absent ? false : throw $e;
        }

        $this->documents->status($row, (string) $result['status']);

        return true;
    }

    /** Whether the invoice may be on its way out of being a draft: another run marks it as sent or mails it, or did lately without an answer. */
    public function finalizing(OrderSnapshot $order, Connection $connection): bool
    {
        return $this->operations->open([$this->key($order, $connection, self::MARK_SENT), $this->key($order, $connection, self::EMAIL)]);
    }

    /** What the invoice of the order costs, rounded: the order less the promotional gift cards its invoice was made with. */
    public function total(OrderSnapshot $order, Connection $connection, ?ExternalReference $reference): string
    {
        return OrderVouchers::applied($reference?->metadata)->total($order, InvoiceBuilder::precision($connection, $order->currency));
    }

    public function vouchers(): VoucherUses
    {
        return $this->builder->vouchers();
    }

    /** Whether the order, or as long as it can still be rewritten the gift cards that change its lines, are not those the invoice was made with. */
    private function outOfDate(OrderSnapshot $order, Connection $connection, ExternalReference $reference, object $row): bool
    {
        return ($reference->metadata['order_hash'] ?? null) !== self::hash($order)
            || (!(bool) $row->finalized && $row->status === InvoiceDocuments::DRAFT
                && $this->vouchers()->ofOrder($order, $connection)->uses !== OrderVouchers::applied($reference->metadata)->uses);
    }

    /**
     * That the invoice of the order has the lines of a gift card that paid it: a draft gets them now.
     *
     * @throws AZohoException PolicyException VOUCHER_INVOICED for an invoice that was issued without them, VOUCHER_CURRENCY for a card in another currency
     */
    public function placeVoucher(OrderSnapshot $order, Connection $connection, string $payment, ?IntegrationEvent $cause): void
    {
        $reference = $this->reference($order, $connection)
            ?? throw new DeferredException(DeferredException::INVOICE_MISSING, "Order {$order->localId} has no Zoho invoice yet.", ['order' => $order->localId],
                Consumers::invoiceSubject($order->source, $order->localId));
        $placed = static fn (?ExternalReference $of): bool => isset(OrderVouchers::applied($of?->metadata)->uses[$payment]);

        // A cancelled order gets no other invoice.
        if ($placed($reference) || !self::exportable($order)) {
            return;
        }

        $vouchers = $this->vouchers()->ofOrder($order, $connection);
        in_array($payment, $vouchers->foreign, true) && $this->assertVouchersKnown($order, $vouchers);

        // An amount that went back onto the card since changes nothing.
        if (!isset($vouchers->uses[$payment])) {
            return;
        }

        if ($this->isOpen($order, $connection)) {
            $this->orderChanged($order, $connection, $cause);
            $reference = $this->reference($order, $connection);
        }

        if (!$placed($reference)) {
            throw new PolicyException(PolicyException::VOUCHER_INVOICED, "Order {$order->localId} was paid with a gift card that changes its invoice, and Zoho invoice {$reference?->externalId} was made without it.",
                ['order' => $order->localId, 'invoice_id' => (string) $reference?->externalId, 'payment_id' => $payment]);
        }
    }

    /** @throws PolicyException for a gift card in another currency, and while nobody decided how one that paid the order is treated: its invoice may cost less */
    private function assertVouchersKnown(OrderSnapshot $order, OrderVouchers $vouchers): OrderVouchers
    {
        if ($vouchers->foreign !== []) {
            throw new PolicyException(PolicyException::VOUCHER_CURRENCY, "Order {$order->localId} was paid with a gift card in another currency than {$order->currency}.",
                ['order' => $order->localId, 'payment_ids' => $vouchers->foreign]);
        }

        return $vouchers->unknown === [] ? $vouchers
            : throw new PolicyException(PolicyException::VOUCHER_TREATMENT, "Order {$order->localId} was paid with a gift card whose treatment is not known.",
                ['order' => $order->localId, 'payment_ids' => $vouchers->unknown]);
    }

    /** Whether the total of an invoice is the one of the order, within the rounding tolerance. */
    public function agrees(OrderSnapshot $order, Connection $connection, string $total): bool
    {
        $expected = $this->total($order, $connection, $this->reference($order, $connection));

        return Decimal::cmp(Decimal::abs(Decimal::sub($total, $expected)), $this->tolerance($order, $connection)) <= 0;
    }

    /** The stored row; read from Zoho when a crash came between the reference and the row. */
    private function row(OrderSnapshot $order, Connection $connection, ExternalReference $reference): object
    {
        $row = $this->documents->find($connection, $reference->externalId);

        if ($row !== null) {
            return $row;
        }

        $total = $this->total($order, $connection, $reference);
        $invoice = $this->read($connection, $reference->externalId)
            ?? ['zoho_id' => $reference->externalId, 'number' => (string) ($reference->metadata['number'] ?? ''), 'status' => InvoiceDocuments::DELETED, 'total' => $total, 'balance' => '0'];

        return $this->documents->store($connection, $order, $reference, $invoice, $total, $this->tolerance($order, $connection));
    }

    /** @return array<string, mixed>|null null when Zoho no longer has the invoice */
    private function read(Connection $connection, string $invoiceId): ?array
    {
        $invoice = $this->raw($connection, $invoiceId);

        return $invoice === null ? null : self::state($invoice);
    }

    /** @return array<string, mixed>|null Zoho's own answer; null when it no longer has the invoice */
    public function raw(Connection $connection, string $invoiceId): ?array
    {
        try {
            return (array) $this->clients->forConnection($connection)->get('/invoices/' . rawurlencode($invoiceId))->json('invoice', []);
        } catch (AZohoException $e) {
            if (($e->context['http_status'] ?? null) === 404) {
                return null;
            }

            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $invoice
     * @return array{zoho_id: string, number: string, status: string, total: string, balance: string, date: string, exchange_rate: ?string, currency: string, customer_id: string}
     */
    public static function described(array $invoice): array
    {
        return self::state($invoice) + ['currency' => strtoupper((string) ($invoice['currency_code'] ?? '')), 'customer_id' => (string) ($invoice['customer_id'] ?? '')];
    }

    /**
     * The minimal state kept of a Zoho invoice (§21.1); amounts as decimal strings.
     *
     * @return array{zoho_id: string, number: string, status: string, total: string, balance: string, date: string, exchange_rate: ?string}
     */
    private static function state(mixed $invoice): array
    {
        $invoice = is_array($invoice) ? $invoice : [];

        return [
            'zoho_id' => (string) ($invoice['invoice_id'] ?? ''),
            'number' => (string) ($invoice['invoice_number'] ?? ''),
            'status' => (string) ($invoice['status'] ?? InvoiceDocuments::DRAFT),
            'total' => Decimal::of($invoice['total'] ?? '0'),
            'balance' => Decimal::of($invoice['balance'] ?? $invoice['total'] ?? '0'),
            'date' => (string) ($invoice['date'] ?? ''),
            'exchange_rate' => is_numeric($invoice['exchange_rate'] ?? null) ? Decimal::of($invoice['exchange_rate']) : null,
        ];
    }

    /**
     * What of an order an invoice shows, and whose it is. Payment and fulfilment changes are not in it, so they
     * never touch the invoice; the customer data is kept as a hash only.
     */
    private static function hash(OrderSnapshot $order): string
    {
        $data = $order->toArray();

        return hash('sha256', json_encode([
            array_intersect_key($data, array_flip(['reference', 'currency', 'total', 'totals', 'lines', 'customer_id', 'guest_identity', 'customer', 'contact', 'billing_address', 'delivery_required', 'shipping_method', 'lang', 'domain'])),
            $order->shipping['cost'] ?? null,
            $order->shipping['country'] ?? $order->shipping['recipient_country'] ?? null,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Whose the order is, to tell later whether it got another customer; null when it names none. With the order in the
     * hash, so it does not link the orders of one customer.
     */
    private static function customerHash(OrderSnapshot $order): ?string
    {
        try {
            $identity = ContactIdentity::of($order);
        } catch (MappingException) {
            return null;
        }

        return hash('sha256', implode("\n", [ConnectionRouter::orderType($order), $order->localId, $identity->localType, $identity->localId]));
    }

    /**
     * Whether the order still has the customer its invoice was exported for. One that names nobody any more, e.g. made
     * anonymous in the shop, has no other customer. An invoice from before the hash was kept tells it only while its order is unchanged.
     *
     * @param array<string, mixed> $exported metadata of the invoice reference
     */
    public static function sameCustomer(OrderSnapshot $order, array $exported): bool
    {
        $now = self::customerHash($order);

        return $now === null || (isset($exported['customer_hash']) ? $exported['customer_hash'] === $now : ($exported['order_hash'] ?? null) === self::hash($order));
    }

    private function tolerance(OrderSnapshot $order, Connection $connection): string
    {
        return $this->builder->tolerance($connection, count($order->lines) + (isset($order->shipping['cost']) || $order->totals?->shippingGross !== null ? 1 : 0));
    }

    /** @param array<string, mixed> $metadata */
    private function attach(OrderSnapshot $order, Connection $connection, string $invoiceId, array $metadata): ExternalReference
    {
        return References::attach($this->references, new ReferenceBinding($this->query($order, $connection), $invoiceId, $metadata), ['invoice_id' => $invoiceId]);
    }

    private function query(OrderSnapshot $order, Connection $connection, string $entity = ConnectionRouter::INVOICE_ENTITY): ReferenceQuery
    {
        return new ReferenceQuery(ZohoConnections::PROVIDER, $entity, ConnectionRouter::orderType($order), $order->localId, $connection->id(), $connection->environment());
    }

    private function key(OrderSnapshot $order, Connection $connection, string $operation, ?string $qualifier = null): string
    {
        return ZohoOperations::key($connection->id(), $operation, ConnectionRouter::orderType($order) . '-' . $order->localId, $qualifier);
    }

    /** @return array<string, mixed> */
    private function receipt(ExternalReference $reference, object $row): array
    {
        $precision = CurrencyTable::exponent((string) $row->currency) ?? 2;

        return [
            'invoice_id' => (string) $row->zoho_id,
            'number' => (string) $row->zoho_number,
            'status' => (string) $row->status,
            'total' => Decimal::round((string) $row->total, $precision),
            'currency' => (string) $row->currency,
            'trigger' => (string) ($reference->metadata['trigger'] ?? ''),
            'adopted' => (bool) ($reference->metadata['adopted'] ?? false),
            'order_changed' => $row->drift_note === InvoiceDocuments::ORDER_CHANGED,
            'drift' => (bool) $row->drift_flag ? Decimal::round((string) $row->drift_amount, $precision) : null,
        ];
    }

    private function setting(Connection $connection, string $key, mixed $default = null): mixed
    {
        return Settings::get($connection, $this->package, $key, $default);
    }
}
