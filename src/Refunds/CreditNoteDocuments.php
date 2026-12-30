<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Refunds;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\DocumentChange;
use Elcreator\aFina\Documents\DocumentConflictException;
use Elcreator\aFina\Documents\DocumentDates;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentRegistry;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\DocumentTotals;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Documents\StatusReport;
use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\References\ExternalReference;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\DeferredException;
use Elcreator\aZoho\Exceptions\PolicyException;
use Elcreator\aZoho\Invoices\InvoiceBuilder;
use Elcreator\aZoho\Invoices\InvoiceDocuments;
use Elcreator\aZoho\Routing\ConnectionRouter;
use Elcreator\aZoho\Support\Clock;
use Elcreator\aZoho\Support\Decimal;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;

/**
 * The credit notes of an invoice in `azoho_documents`, which also hold the amount of one about to be sent, and the
 * credit note in aFina's document registry.
 */
final class CreditNoteDocuments
{
    public const TYPE = 'credit_note';

    /** `status` of a row that keeps the amount of a credit note Zoho has not confirmed yet. */
    public const PENDING = 'pending';

    private const ROLE = 'refund';

    /** When a refund looks again at an invoice that is being voided. */
    private const VOIDING_RETRY_SECONDS = 60;

    /** A credit note on its way is done in seconds. One still open after RUNNING_SECONDS lost its answer or waits for a person, so Zoho is asked less often. */
    private const RUNNING_RETRY_SECONDS = 60;
    private const RUNNING_SECONDS = 600;
    private const STUCK_RETRY_SECONDS = 3600;

    public function __construct(private readonly ?DocumentRegistry $registry, private readonly Clock $clock, private readonly ?LoggerInterface $logger = null)
    {
    }

    /** @return list<string> ids of the credit notes aZoho made for the invoice; also voided ones, which Zoho can open again */
    public function confirmed(Connection $connection, string $invoiceId): array
    {
        return array_map('strval', $this->rows($connection)->where('parent_zoho_id', $invoiceId)->whereNotIn('status', [self::PENDING, InvoiceDocuments::DELETED])->pluck('zoho_id')->all());
    }

    /** @return list<string> ids of the credit notes aZoho made for the invoice that were voided or deleted in Zoho since */
    public function withdrawn(Connection $connection, string $invoiceId): array
    {
        return array_map('strval', $this->rows($connection)->where('parent_zoho_id', $invoiceId)->whereIn('status', [InvoiceDocuments::VOID, InvoiceDocuments::DELETED])
            ->pluck('zoho_id')->all());
    }

    /** Whether a credit note of the invoice was sent, or is about to be, that Zoho has not confirmed yet. */
    public function pending(Connection $connection, string $invoiceId): bool
    {
        return $this->counted($connection, $invoiceId)->where('status', self::PENDING)->exists();
    }

    /**
     * What the credit notes of aZoho that stand, or may stand, take from the invoice together.
     *
     * @param string $refund the one to leave out
     * @param string|null $creditNoteId its id, once Zoho has it
     * @return array{credited: string, returned: string, pending: bool, unsure: string} `returned` is what they give back as money,
     *         `unsure` the part of `credited` that is still on its way
     */
    public function together(Connection $connection, string $invoiceId, string $refund, ?string $creditNoteId = null): array
    {
        $sum = ['credited' => '0', 'returned' => '0', 'pending' => false, 'unsure' => '0'];

        foreach ($this->counted($connection, $invoiceId)->whereNotIn('zoho_id', array_filter([self::pendingId($refund), $creditNoteId]))->get(['status', 'total', 'refund_total']) as $row) {
            $total = Decimal::of((string) $row->total);
            $sum['credited'] = Decimal::add($sum['credited'], $total);
            // One of an older version that is not settled yet may still give back all of it.
            $sum['returned'] = Decimal::add($sum['returned'], $row->refund_total === null ? $total : Decimal::of((string) $row->refund_total));

            if ($row->status === self::PENDING) {
                $sum['pending'] = true;
                $sum['unsure'] = Decimal::add($sum['unsure'], $total);
            }
        }

        return $sum;
    }

    /** Stores what a settled credit note of an older version gave back as money. */
    public function returned(Connection $connection, string $creditNoteId, string $amount): void
    {
        $this->rows($connection)->where('zoho_id', $creditNoteId)->whereNull('refund_total')->update(['refund_total' => $amount]);
    }

    /**
     * Keeps `$amount` of the invoice for a refund, and `$returned` of what was paid on it, so two refunds at once can
     * neither credit nor give back more than there is.
     *
     * @param string $elsewhere what others credited on the invoice in Zoho
     * @param \DateTimeImmutable $seen when reading the invoice began; a void since then may be missing in what was read
     * @return string|null the code of the PolicyException that forbids it
     * @throws DeferredException REFUND_INVOICE_VOIDING, REFUND_CREDIT_NOTE_RUNNING
     */
    public function reserve(Connection $connection, OrderSnapshot $order, string $refund, string $invoiceId, string $total, string $elsewhere, string $amount, string $paid, string $returned,
        \DateTimeImmutable $seen): ?string
    {
        return DB::connection()->transaction(function () use ($connection, $order, $refund, $invoiceId, $total, $elsewhere, $amount, $paid, $returned, $seen): ?string {
            // Every refund of the invoice passes here one after another, and so does its void.
            $invoice = $this->invoice($connection, $invoiceId)->lockForUpdate()->first();

            $this->assertNotVoiding($invoice, $order, $invoiceId, $seen);
            $others = $this->together($connection, $invoiceId, $refund);

            $over = Decimal::sub(Decimal::add($others['credited'], $elsewhere, $amount), $total);

            if (Decimal::cmp($over, '0') > 0) {
                Decimal::cmp($over, $others['unsure']) > 0 || throw $this->running($connection, $order, $invoiceId);

                return PolicyException::CREDIT_EXCEEDS_INVOICE;
            }

            if (Decimal::cmp(Decimal::add($others['returned'], $returned), $paid) > 0) {
                return PolicyException::REFUND_UNPAID;
            }

            $this->save($connection, $order, $invoiceId, self::pendingId($refund),
                ['status' => self::PENDING, 'total' => $amount, 'balance' => $amount, 'local_total' => $amount, 'refund_total' => $returned]);

            return null;
        });
    }

    /**
     * @param object|null $row the stored invoice
     * @throws DeferredException REFUND_INVOICE_VOIDING
     */
    public function assertNotVoiding(?object $row, OrderSnapshot $order, string $invoiceId, \DateTimeImmutable $seen): void
    {
        if (InvoiceDocuments::voidingAfter($row, $seen)) {
            throw new DeferredException(DeferredException::REFUND_INVOICE_VOIDING, "The Zoho invoice of order {$order->localId} is being voided.",
                ['order' => $order->localId, 'invoice_id' => $invoiceId], retryAt: $this->clock->now()->modify('+' . self::VOIDING_RETRY_SECONDS . ' seconds'));
        }
    }

    /** The wait for another credit note of the invoice that is not finished. */
    public function running(Connection $connection, OrderSnapshot $order, string $invoiceId): DeferredException
    {
        $now = $this->clock->now();
        // A finished one says nothing about the wait: only one still on its way, a draft, or one with money left on it.
        $recent = $this->counted($connection, $invoiceId)->where('created_at', '>', Carbon::instance($now)->subSeconds(self::RUNNING_SECONDS))
            ->where(static fn ($q) => $q->whereIn('status', [self::PENDING, InvoiceDocuments::DRAFT])->orWhere('balance', '!=', 0))->exists();

        return new DeferredException(DeferredException::REFUND_CREDIT_NOTE_RUNNING, "Another credit note of the Zoho invoice of order {$order->localId} is not finished yet.",
            ['order' => $order->localId, 'invoice_id' => $invoiceId], retryAt: $now->modify('+' . ($recent ? self::RUNNING_RETRY_SECONDS : self::STUCK_RETRY_SECONDS) . ' seconds'));
    }

    /** Zoho refused the credit note, so the amount is free again. */
    public function release(Connection $connection, string $refund): void
    {
        $this->rows($connection)->where('zoho_id', self::pendingId($refund))->delete();
    }

    /** @param array{zoho_id: string, number: string, status: string, total: string, balance: string} $creditNote as Zoho has it */
    public function store(Connection $connection, OrderSnapshot $order, ExternalReference $reference, array $creditNote): void
    {
        DB::connection()->transaction(function () use ($connection, $order, $reference, $creditNote): void {
            $this->save($connection, $order, (string) $reference->metadata['invoice_id'], $creditNote['zoho_id'], [
                'external_ref_id' => $reference->id,
                'zoho_number' => $creditNote['number'],
                'status' => $creditNote['status'],
                'finalized' => $creditNote['status'] !== InvoiceDocuments::DRAFT,
                'total' => $creditNote['total'],
                'balance' => $creditNote['balance'],
                'local_total' => (string) $reference->metadata['amount'],
            ] + (isset($reference->metadata['return']) ? ['refund_total' => (string) $reference->metadata['return']] : []));
            $this->release($connection, $reference->local->localId);
        });
    }

    /**
     * A credit note voided or deleted in Zoho is cancelled in aFina's documents too.
     *
     * @param array{status: string, total: string, balance: string}|null $creditNote as Zoho has it now; null when it was deleted
     */
    public function refresh(Connection $connection, string $creditNoteId, ?array $creditNote): void
    {
        $now = Carbon::instance($this->clock->now());
        $this->rows($connection)->where('zoho_id', $creditNoteId)->update(['last_seen_at' => $now, 'updated_at' => $now]
            + ($creditNote === null ? ['status' => InvoiceDocuments::DELETED] : array_intersect_key($creditNote, ['status' => true, 'total' => true, 'balance' => true])));

        if ($creditNote === null || $creditNote['status'] === InvoiceDocuments::VOID) {
            $this->cancel($connection, $creditNoteId, $creditNote === null ? 'deleted' : 'void');
        }
    }

    /**
     * aFina's ids of aZoho's credit notes of the invoice that were voided or deleted in Zoho, each cancelled in aFina's
     * documents, also one seen before aZoho did that.
     *
     * @return list<string>
     */
    public function voided(Connection $connection, string $invoiceId): array
    {
        $deleted = array_flip(array_map('strval', $this->rows($connection)->where('parent_zoho_id', $invoiceId)->where('status', InvoiceDocuments::DELETED)->pluck('zoho_id')->all()));

        return array_values(array_filter(array_map(fn (string $id) => $this->cancel($connection, $id, isset($deleted[$id]) ? 'deleted' : 'void'), $this->withdrawn($connection, $invoiceId))));
    }

    /** Whether aFina's documents hold the credit note as cancelled. */
    public function cancelled(Connection $connection, string $creditNoteId): bool
    {
        return (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $connection->id(), $connection->environment(), $creditNoteId)?->status() === DocumentStatus::CANCELLED;
    }

    /** @return string|null aFina's id of the credit note, cancelled now or before; null when aFina does not hold it */
    public function cancel(Connection $connection, string $creditNoteId, string $reason): ?string
    {
        $document = (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $connection->id(), $connection->environment(), $creditNoteId);

        if ($document !== null && $this->registry !== null && $document->status() !== DocumentStatus::CANCELLED) {
            $this->registry->transition($document->id, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, reason: $reason, source: ZohoConnections::PROVIDER));
        }

        return $document?->id;
    }

    /**
     * The credit note in aFina's registry, linked to the invoice it corrects, its order and its payment.
     *
     * @return string|null aFina's id of the credit note; null without a registry
     */
    public function register(Connection $connection, OrderSnapshot $order, ExternalReference $reference, IntegrationEvent $event): ?string
    {
        if ($this->registry === null) {
            return null;
        }

        $metadata = $reference->metadata ?? [];
        $country = strtoupper((string) ($connection->config()['organization']['country_code'] ?? ''));
        $currency = (string) $metadata['currency'];
        $exponent = CurrencyTable::exponent($currency);
        $total = $exponent === null ? null : Money::fromDecimalString(Decimal::round((string) $metadata['amount'], $exponent), $currency);
        $invoice = (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $connection->id(), $connection->environment(), (string) $metadata['invoice_id']);

        try {
            return $this->registry->record(new DocumentChange(
                provider: ZohoConnections::PROVIDER,
                environment: $connection->environment(),
                kind: LegalDocument::CREDIT_NOTE,
                externalId: $reference->externalId,
                connectionId: $connection->id(),
                issuerId: 'zoho:' . ($connection->config()['organization_id'] ?? ''),
                jurisdiction: preg_match('/^[A-Z]{2}$/D', $country) === 1 ? $country : null,
                number: (string) $metadata['number'] !== '' ? (string) $metadata['number'] : null,
                dates: new DocumentDates(InvoiceBuilder::zone($connection)->getName(), (string) $metadata['date']),
                totals: $total === null ? null : new DocumentTotals($total),
                links: array_values(array_filter([
                    DocumentLink::order($order->source, $order->localId),
                    $invoice === null ? null : DocumentLink::document($invoice->id, 'corrects'),
                    $event->source_entity_type === 'payment' ? DocumentLink::payment($event->source_entity_id, 'refund') : null,
                ])),
                identifiers: (string) $metadata['customer_id'] !== '' ? [InvoiceDocuments::CONTACT_IDENTIFIER => (string) $metadata['customer_id']] : [],
            ))->document->id;
        } catch (DocumentConflictException $e) {
            $this->logger?->warning('aZoho: the credit note differs from the one recorded as issued', ['creditnote_id' => $reference->externalId, 'fields' => $e->fields]);
        }

        return (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $connection->id(), $connection->environment(), $reference->externalId)?->id;
    }

    public function invoice(Connection $connection, string $invoiceId): \Illuminate\Database\Query\Builder
    {
        return DB::table(InvoiceDocuments::TABLE)->where(['connection_id' => $connection->id(), 'doc_type' => InvoiceDocuments::TYPE, 'zoho_id' => $invoiceId]);
    }

    private function rows(Connection $connection): \Illuminate\Database\Query\Builder
    {
        return DB::table(InvoiceDocuments::TABLE)->where(['connection_id' => $connection->id(), 'doc_type' => self::TYPE]);
    }

    private function counted(Connection $connection, string $invoiceId): \Illuminate\Database\Query\Builder
    {
        return $this->rows($connection)->where('parent_zoho_id', $invoiceId)->whereNotIn('status', [InvoiceDocuments::VOID, InvoiceDocuments::DELETED]);
    }

    /** @param array<string, mixed> $values */
    private function save(Connection $connection, OrderSnapshot $order, string $invoiceId, string $zohoId, array $values): void
    {
        $now = Carbon::instance($this->clock->now());
        $values += ['role' => self::ROLE, 'parent_zoho_id' => $invoiceId, 'local_type' => ConnectionRouter::orderType($order), 'local_id' => $order->localId,
            'currency' => strtoupper($order->currency), 'last_seen_at' => $now, 'updated_at' => $now];

        if ($this->rows($connection)->where('zoho_id', $zohoId)->update($values) === 0) {
            DB::table(InvoiceDocuments::TABLE)->insertOrIgnore(['connection_id' => $connection->id(), 'doc_type' => self::TYPE, 'zoho_id' => $zohoId, 'created_at' => $now] + $values);
        }
    }

    private static function pendingId(string $refund): string
    {
        return 'pending-' . substr(hash('sha256', $refund), 0, 40);
    }
}
