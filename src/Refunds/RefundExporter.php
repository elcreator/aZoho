<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Refunds;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Documents\Corrections\CorrectionException;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\References\ExternalReference;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Delivery\Consumers;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\ConflictException;
use Elcreator\aZoho\Exceptions\DeferredException;
use Elcreator\aZoho\Exceptions\InDoubtException;
use Elcreator\aZoho\Exceptions\PolicyException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Exceptions\ValidationException;
use Elcreator\aZoho\Http\ZohoClientFactory;
use Elcreator\aZoho\Http\ZohoHttpClient;
use Elcreator\aZoho\Invoices\InvoiceDocuments;
use Elcreator\aZoho\Invoices\InvoiceExporter;
use Elcreator\aZoho\Operations\ZohoOperations;
use Elcreator\aZoho\Payments\PaymentExporter;
use Elcreator\aZoho\Support\Decimal;
use Elcreator\aZoho\Support\References;
use Elcreator\aZoho\Support\Settings;
use Elcreator\aZoho\Vouchers\OrderVouchers;
use Elcreator\aZoho\Vouchers\VoucherUses;
use Illuminate\Support\Facades\DB;

/**
 * One refund becomes one Zoho credit note per order (§17): created from the order's invoice and refunded by what the
 * customer got back. Only the refund of a cancelled order credits more: all that is left of the invoice, whose unpaid
 * part is applied to it. What goes where is decided once, before the credit note is made, and kept with it. Each step
 * is an operation of its own. A repeated event walks them again and finds the done ones done; after a lost answer Zoho
 * is read before anything is sent again.
 */
final class RefundExporter
{
    public const ENTITY = 'zoho.books.creditnote';

    /** What the last create sent, so a lost answer is looked up by that. */
    private const ATTEMPT = 'azoho.creditnote_attempt';

    public const LOCAL_TYPE = 'refund_fact';

    /** `refund.export`: nothing in Zoho | credit notes of aZoho | tasks for the accountant, who makes them in Zoho. */
    public const OFF = 'off';
    public const AUTO = 'auto';
    public const ACCOUNTANT = 'accountant';

    private const PREFIX = 'REFUND-';

    /** Each try reads the invoice and its credit notes in Zoho again. */
    private const LEDGER_RETRY_SECONDS = 3600;
    /** Pages of 200 of a customer's credit notes read before one is made; more holds the refund for a person. */
    private const SIMILAR_PAGES = 3;
    private const MAX_REFERENCE = 50;

    /** Shop payment statuses. */
    private const PAID = 3;
    private const REFUNDED = 6;
    private const DISPUTED = 8;

    /**
     * @param array<string, mixed> $package `cms.settings.aZoho`
     * @param (\Closure(OrderSnapshot): void)|null $onSettled runs whenever a refund left its credit note settled in Zoho
     */
    public function __construct(
        private readonly InvoiceExporter $invoices,
        private readonly PaymentExporter $payments,
        private readonly CreditNoteBuilder $builder,
        private readonly CreditNoteDocuments $documents,
        private readonly ZohoClientFactory $clients,
        private readonly ExternalReferenceRepository $references,
        private readonly ZohoOperations $operations,
        private readonly array $package,
        private readonly ?\Closure $onSettled = null,
        private readonly ?AccountantRefunds $accountant = null,
        private readonly ?LedgerCorrections $ledger = null,
    ) {
    }

    /** aFina's correction ledger, when this aFina has one and its tables are there. */
    public function ledger(): ?LedgerCorrections
    {
        return $this->ledger?->installed() ? $this->ledger : null;
    }

    /** Whether aZoho makes the credit notes itself. */
    public function enabled(Connection $connection): bool
    {
        return $this->mode($connection) === self::AUTO;
    }

    public function mode(Connection $connection): string
    {
        $mode = Settings::get($connection, $this->package, 'refund.export', self::OFF);

        // Earlier versions took a bool; a value aZoho does not know makes nothing.
        return match (true) {
            $mode === true, $mode === self::AUTO => self::AUTO,
            $mode === self::ACCOUNTANT => self::ACCOUNTANT,
            default => self::OFF,
        };
    }

    /**
     * @return array<string, mixed> what was recorded for the order, for the delivery receipt; no personal data
     * @throws AZohoException
     */
    public function record(Connection $connection, IntegrationEvent $event, OrderSnapshot $order): array
    {
        if ($this->mode($connection) !== self::AUTO) {
            return $this->accountant?->record($connection, $event, $order) ?? ['skipped' => 'refund_export_off', 'order' => $order->localId];
        }

        $refunded = PaymentExporter::amount($event);
        $shares = PaymentExporter::shares($event, $refunded, PolicyException::SPLIT_REFUND);
        $share = new Money($shares[PaymentExporter::key($order->source, $order->localId)] ?? 0, $refunded->currency);

        if ($share->amount_minor <= 0) {
            return ['skipped' => 'no_share', 'order' => $order->localId];
        }

        $refund = self::identity($event, $order, count($shares) === 1);
        $reference = $this->references->find($this->query($refund, $connection));

        if ($reference === null) {
            $exportable = InvoiceExporter::exportable($order);
            $invoice = $exportable ? $this->invoices->reference($order, $connection) : $this->invoices->adoptLost($order, $connection);

            if ($invoice === null && !$exportable) {
                // Cancelled before it was invoiced: there is nothing to credit, and no invoice to wait for.
                return ['skipped' => InvoiceExporter::SKIPPED_STATUS, 'order' => $order->localId];
            }

            if ($invoice === null) {
                throw new DeferredException(DeferredException::REFUND_INVOICE_MISSING, "Order {$order->localId} has no Zoho invoice yet.", ['order' => $order->localId],
                    Consumers::invoiceSubject($order->source, $order->localId));
            }

            $customerId = (string) ($invoice->metadata['contact_id'] ?? '');

            if (($held = $this->accountant?->blocking($connection, $refund, $invoice->externalId, $customerId, $share) ?? $this->handMade($connection, $order, $refund, $customerId, $share)) !== null) {
                return isset($held['task']) ? ['skipped' => 'accountant_task', 'order' => $order->localId, 'task' => $held['task']]
                    : throw new PolicyException(PolicyException::CREDIT_SIMILAR, "Zoho credit note {$held['number']} made by hand may be the one of this refund.",
                        ['order' => $order->localId, 'invoice_id' => $invoice->externalId, 'creditnote_id' => $held['creditnote_id']]);
            }

            $reference = $this->create($connection, $event, $order, $refund, $share, $invoice->externalId, count($shares) === 1);
        }

        if (($reference->metadata['settled'] ?? false) !== true) {
            if (($task = $this->accountant?->forRefund($connection, $refund)) !== null) {
                // Its credit note was voided before it was settled, and one made by hand took its place.
                return ['skipped' => 'accountant_task', 'order' => $order->localId, 'task' => (int) $task->id];
            }

            $reference = $this->settle($connection, $event, $order, $refund, $reference);
        }

        // On every run, so one that ended right before this is made up for.
        $this->invoices->refresh($connection, (string) $reference->metadata['invoice_id']);

        if ($this->onSettled !== null) {
            ($this->onSettled)($order);
        }

        return self::receipt($reference, $order);
    }

    /**
     * Credits what is left of the invoice of a cancelled order, once everything paid on it was given back by earlier
     * refunds: no event of a refund will come for the part nobody paid.
     *
     * @param IntegrationEvent $event the cancellation
     * @return bool false when no refund of the invoice was recorded, or this was done before
     * @throws AZohoException when it is not certain, or a step failed
     */
    public function creditRest(Connection $connection, IntegrationEvent $event, OrderSnapshot $order, string $invoiceId): bool
    {
        // One for each invoice, so another cancellation of the order never makes a second one.
        $refund = 'cancel-' . substr(hash('sha256', $connection->id() . "\n" . $invoiceId), 0, 40);

        if (!$this->enabled($connection)) {
            return false;
        }

        $reference = $this->references->find($this->query($refund, $connection));

        if ($reference === null) {
            if ($this->attempt($refund, $connection) === null && Decimal::cmp($this->documents->together($connection, $invoiceId, $refund)['returned'], '0') <= 0) {
                return false;
            }

            $reference = $this->create($connection, $event, $order, $refund, null, $invoiceId, true);
        }

        if (($reference->metadata['settled'] ?? false) === true) {
            return false;
        }

        $this->settle($connection, $event, $order, $refund, $reference);
        $this->invoices->refresh($connection, $invoiceId);

        return true;
    }

    /**
     * Whether credit notes cover the whole invoice, as Zoho has them now. One aZoho made counts once it is settled and
     * used up, one made by hand as far as it is applied to the invoice.
     *
     * @param array<string, mixed> $invoice as Zoho has it now
     * @return bool|null null while a credit note aZoho made is not settled
     * @throws PolicyException CREDITS_UNCLEAR for a voided credit note opened again in Zoho, which aFina holds as cancelled
     */
    public function credited(Connection $connection, string $invoiceId, array $invoice): ?bool
    {
        if ($this->documents->pending($connection, $invoiceId)) {
            return null;
        }

        $total = Decimal::of($invoice['total'] ?? '0');
        $credited = Decimal::of($invoice['credits_applied'] ?? '0');

        foreach ($this->documents->confirmed($connection, $invoiceId) as $id) {
            $creditNote = $this->read($connection, $id);
            $this->documents->refresh($connection, $id, $creditNote);

            if ($creditNote === null || $creditNote['status'] === InvoiceDocuments::VOID) {
                continue;
            }

            $this->assertNotReopened($connection, $id, $creditNote, 'Zoho invoice ' . ($invoice['invoice_number'] ?? $invoiceId), $invoiceId);
            $metadata = array_values($this->references->reverseMany(ZohoConnections::PROVIDER, self::ENTITY, [$id], $connection->id(), $connection->environment()))[0]->metadata ?? [];

            if (($metadata['settled'] ?? false) !== true || $creditNote['status'] === InvoiceDocuments::DRAFT || Decimal::cmp($creditNote['balance'], '0') !== 0) {
                return null;
            }

            // What went to the invoice is in its `credits_applied` already.
            $credited = Decimal::add($credited, Decimal::sub($creditNote['total'], (string) ($metadata['applied'] ?? '0')));
        }

        $this->assertAccountantNotReopened($connection, 'Zoho invoice ' . ($invoice['invoice_number'] ?? $invoiceId), $invoiceId);
        $this->withdrawVoided($connection, $invoiceId);

        // The accountant's credit notes that were found to fit their refunds.
        $credited = Decimal::add($credited, $this->accountant?->refundedCredits($connection, $invoiceId) ?? '0');

        return Decimal::cmp($total, '0') > 0 && Decimal::cmp($credited, $total) >= 0;
    }

    /** Notes that Zoho has a credit note of aZoho as void, once, after reading it; the ones made by hand for its invoice are then read again, as one may replace it. */
    public function voidedInZoho(Connection $connection, string $creditNoteId): void
    {
        $row = DB::table(InvoiceDocuments::TABLE)->where(['connection_id' => $connection->id(), 'doc_type' => CreditNoteDocuments::TYPE, 'zoho_id' => $creditNoteId])->first();

        if ($row === null || in_array($row->status, [InvoiceDocuments::VOID, InvoiceDocuments::DELETED], true)) {
            return;
        }

        $creditNote = $this->read($connection, $creditNoteId);

        // First, so a run that ends in between does it again.
        $invoice = (string) $row->parent_zoho_id;
        $this->accountant?->notes($connection)->whereNull('task_id')->whereNotIn('status', [InvoiceDocuments::VOID, InvoiceDocuments::DELETED])
            ->where(static fn ($q) => $q->where('invoice_id', $invoice)->orWhere('applied', 'like', '%' . json_encode($invoice) . '%')->orWhere('reference', 'like', self::PREFIX . '%'))
            ->update(['state' => CreditNoteDiscovery::DUE, 'updated_at' => Carbon::instance($this->clients->clock()->now())->setTimezone('UTC')->format('Y-m-d H:i:s')]);
        $this->documents->refresh($connection, $creditNoteId, $creditNote);
    }

    /**
     * The credit note made by hand in the place of one aZoho made for a refund, which was voided or deleted in Zoho: the refund becomes the
     * accountant's task, so the hand-made one is compared, recorded and settled like any other. Only when it is certain: it has the
     * reference of that refund, or exactly one voided credit note of the same invoice, currency and amount has no replacement yet and no
     * other credit note made by hand could be it.
     *
     * @throws AZohoException when Zoho does not tell what became of aZoho's credit note
     */
    public function replaced(Connection $connection, object $note): ?object
    {
        if ($this->accountant === null) {
            return null;
        }

        $named = str_starts_with((string) $note->reference, self::PREFIX);

        if ($named) {
            $made = $this->named($connection, $note);
        } else {
            $made = array_filter($this->madeFor($connection, $note), static fn (ExternalReference $r) => $note->total !== null && ($r->metadata['currency'] ?? null) === $note->currency
                && Decimal::cmp(Decimal::of($r->metadata['amount'] ?? '0'), Decimal::of($note->total)) === 0);
        }

        // The rest of a cancelled order has no refund that could settle it.
        $made = array_filter($made, fn (ExternalReference $r) => Decimal::cmp(Decimal::of($r->metadata['return'] ?? '0'), '0') > 0 && $this->accountant->forRefund($connection, $r->local->localId) === null);

        if ($made === [] || (!$named && $this->accountant->rival($connection, $note))) {
            return null;
        }

        $gone = [];

        foreach ($made as $reference) {
            $creditNote = $this->read($connection, $reference->externalId);
            $this->documents->refresh($connection, $reference->externalId, $creditNote);

            if ($creditNote === null || $creditNote['status'] === InvoiceDocuments::VOID) {
                $gone[] = $reference;
            }
        }

        $row = count($gone) !== 1 ? null
            : DB::table(InvoiceDocuments::TABLE)->where(['connection_id' => $connection->id(), 'doc_type' => CreditNoteDocuments::TYPE, 'zoho_id' => $gone[0]->externalId])->first();

        if ($row === null) {
            return null;
        }

        $metadata = $gone[0]->metadata;
        $document = (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $connection->id(), $connection->environment(), $gone[0]->externalId);
        $payments = array_values(array_filter($document?->linksOf(DocumentLink::PAYMENT) ?? [], static fn (DocumentLink $link) => $link->relation === 'refund'));
        $original = $document === null ? null : LedgerCorrections::original($connection, (string) $metadata['invoice_id']);
        // One of an earlier version keeps neither with it: aFina's documents and ledger tell.
        $payment = (string) ($metadata['payment_id'] ?? $payments[0]->id ?? '');

        if ($payment === '') {
            return null;
        }

        // How the money went back is not kept, so the payment mode and the account are not compared.
        return $this->accountant->replace($connection, $gone[0]->local->localId, [
            'payment_id' => $payment,
            'local_type' => (string) $row->local_type,
            'local_id' => (string) $row->local_id,
            'invoice_id' => (string) $metadata['invoice_id'],
            'invoice_number' => $this->documents->invoice($connection, (string) $metadata['invoice_id'])->value('zoho_number'),
            'customer_id' => (string) $metadata['customer_id'],
            'currency' => (string) $metadata['currency'],
            'amount' => (string) $metadata['amount'],
            'returned' => (string) $metadata['return'],
            'refunded_on' => $metadata['date'] ?? null,
            'afina_refund_id' => $metadata['afina_refund_id'] ?? ($original === null ? null : $this->ledger()?->refundOf($original, $document->id)),
        ]);
    }

    /**
     * aZoho's own credit note of the refund whose reference the credit note made by hand has.
     *
     * @return array<ExternalReference> none when the reference names no such refund
     */
    public function named(Connection $connection, object $note): array
    {
        $named = (string) $note->reference;

        if (!str_starts_with($named, self::PREFIX)) {
            return [];
        }

        // A long refund id is hashed in the reference, so it is found through the invoice only.
        return array_filter($this->madeFor($connection, $note), static fn (ExternalReference $r) => self::reference($r->local->localId) === $named)
            ?: array_filter([$this->references->find($this->query(substr($named, strlen(self::PREFIX)), $connection))]);
    }

    /** @return list<ExternalReference> aZoho's own credit notes of the invoices the credit note is for */
    private function madeFor(Connection $connection, object $note): array
    {
        $invoices = AccountantRefunds::invoicesOf($note);
        $ids = $invoices === [] ? [] : DB::table(InvoiceDocuments::TABLE)->where(['connection_id' => $connection->id(), 'doc_type' => CreditNoteDocuments::TYPE])
            ->whereIn('parent_zoho_id', $invoices)->where('status', '!=', CreditNoteDocuments::PENDING)->pluck('zoho_id')->map('strval')->all();

        return $ids === [] ? [] : array_values($this->references->reverseMany(ZohoConnections::PROVIDER, self::ENTITY, $ids, $connection->id(), $connection->environment()));
    }

    /** Creates the credit note, or finds the one an interrupted run created, and keeps its reference. */
    private function create(Connection $connection, IntegrationEvent $event, OrderSnapshot $order, string $refund, ?Money $share, string $invoiceId, bool $single): ExternalReference
    {
        $client = $this->clients->forConnection($connection);
        $ambiguous = [];
        $result = $this->write($connection, 'creditnote.create', ZohoOperations::key($connection->id(), 'creditnote.create', 'refund-' . $refund),
            ['refund' => $refund, 'order' => $order->localId] + ($share === null ? ['invoice_id' => $invoiceId] : ['amount_minor' => $share->amount_minor, 'currency' => $share->currency]),
            fn (): array => $this->send($client, $connection, $event, $order, $refund, $share, $invoiceId, $single),
            function () use ($client, $connection, $refund, &$ambiguous): Recovery {
                $sent = $this->attempt($refund, $connection);

                if ($sent === null) {
                    return Recovery::absent();
                }

                // Not by the customer, whom a merge of contacts in Zoho may have replaced.
                $response = $client->get('/creditnotes', ['reference_number' => $sent['reference']]);
                $rows = $response->json('creditnotes');

                if (!is_array($rows) || (bool) $response->json('page_context.has_more_page', false)) {
                    return Recovery::inconclusive('Zoho returned no complete list of credit notes for the reference.');
                }

                // Zoho may ignore a filter it does not take; the reference is of this refund only.
                $found = array_map(self::state(...), array_values(array_filter($rows, static fn ($row) => is_array($row) && (string) ($row['reference_number'] ?? '') === $sent['reference'])));
                $ambiguous = count($found) > 1 ? array_column($found, 'zoho_id') : [];

                return match (count($found)) {
                    0 => Recovery::absent(),
                    1 => Recovery::found(['zoho_id' => $found[0]['zoho_id'], 'number' => $found[0]['number'], 'adopted' => true]),
                    default => Recovery::inconclusive('Zoho holds several credit notes with the reference.'),
                };
            }, $ambiguous);

        return $this->attach($this->query($refund, $connection), (string) $result['zoho_id'],
            ($this->attempt($refund, $connection) ?? []) + ['number' => (string) ($result['number'] ?? ''), 'adopted' => (bool) ($result['adopted'] ?? false)]);
    }

    /**
     * Checks the invoice as Zoho has it now, keeps the amount of it and sends the credit note.
     *
     * @param Money|null $share what the customer got back; null to credit the rest of the invoice of a cancelled order
     * @return array{zoho_id: string, number: string}
     */
    private function send(ZohoHttpClient $client, Connection $connection, IntegrationEvent $event, OrderSnapshot $order, string $refund, ?Money $share, string $invoiceId, bool $single): array
    {
        $seen = $this->clients->clock()->now();
        $invoice = $this->invoices->raw($connection, $invoiceId);
        $label = 'Zoho invoice ' . ($invoice['invoice_number'] ?? $invoiceId) . " of order {$order->localId}";
        $context = ['order' => $order->localId, 'invoice_id' => $invoiceId];

        if ($invoice === null) {
            throw new PolicyException(PolicyException::REFUND_INVOICE_DELETED, "{$label} was deleted.", $context);
        }

        match ((string) ($invoice['status'] ?? InvoiceDocuments::DRAFT)) {
            InvoiceDocuments::VOID => throw new PolicyException(PolicyException::REFUND_ON_VOID, "{$label} is void.", $context),
            InvoiceDocuments::DRAFT => throw new PolicyException(PolicyException::REFUND_ON_DRAFT, "{$label} is a draft.", $context),
            default => null,
        };

        $currency = strtoupper((string) ($invoice['currency_code'] ?? ''));

        $refunded = $share?->currency ?? strtoupper($order->currency);

        if ($currency !== $refunded || strtoupper($order->currency) !== $currency) {
            throw new ValidationException(ValidationException::REFUND_CURRENCY, "The refund is in {$refunded}, {$label} in {$currency}.", $context);
        }

        $return = PaymentExporter::plain($share?->toDecimalString() ?? '0', $currency);
        $rate = $this->rate($connection, $invoice, $currency);
        $standing = $this->standing($connection, $order, $invoiceId, $invoice, $label);
        $invoice = $standing['invoice'];
        $this->documents->assertNotVoiding($this->documents->invoice($connection, $invoiceId)->first(), $order, $invoiceId, $seen);
        ['amount' => $amount, 'apply' => $apply, 'rest' => $rest] = $this->plan($connection, $order, $refund, $invoiceId, $standing, $share === null ? null : $return, $label);
        $named = array_values(array_filter((array) ($event->payload['lines'] ?? []), is_array(...)));

        // The lines of a gift card belong to all of the others, so what part of the tax a partial refund returns is not known.
        if (!$rest && Decimal::cmp($amount, Decimal::of($invoice['total'] ?? '0')) !== 0 && OrderVouchers::applied($this->invoices->reference($order, $connection)?->metadata)->uses !== []) {
            throw new PolicyException(PolicyException::PARTIAL_REFUND, 'The refund is for a part of an invoice with the lines of a gift card.', $context + ['amount' => $amount]);
        }

        $payload = $this->builder->build($invoice, $order, $connection, $amount, $named, $single, $rest ? $standing['lines'] : null);

        if (Decimal::cmp($return, '0') > 0) {
            // A credit note that could not be refunded for a missing mapping is not made at all.
            $this->account($event, $connection);
        }

        $refused = $this->documents->reserve($connection, $order, $refund, $invoiceId, Decimal::of($invoice['total'] ?? '0'), $standing['elsewhere'], $amount, Decimal::of($invoice['payment_made']), $return, $seen);

        if ($refused !== null) {
            throw new PolicyException($refused, $refused === PolicyException::REFUND_UNPAID ? "Zoho shows less than {$return} paid and not returned yet on {$label}."
                : "Less than {$amount} of {$label} is left to credit.", $context + ['amount' => $amount]);
        }

        $reserved = $this->reserveCorrection($connection, $refund, $invoiceId, $invoice, $payload, $amount, $currency, $context);

        $sent = [
            'reference' => self::reference($refund),
            'customer_id' => (string) ($invoice['customer_id'] ?? ''),
            'invoice_id' => $invoiceId,
            'date' => $this->payments->date($event, $connection, 'refunded_at'),
            'amount' => $amount,
            'return' => $return,
            'apply' => $apply,
            'currency' => $currency,
            'rate' => $rate,
            // For the task of the refund, when a credit note made by hand replaces this one.
            'payment_id' => mb_substr($event->source_entity_id, 0, 64),
            'afina_refund_id' => trim((string) ($event->payload['refund_id'] ?? '')) ?: null,
        ];
        $body = ['customer_id' => $sent['customer_id'], 'reference_number' => $sent['reference'], 'date' => $sent['date']]
            + ($rate === null ? [] : ['exchange_rate' => (float) $rate]) + $payload;

        try {
            $this->attach($this->query($refund, $connection, self::ATTEMPT), 'attempt-' . hash('sha256', $connection->id() . "\n" . $refund), $sent);
            $creditNote = self::state($client->post('/creditnotes', $body)->json('creditnote', []));
        } catch (InDoubtException $e) {
            throw $e;
        } catch (AZohoException $e) {
            $this->documents->release($connection, $refund);
            $reserved === null || $this->ledger?->abandon($reserved, self::refused($e) ? LedgerCorrections::ISSUER_REFUSED : LedgerCorrections::NOT_SENT);

            throw $e;
        }

        if ($creditNote['zoho_id'] === '') {
            throw new InDoubtException('Zoho accepted the credit note without returning its id.');
        }

        return ['zoho_id' => $creditNote['zoho_id'], 'number' => $creditNote['number']];
    }

    /**
     * What a credit note is made of, so that nothing is decided again once Zoho has it. The money of the refund goes back
     * from it. When the order is cancelled and this returns the last of what was paid, it takes all that is left of the
     * invoice and the unpaid part is applied; a refund alone never cancels an order.
     *
     * @param array{invoice: array<string, mixed>, elsewhere: string, lines: list<list<array<string, mixed>>>, settled: bool} $standing
     * @param string|null $return what the customer got back; null when earlier refunds returned everything
     * @return array{amount: string, apply: string, rest: bool}
     */
    private function plan(Connection $connection, OrderSnapshot $order, string $refund, string $invoiceId, array $standing, ?string $return, string $label): array
    {
        $invoice = $standing['invoice'];
        $context = ['order' => $order->localId, 'invoice_id' => $invoiceId];
        $currency = strtoupper($order->currency);
        $others = $this->documents->together($connection, $invoiceId, $refund);
        $left = Decimal::sub(Decimal::of($invoice['total'] ?? '0'), $others['credited']);

        if ($return !== null && Decimal::cmp(Decimal::add($standing['elsewhere'], $return), $left) > 0) {
            Decimal::cmp(Decimal::add($standing['elsewhere'], $return), Decimal::add($left, $others['unsure'])) > 0 || throw $this->documents->running($connection, $order, $invoiceId);

            throw new PolicyException(PolicyException::CREDIT_EXCEEDS_INVOICE, "Less than {$return} of {$label} is left to credit.", $context + ['amount' => $return]);
        }

        $paid = $this->paid($invoice, $label, $context);
        $over = Decimal::cmp(Decimal::add($others['returned'], $return ?? '0'), $paid);

        if ($over > 0) {
            throw new PolicyException(PolicyException::REFUND_UNPAID, 'Zoho shows ' . PaymentExporter::plain($paid, $currency) . " paid on {$label}, the shop returned more.", $context);
        }

        $cancelled = $over === 0 && Decimal::cmp($paid, '0') > 0 && Decimal::cmp($standing['elsewhere'], '0') === 0 && $this->invoices->stillCancelled($order);
        $apply = Decimal::sub($left, $return ?? '0');
        $unpaid = Decimal::cmp($apply, '0') > 0;

        // The refund is then credited like one of an order that goes on, and the unpaid part is left to a person.
        if ($cancelled && $unpaid && Settings::get($connection, $this->package, 'cancel.unpaid', 'void') !== 'void') {
            $cancelled = $return !== null ? false
                : throw new PolicyException(PolicyException::CANCEL_MANUAL, "The unpaid part of {$label} is left to you.", $context);
        }

        if (!$cancelled) {
            return $return !== null ? ['amount' => $return, 'apply' => '0', 'rest' => false]
                : throw new PolicyException(PolicyException::CREDITS_UNCLEAR, "What is left of {$label} cannot be credited: money is left on it, it has credits made by hand, or the order is no longer cancelled.", $context);
        }

        if (!$standing['settled'] || $others['pending']) {
            // A cancellation waits under its own code, AZOHO_POLICY_CANCEL_WITH_PAYMENTS.
            throw $return !== null ? $this->documents->running($connection, $order, $invoiceId) : new PolicyException(PolicyException::CREDITS_UNCLEAR, "Another credit note of {$label} is not settled yet.", $context);
        }

        // Also when Zoho wrote a part off.
        if (!is_numeric($invoice['balance'] ?? null) || Decimal::cmp(Decimal::of($invoice['balance']), $apply) !== 0) {
            throw new PolicyException(PolicyException::CREDITS_UNCLEAR, "What is left to pay on {$label} is not what its payments and credit notes leave.", $context);
        }

        if ($unpaid && $this->unrecorded($order, $connection, $paid, $return === null)) {
            throw new PolicyException(PolicyException::REFUND_UNPAID, "The shop received money for order {$order->localId} that Zoho does not show on the invoice, keeps some of it, or does not tell that all of it was returned.", $context);
        }

        // The payments agree that all was returned, the status of the order does not: a person looks first.
        if ($unpaid && $order->paymentStatus !== self::REFUNDED) {
            return $return !== null ? ['amount' => $return, 'apply' => '0', 'rest' => false]
                : throw new PolicyException(PolicyException::REFUND_UNPAID, "All that was paid on {$label} was returned, but the shop does not have the order as refunded.", $context);
        }

        return ['amount' => PaymentExporter::plain($left, $currency), 'apply' => PaymentExporter::plain($apply, $currency), 'rest' => true];
    }

    /**
     * What Zoho shows as paid on the invoice; what credit notes gave back does not lower it.
     *
     * @param array<string, mixed> $invoice
     * @param array<string, mixed> $context
     */
    private function paid(array $invoice, string $label, array $context): string
    {
        return is_numeric($invoice['payment_made'] ?? null) ? Decimal::of($invoice['payment_made'])
            : throw new PolicyException(PolicyException::REFUND_UNPAID, "Zoho does not tell what was paid on {$label}.", $context);
    }

    /**
     * Whether the shop took, or may have taken, money for the order that is not on the Zoho invoice, so its open part is not unpaid.
     *
     * @param bool $returned whether the shop must have given everything back, too
     */
    private function unrecorded(OrderSnapshot $order, Connection $connection, string $paid, bool $returned): bool
    {
        if (in_array($order->paymentStatus, [self::PAID, self::DISPUTED], true)) {
            return true;
        }

        $captured = $kept = '0';
        $discounts = OrderVouchers::applied($this->invoices->reference($order, $connection)?->metadata)->discounts();
        $payments = array_filter(VoucherUses::payments($order, $order->environment), static fn ($payment) => $payment->capturedMinor > 0 && !in_array($payment->id, $discounts, true));

        // Without a payment of its own, e.g. when one paid several orders, only the shop's status tells. No other one proves
        // that nothing is held: even "pending" or "failed" contradicts the money that was paid and returned here.
        if ($payments === []) {
            return $order->paymentStatus !== self::REFUNDED;
        }

        foreach ($payments as $payment) {
            if (strcasecmp($payment->currency, $order->currency) !== 0) {
                return true;
            }

            $captured = Decimal::add($captured, (new Money($payment->capturedMinor, $payment->currency))->toDecimalString());
            $kept = Decimal::add($kept, (new Money($payment->capturedMinor - $payment->refundedMinor, $payment->currency))->toDecimalString());
        }

        return Decimal::cmp($captured, $paid) > 0 || ($returned && Decimal::cmp($kept, '0') > 0);
    }

    /**
     * The invoice with the credit notes that stand on it: one made by hand counts as far as it is applied to the invoice.
     *
     * @param array<string, mixed> $invoice
     * @return array{invoice: array<string, mixed>, elsewhere: string, lines: list<list<array<string, mixed>>>, settled: bool}
     *         what others credited, and the lines of aZoho's credit notes and whether all of those are settled
     */
    private function standing(Connection $connection, OrderSnapshot $order, string $invoiceId, array $invoice, string $label): array
    {
        // Also makes sure of the stored invoice, whose row is the lock.
        $this->invoices->describe($order, $connection);
        ['applied' => $applied, 'lines' => $lines, 'settled' => $settled] = $this->applied($connection, $invoiceId, $label);

        if (Decimal::cmp($applied, '0') > 0) {
            // Read before, it may lack one of these and so hide as much of what was credited by hand.
            $invoice = $this->invoices->raw($connection, $invoiceId) ?? [];
        }

        if (!is_numeric($invoice['credits_applied'] ?? null) || Decimal::cmp(Decimal::of($invoice['credits_applied']), $applied) < 0) {
            throw new PolicyException(PolicyException::CREDITS_UNCLEAR, "Zoho does not show the {$applied} aZoho applied to {$label}.", ['order' => $order->localId, 'invoice_id' => $invoiceId]);
        }

        return ['invoice' => $invoice, 'elsewhere' => Decimal::sub(Decimal::of($invoice['credits_applied']), $applied), 'lines' => $lines, 'settled' => $settled];
    }

    /**
     * What aZoho's own credit notes that still stand in Zoho put on the invoice; also stores how Zoho has them now.
     *
     * @return array{applied: string, lines: list<list<array<string, mixed>>>, settled: bool}
     */
    private function applied(Connection $connection, string $invoiceId, string $label): array
    {
        $ids = $this->documents->confirmed($connection, $invoiceId);
        $recorded = [];

        // Before Zoho is read, so it can only show more than what is recorded.
        foreach ($ids === [] ? [] : $this->references->reverseMany(ZohoConnections::PROVIDER, self::ENTITY, $ids, $connection->id(), $connection->environment()) as $own) {
            $recorded[$own->externalId] = $own->metadata ?? [];
        }

        $applied = '0';
        $lines = [];
        $settled = true;

        foreach ($ids as $id) {
            $raw = $this->raw($connection, $id);
            $creditNote = $raw === null ? null : self::state($raw);
            $this->documents->refresh($connection, $id, $creditNote);

            if ($creditNote === null || $creditNote['status'] === InvoiceDocuments::VOID) {
                continue;
            }

            $this->assertNotReopened($connection, $id, $creditNote, $label, $invoiceId);
            $own = (string) ($recorded[$id]['applied'] ?? '0');

            // Less used than recorded: its application or refund was undone in Zoho, so `applied` no longer tells what is on the invoice.
            if (Decimal::cmp(Decimal::sub($creditNote['total'], $creditNote['balance']), Decimal::add($own, (string) ($recorded[$id]['refunded'] ?? '0'))) < 0) {
                throw new PolicyException(PolicyException::CREDITS_UNCLEAR, "Zoho credit note {$creditNote['number']} of {$label} is no longer used as aZoho used it.",
                    ['invoice_id' => $invoiceId, 'creditnote_id' => $id]);
            }

            $applied = Decimal::add($applied, $own);
            $lines[] = array_values(array_filter((array) ($raw['line_items'] ?? []), is_array(...)));

            if (($recorded[$id]['settled'] ?? false) === true) {
                $this->documents->returned($connection, $id, (string) ($recorded[$id]['refunded'] ?? '0'));
            } else {
                $settled = false;
            }
        }

        $this->assertAccountantNotReopened($connection, $label, $invoiceId);

        return ['applied' => $applied, 'lines' => $lines, 'settled' => $settled];
    }

    /**
     * Refunds and applies the credit note as it was planned when it was made (§17.2). One of an older version has no plan:
     * it goes to what is left to pay on the invoice first, and the rest is refunded.
     */
    private function settle(Connection $connection, IntegrationEvent $event, OrderSnapshot $order, string $refund, ExternalReference $reference): ExternalReference
    {
        $creditNote = $this->read($connection, $reference->externalId);
        $creditNote === null ? $this->documents->refresh($connection, $reference->externalId, null) : $this->documents->store($connection, $order, $reference, $creditNote);
        $this->usable($creditNote, $reference);
        $reference = $this->recordCorrection($connection, $refund, $reference, $this->documents->register($connection, $order, $reference, $event));

        try {
            $planned = isset($reference->metadata['return']);

            if (!$planned) {
                $reference = $this->note($refund, $connection, ['applied' => $this->apply($connection, $refund, $reference)]);
            }

            $return = $planned ? (string) $reference->metadata['return']
                : PaymentExporter::plain(Decimal::sub((string) $reference->metadata['amount'], (string) $reference->metadata['applied']), (string) $reference->metadata['currency']);

            if (Decimal::cmp($return, '0') > 0) {
                $refundId = $this->refund($connection, $event, $refund, $reference, $return);
                $reference = $this->note($refund, $connection, ['refunded' => $return, 'refund_id' => $refundId]);
            }

            if ($planned) {
                $apply = (string) $reference->metadata['apply'];
                $reference = $this->note($refund, $connection, ['applied' => Decimal::cmp($apply, '0') > 0 ? $this->apply($connection, $refund, $reference) : '0']);
            }
        } catch (PolicyException|ValidationException|TransientException $e) {
            $refused = in_array($e->errorCode, [PolicyException::ZOHO, ValidationException::ZOHO], true)
                || ($e->errorCode === TransientException::UNKNOWN && isset($e->context['http_status']));

            if (!$refused) {
                throw $e;
            }

            // The credit note is there, so the delivery must not end as refused or run out of attempts.
            throw new PolicyException(PolicyException::CREDIT_REFUSED, $e->getMessage(), ['creditnote_id' => $reference->externalId] + $e->context);
        }

        $creditNote = $this->usable($this->read($connection, $reference->externalId), $reference);

        if (Decimal::cmp($creditNote['balance'], '0') !== 0) {
            throw self::changed($reference, 'still has a balance after it was settled');
        }

        $this->documents->store($connection, $order, $reference, $creditNote);
        $reference = $this->settleCorrection($connection, $event, $refund, $reference, $return);
        $reference = $this->settleApplied($connection, $refund, $reference);

        return $this->note($refund, $connection, ['settled' => true]);
    }

    /**
     * Reserves the credit note in aFina's correction ledger before Zoho is asked for it, so no other worker or package
     * credits the invoice past what is left meanwhile.
     *
     * @param array<string, mixed> $invoice
     * @param array<string, mixed> $payload
     * @param array<string, string> $context
     * @return string|null the reservation; null when there is no ledger or aFina does not hold the invoice
     * @throws DeferredException REFUND_LEDGER_REFUSED; nothing is sent
     * @throws PolicyException when the lines do not tell what to reserve; nothing is sent
     */
    private function reserveCorrection(Connection $connection, string $refund, string $invoiceId, array $invoice, array $payload, string $amount, string $currency, array $context): ?string
    {
        $ledger = $this->ledger();
        $original = $ledger === null ? null : LedgerCorrections::original($connection, $invoiceId);

        if ($original === null) {
            return null;
        }

        $rates = LedgerCorrections::estimate($connection, array_values(array_filter((array) ($payload['line_items'] ?? []), is_array(...))), $invoice, $amount, $currency);

        if ($rates === null) {
            // Unreserved, it could credit past a correction another package or a manager made of the invoice.
            $this->documents->release($connection, $refund);

            throw new PolicyException(PolicyException::CREDITS_UNCLEAR, "The tax base and VAT of the credit note of {$amount} cannot be told from its lines, so aFina's correction ledger cannot hold it.",
                $context + ['correction' => 'estimate_unknown']);
        }

        try {
            // A credit note of the invoice voided in Zoho is taken back in the same lock; an aFina that cannot keeps counting it,
            // so a credit note that needs its room is refused below and waits.
            $voided = $ledger->standing($original, $this->voided($connection, $invoiceId));

            return $ledger->reserve($original, LedgerCorrections::key($connection->id(), $refund), $currency, $rates, self::reason($refund), $voided)['id'];
        } catch (CorrectionException $e) {
            $this->documents->release($connection, $refund);

            // What took the room may be taken back, and no event tells aZoho so.
            throw new DeferredException(DeferredException::REFUND_LEDGER_REFUSED, "aFina's correction ledger refuses the credit note: {$e->getMessage()}",
                $context + ['correction' => $e->reason], retryAt: $this->clients->clock()->now()->modify('+' . self::LEDGER_RETRY_SECONDS . ' seconds'));
        } catch (\Throwable $e) {
            // Nothing is sent, so the amount kept for it is free again.
            $this->documents->release($connection, $refund);

            throw $e;
        }
    }

    /**
     * A credit note voided in Zoho was cancelled in aFina's documents and withdrawn from its correction ledger: neither
     * counts it now, so one Zoho shows open again holds what depends on it.
     *
     * @param array<string, mixed> $creditNote
     * @throws PolicyException
     */
    private function assertNotReopened(Connection $connection, string $id, array $creditNote, string $label, string $invoiceId): void
    {
        if ($this->documents->cancelled($connection, $id)) {
            throw new PolicyException(PolicyException::CREDITS_UNCLEAR, "Zoho credit note {$creditNote['number']} of {$label} was voided and opened again; aFina holds it as cancelled.",
                ['invoice_id' => $invoiceId, 'creditnote_id' => $id]);
        }
    }

    /**
     * The accountant's credit notes of the invoice aFina holds as cancelled, as Zoho has them now: discovery may not have read one
     * opened again yet, or may have matched it to its refund again, which neither aFina's documents nor its ledger count.
     *
     * @throws PolicyException
     */
    private function assertAccountantNotReopened(Connection $connection, string $label, string $invoiceId): void
    {
        foreach ($this->accountant?->cancelled($connection, $invoiceId) ?? [] as $id) {
            $creditNote = $this->read($connection, $id);

            if ($creditNote !== null && $creditNote['status'] !== InvoiceDocuments::VOID) {
                $this->assertNotReopened($connection, $id, $creditNote, $label, $invoiceId);
            }
        }
    }

    /**
     * Takes back in aFina's correction ledger the credit notes of the invoice voided or deleted in Zoho, once each. A
     * refusal leaves them counted; the next credit note of the invoice tries again.
     */
    private function withdrawVoided(Connection $connection, string $invoiceId): void
    {
        $ledger = $this->ledger();
        $original = $ledger?->withdraws() ? LedgerCorrections::original($connection, $invoiceId) : null;

        foreach ($original === null ? [] : $ledger->standing($original, $this->voided($connection, $invoiceId)) as $id) {
            try {
                $ledger->withdraw($id);
            } catch (CorrectionException) {
            }
        }
    }

    /**
     * aFina's ids of the credit notes of the invoice voided or deleted in Zoho: aZoho's, and the accountant's an older aFina could not
     * withdraw when they were lost.
     *
     * @return list<string>
     */
    private function voided(Connection $connection, string $invoiceId): array
    {
        return array_values(array_unique(array_merge($this->documents->voided($connection, $invoiceId), $this->accountant?->voided($connection, $invoiceId) ?? [])));
    }

    /** Records the credit note Zoho made in aFina's correction ledger, once; a refusal is kept with it and never stops the refund. */
    private function recordCorrection(Connection $connection, string $refund, ExternalReference $reference, ?string $documentId): ExternalReference
    {
        $metadata = $reference->metadata ?? [];
        $ledger = isset($metadata['correction_id']) || $documentId === null ? null : $this->ledger();
        $original = $ledger === null ? null : LedgerCorrections::original($connection, (string) $metadata['invoice_id']);

        if ($original === null) {
            return $reference;
        }

        try {
            $recorded = $ledger->record($original, LedgerCorrections::key($connection->id(), $refund), (string) $metadata['currency'], $documentId,
                is_string($metadata['date'] ?? null) ? $metadata['date'] : null, self::reason($refund));
        } catch (CorrectionException $e) {
            return $this->note($refund, $connection, ['correction_error' => $e->reason]);
        }

        return $this->note($refund, $connection, ['correction_id' => $recorded['id'], 'correction_error' => null]);
    }

    /**
     * Names the aFina refund whose money the credit note gave back as what settled it in aFina's correction ledger. A
     * refusal, such as a refund aFina does not hold, is kept with the credit note and never stops the refund.
     */
    private function settleCorrection(Connection $connection, IntegrationEvent $event, string $refund, ExternalReference $reference, string $return): ExternalReference
    {
        $metadata = $reference->metadata ?? [];
        $refundId = trim((string) ($event->payload['refund_id'] ?? ''));
        $currency = (string) ($metadata['currency'] ?? '');
        $exponent = CurrencyTable::exponent($currency);
        $ledger = !isset($metadata['correction_id']) || isset($metadata['correction_settlement']) || $refundId === '' || $exponent === null || Decimal::cmp($return, '0') <= 0
            ? null : $this->ledger();

        if ($ledger === null) {
            return $reference;
        }

        try {
            $settled = $ledger->settle((string) $metadata['correction_id'], $refundId, Money::fromDecimalString(Decimal::round($return, $exponent), $currency)->amount_minor, $currency,
                is_string($metadata['date'] ?? null) ? $metadata['date'] : null);
        } catch (CorrectionException|\InvalidArgumentException $e) {
            return $this->note($refund, $connection, ['correction_settlement_error' => $e instanceof CorrectionException ? $e->reason : 'invalid']);
        }

        return $settled === null ? $reference : $this->note($refund, $connection, ['correction_settlement' => $settled, 'correction_settlement_error' => null]);
    }

    /**
     * Names the part of the credit note applied to its own invoice's unpaid rest as what settled that much of its correction
     * (ACC-12s), once and for exactly that amount: no money moved, so it is never a refund. A refusal is kept with the
     * credit note and never stops the refund.
     */
    private function settleApplied(Connection $connection, string $refund, ExternalReference $reference): ExternalReference
    {
        $metadata = $reference->metadata ?? [];
        $currency = (string) ($metadata['currency'] ?? '');
        $exponent = CurrencyTable::exponent($currency);
        $applied = is_numeric($metadata['applied'] ?? null) ? Decimal::of((string) $metadata['applied']) : '0';
        $ledger = !isset($metadata['correction_id']) || isset($metadata['correction_applied']) || $exponent === null || Decimal::cmp($applied, '0') <= 0 ? null : $this->ledger();
        $original = $ledger === null ? null : LedgerCorrections::original($connection, (string) $metadata['invoice_id']);

        if ($original === null) {
            return $reference;
        }

        try {
            $settled = $ledger->applied((string) $metadata['correction_id'], $original, Money::fromDecimalString(Decimal::round($applied, $exponent), $currency)->amount_minor, $currency,
                is_string($metadata['date'] ?? null) ? $metadata['date'] : null);
        } catch (CorrectionException|\InvalidArgumentException $e) {
            return $this->note($refund, $connection, ['correction_applied_error' => $e instanceof CorrectionException ? $e->reason : 'invalid']);
        }

        return $settled === null ? $reference : $this->note($refund, $connection, ['correction_applied' => $settled, 'correction_applied_error' => null]);
    }

    /** Whether Zoho answered the request with a refusal, rather than not taking it (a rate limit, an outage, no answer). */
    private static function refused(AZohoException $e): bool
    {
        $status = $e->context['http_status'] ?? null;

        return !$e instanceof TransientException || (is_int($status) && $status >= 400 && $status < 500 && $status !== 429);
    }

    /** Why the credit note corrects the invoice, as the ledger's reason code. */
    private static function reason(string $refund): string
    {
        return str_starts_with($refund, 'cancel-') ? 'cancel' : 'refund';
    }

    /** @return string what of the credit note went to the invoice; 0 when that has nothing left to pay */
    private function apply(Connection $connection, string $refund, ExternalReference $reference): string
    {
        $client = $this->clients->forConnection($connection);
        $id = $reference->externalId;
        $invoiceId = (string) $reference->metadata['invoice_id'];
        $currency = (string) $reference->metadata['currency'];
        $planned = isset($reference->metadata['return']) ? (string) $reference->metadata['apply'] : null;
        // What was refunded from it before.
        $used = $planned === null ? '0' : (string) $reference->metadata['return'];
        $ambiguous = [];

        return (string) $this->write($connection, 'creditnote.apply', ZohoOperations::key($connection->id(), 'creditnote.apply', $id, $invoiceId),
            ['creditnote_id' => $id, 'invoice_id' => $invoiceId],
            function () use ($client, $connection, $refund, $reference, $id, $invoiceId, $currency, $planned, $used): array {
                $creditNote = $this->usable($this->read($connection, $id), $reference);

                if (Decimal::cmp(Decimal::sub($creditNote['total'], $creditNote['balance']), $used) !== 0) {
                    throw self::changed($reference, 'was used in Zoho already');
                }

                $invoice = $this->invoices->current($connection, $invoiceId);

                if ($invoice === null || $invoice['status'] === InvoiceDocuments::VOID) {
                    throw new PolicyException($invoice === null ? PolicyException::REFUND_INVOICE_DELETED : PolicyException::REFUND_ON_VOID,
                        'The invoice of the credit note is void or deleted.', ['invoice_id' => $invoiceId, 'creditnote_id' => $id]);
                }

                if ($planned !== null && Decimal::cmp($invoice['balance'], $planned) < 0) {
                    throw self::changed($reference, "cannot be applied: {$invoice['balance']} is left to pay on the invoice instead of {$planned}");
                }

                $amount = $planned ?? PaymentExporter::plain(PaymentExporter::least($creditNote['balance'], $invoice['balance']), $currency);

                if (Decimal::cmp($amount, '0') <= 0) {
                    return ['applied' => '0'];
                }

                $this->note($refund, $connection, ['applying' => $amount, 'invoice_balance' => $invoice['balance']]);
                $client->post('/creditnotes/' . rawurlencode($id) . '/invoices', ['invoices' => [['invoice_id' => $invoiceId, 'amount_applied' => (float) $amount]]]);

                return ['applied' => $amount];
            },
            function () use ($connection, $refund, $id, $invoiceId, $used, &$ambiguous): Recovery {
                $sent = $this->references->find($this->query($refund, $connection))?->metadata ?? [];

                if (!isset($sent['applying'])) {
                    return Recovery::absent();
                }

                $creditNote = $this->read($connection, $id);

                if ($creditNote !== null && $creditNote['status'] === 'open' && Decimal::cmp(Decimal::sub($creditNote['total'], $creditNote['balance']), $used) === 0) {
                    return Recovery::absent();
                }

                $invoice = $creditNote === null ? null : $this->invoices->current($connection, $invoiceId);

                // Found only when both documents moved by exactly what was sent.
                if ($invoice !== null && Decimal::cmp(Decimal::sub($creditNote['total'], $creditNote['balance']), Decimal::add($used, $sent['applying'])) === 0
                    && Decimal::cmp(Decimal::sub($sent['invoice_balance'], $invoice['balance']), $sent['applying']) === 0) {
                    return Recovery::found(['applied' => $sent['applying']]);
                }

                $ambiguous = [$id];

                return Recovery::inconclusive('The credit note was used, but not as it was sent.');
            }, $ambiguous)['applied'];
    }

    /** @return string id of the refund in Zoho */
    private function refund(Connection $connection, IntegrationEvent $event, string $refund, ExternalReference $reference, string $amount): string
    {
        $client = $this->clients->forConnection($connection);
        $path = '/creditnotes/' . rawurlencode($reference->externalId) . '/refunds';
        $planned = isset($reference->metadata['return']);
        // All of a planned credit note is there before the refund; of one of an older version what was not applied.
        $left = $planned ? (string) $reference->metadata['amount'] : $amount;
        $ambiguous = [];

        return (string) $this->write($connection, 'creditnote.refund', ZohoOperations::key($connection->id(), 'creditnote.refund', 'refund-' . $refund),
            ['creditnote_id' => $reference->externalId, 'refund' => $refund],
            function () use ($client, $connection, $event, $refund, $reference, $path, $amount, $planned, $left): array {
                $creditNote = $this->usable($this->read($connection, $reference->externalId), $reference);

                if (Decimal::cmp($creditNote['balance'], $left) !== 0) {
                    throw self::changed($reference, "has {$creditNote['balance']} left instead of {$left}");
                }

                if ($planned) {
                    $this->assertPaid($connection, $refund, $reference, $amount);
                }

                [$mode, $account] = $this->account($event, $connection);
                $rate = Settings::get($connection, $this->package, 'fx.payment_rate_source', 'invoice') === 'invoice' ? ($reference->metadata['rate'] ?? null) : null;
                $number = self::providerReference($event, $refund);
                $this->note($refund, $connection, ['refund_reference' => $number, 'refunding' => $amount]);
                $id = (string) $client->post($path, [
                    'date' => (string) $reference->metadata['date'],
                    'refund_mode' => $mode,
                    'amount' => (float) $amount,
                    'reference_number' => $number,
                ] + array_filter(['from_account_id' => $account, 'exchange_rate' => $rate === null ? null : (float) $rate], static fn ($value) => $value !== null))
                    ->json('creditnote_refund.creditnote_refund_id', '');

                return $id !== '' ? ['refund_id' => $id] : throw new InDoubtException('Zoho accepted the refund of the credit note without returning its id.');
            },
            function () use ($client, $connection, $refund, $reference, $path, $left, &$ambiguous): Recovery {
                $sent = $this->references->find($this->query($refund, $connection))?->metadata ?? [];

                if (!isset($sent['refunding'])) {
                    return Recovery::absent();
                }

                $response = $client->get($path);
                $rows = $response->json('creditnote_refunds');

                if (is_array($rows) && !(bool) $response->json('page_context.has_more_page', false)) {
                    $found = array_values(array_filter($rows, static fn ($row) => is_array($row) && (string) ($row['reference_number'] ?? '') === $sent['refund_reference']
                        && Decimal::cmp(Decimal::of($row['amount'] ?? '0'), $sent['refunding']) === 0));

                    if (count($found) === 1 && (string) ($found[0]['creditnote_refund_id'] ?? '') !== '') {
                        return Recovery::found(['refund_id' => (string) $found[0]['creditnote_refund_id']]);
                    }

                    $creditNote = $found === [] ? $this->read($connection, $reference->externalId) : null;

                    // An empty list is not enough to send again: the balance must say the same.
                    if ($creditNote !== null && $creditNote['status'] === 'open' && Decimal::cmp($creditNote['balance'], $left) === 0) {
                        return Recovery::absent();
                    }
                }

                $ambiguous = [$reference->externalId];

                return Recovery::inconclusive('Zoho does not tell whether the credit note was refunded.');
            }, $ambiguous)['refund_id'];
    }

    /** The payment may be gone from Zoho since the credit note was made. */
    private function assertPaid(Connection $connection, string $refund, ExternalReference $reference, string $amount): void
    {
        $invoiceId = (string) $reference->metadata['invoice_id'];
        $context = ['invoice_id' => $invoiceId, 'creditnote_id' => $reference->externalId];
        $invoice = $this->invoices->raw($connection, $invoiceId);

        if ($invoice === null || ($invoice['status'] ?? null) === InvoiceDocuments::VOID) {
            throw new PolicyException($invoice === null ? PolicyException::REFUND_INVOICE_DELETED : PolicyException::REFUND_ON_VOID, 'The invoice of the credit note is void or deleted.', $context);
        }

        $returned = $this->documents->together($connection, $invoiceId, $refund, $reference->externalId)['returned'];

        if (Decimal::cmp(Decimal::add($returned, $amount), $this->paid($invoice, 'the invoice of the credit note', $context)) > 0) {
            throw new PolicyException(PolicyException::REFUND_UNPAID, "Zoho no longer shows the {$amount} as paid on the invoice of the credit note.", $context);
        }
    }

    /**
     * @param array<string, mixed> $body identifies the request; nothing that changes between two runs
     * @param list<string> $ambiguous filled by the recovery when only a person can tell what Zoho holds
     * @return array<string, mixed>
     */
    private function write(Connection $connection, string $operation, string $key, array $body, \Closure $effect, \Closure $recover, array &$ambiguous): array
    {
        try {
            return $this->operations->write($connection, $operation, $key, $body, $effect, $recover, OperationClass::FINANCIAL_WRITE);
        } catch (InDoubtException $e) {
            if ($ambiguous === []) {
                throw $e;
            }

            throw new ConflictException(ConflictException::AMBIGUOUS, 'aZoho cannot tell from Zoho whether a step of the refund was done.', ['operation' => $operation, 'candidates' => $ambiguous]);
        }
    }

    /**
     * The credit note when it can be settled: open or used up, and for the money of the refund.
     *
     * @param array{zoho_id: string, number: string, status: string, total: string, balance: string, currency: string, customer_id: string}|null $creditNote
     * @return array{zoho_id: string, number: string, status: string, total: string, balance: string, currency: string, customer_id: string}
     */
    private function usable(?array $creditNote, ExternalReference $reference): array
    {
        $metadata = $reference->metadata ?? [];

        if ($creditNote === null || $creditNote['status'] === InvoiceDocuments::VOID) {
            throw self::changed($reference, 'is void or deleted');
        }

        if ($creditNote['status'] === InvoiceDocuments::DRAFT) {
            throw new PolicyException(PolicyException::CREDIT_DRAFT, "Zoho credit note {$creditNote['number']} is a draft.", ['creditnote_id' => $reference->externalId]);
        }

        if (Decimal::cmp($creditNote['total'], (string) $metadata['amount']) !== 0 || $creditNote['currency'] !== $metadata['currency'] || $creditNote['customer_id'] !== $metadata['customer_id']) {
            throw new PolicyException(PolicyException::CREDIT_MISMATCH, "Zoho credit note {$creditNote['number']} is of " . PaymentExporter::plain($creditNote['total'], (string) $metadata['currency'])
                . " {$creditNote['currency']}, aZoho made it of {$metadata['amount']} {$metadata['currency']}.", ['creditnote_id' => $reference->externalId]);
        }

        return $creditNote;
    }

    private static function changed(ExternalReference $reference, string $what): PolicyException
    {
        return new PolicyException(PolicyException::CREDIT_CHANGED, 'Zoho credit note ' . (($reference->metadata['number'] ?? '') ?: $reference->externalId) . " {$what}.",
            ['creditnote_id' => $reference->externalId]);
    }

    /** @return array{zoho_id: string, number: string, status: string, total: string, balance: string, currency: string, customer_id: string}|null null when Zoho no longer has it */
    private function read(Connection $connection, string $creditNoteId): ?array
    {
        $creditNote = $this->raw($connection, $creditNoteId);

        return $creditNote === null ? null : self::state($creditNote);
    }

    /** @return array<string, mixed>|null */
    private function raw(Connection $connection, string $creditNoteId): ?array
    {
        try {
            return (array) $this->clients->forConnection($connection)->get('/creditnotes/' . rawurlencode($creditNoteId))->json('creditnote', []);
        } catch (AZohoException $e) {
            if (($e->context['http_status'] ?? null) === 404) {
                return null;
            }

            throw $e;
        }
    }

    /** @return array{zoho_id: string, number: string, status: string, total: string, balance: string, currency: string, customer_id: string} */
    private static function state(mixed $creditNote): array
    {
        $creditNote = is_array($creditNote) ? $creditNote : [];

        return [
            'zoho_id' => (string) ($creditNote['creditnote_id'] ?? ''),
            'number' => (string) ($creditNote['creditnote_number'] ?? ''),
            'status' => (string) ($creditNote['status'] ?? InvoiceDocuments::DRAFT),
            'total' => Decimal::of($creditNote['total'] ?? '0'),
            'balance' => Decimal::of($creditNote['balance'] ?? '0'),
            'currency' => strtoupper((string) ($creditNote['currency_code'] ?? '')),
            'customer_id' => (string) ($creditNote['customer_id'] ?? ''),
        ];
    }

    /**
     * The exchange rate of the invoice, so the credit note leaves no exchange difference; null in the base currency.
     *
     * @param array<string, mixed> $invoice
     */
    private function rate(Connection $connection, array $invoice, string $currency): ?string
    {
        if ($currency === strtoupper((string) ($connection->config()['organization']['currency_code'] ?? ''))) {
            return null;
        }

        $rate = $invoice['exchange_rate'] ?? null;

        if (!is_numeric($rate) || (float) $rate <= 0) {
            throw new PolicyException(PolicyException::REFUND_RATE, 'Zoho does not tell the exchange rate of the invoice.', ['invoice_id' => (string) ($invoice['invoice_id'] ?? '')]);
        }

        return Decimal::of($rate);
    }

    /** @return array{0: string, 1: ?string} the Zoho payment mode, and the account the money went back from */
    private function account(IntegrationEvent $event, Connection $connection): array
    {
        $method = trim((string) ($event->payload['method_code'] ?? ''));

        return [$this->payments->mode($method, $connection), $this->payments->account($method, $connection, $this->payments->voucher($connection, $event))];
    }

    /** What tells this refund of this order from every other, at most 64 characters as the reference table takes. */
    public static function identity(IntegrationEvent $event, OrderSnapshot $order, bool $single): string
    {
        $fact = PaymentExporter::fact($event);

        return $single ? $fact : substr(hash('sha256', $fact . "\n" . PaymentExporter::key($order->source, $order->localId)), 0, 40);
    }

    /** The reference of the credit note, by which a lost one is found again. */
    public static function reference(string $refund): string
    {
        return strlen(self::PREFIX . $refund) <= self::MAX_REFERENCE ? self::PREFIX . $refund : self::PREFIX . substr(hash('sha256', $refund), 0, 40);
    }

    /** The provider's own id of the refund, which the accountant finds in its reports. */
    private static function providerReference(IntegrationEvent $event, string $refund): string
    {
        $reference = trim((string) ($event->payload['provider_ref'] ?? ''));

        return $reference !== '' && strlen($reference) <= self::MAX_REFERENCE ? $reference : self::reference($refund);
    }

    /**
     * A credit note made by hand in Zoho that may be the one of this refund, though the status check has not found it yet: the
     * customer's credit notes as Zoho has them now, without aZoho's own and those found before. One with the reference of the refund
     * counts whatever its amount, unless aZoho sent it itself.
     *
     * @return array{creditnote_id: string, number: string}|null
     * @throws AZohoException when Zoho does not tell them all
     */
    private function handMade(Connection $connection, OrderSnapshot $order, string $refund, string $customerId, Money $share): ?array
    {
        $context = ['order' => $order->localId];

        if ($customerId === '') {
            throw new PolicyException(PolicyException::CREDIT_SIMILAR, 'The Zoho customer of the invoice is not known, so credit notes made by hand cannot be looked up.', $context);
        }

        $client = $this->clients->forConnection($connection);
        $rows = [];

        for ($page = 1; ; $page++) {
            if ($page > self::SIMILAR_PAGES) {
                throw new PolicyException(PolicyException::CREDIT_SIMILAR, 'Zoho has more credit notes for the customer than aZoho reads; one made by hand may be the one of this refund.', $context);
            }

            $response = $client->get('/creditnotes', ['customer_id' => $customerId, 'page' => $page, 'per_page' => 200]);
            $listed = $response->json('creditnotes');

            if (!is_array($listed)) {
                throw new TransientException(TransientException::INVALID_RESPONSE, 'Zoho answered the list of credit notes without a list.');
            }

            $rows = array_merge($rows, $listed);

            if ($listed === [] || !(bool) $response->json('page_context.has_more_page', false)) {
                break;
            }
        }

        // Zoho may ignore a filter it does not take.
        $rows = array_values(array_filter($rows, static fn ($row) => is_array($row) && (string) ($row['customer_id'] ?? '') === $customerId && (string) ($row['creditnote_id'] ?? '') !== ''));
        $ids = array_map(static fn (array $row) => (string) $row['creditnote_id'], $rows);

        if ($ids === []) {
            return null;
        }

        $own = DB::table(InvoiceDocuments::TABLE)->where(['connection_id' => $connection->id(), 'doc_type' => CreditNoteDocuments::TYPE])->whereIn('zoho_id', $ids)->pluck('zoho_id')->map('strval')->all();
        $own = array_merge($own, array_map(static fn (ExternalReference $r) => $r->externalId,
            $this->references->reverseMany(ZohoConnections::PROVIDER, self::ENTITY, $ids, $connection->id(), $connection->environment())));
        // Those the status check found were weighed by their amount already.
        $found = $this->accountant?->notes($connection)->whereIn('creditnote_id', $ids)->pluck('creditnote_id')->map('strval')->all() ?? [];
        $reference = self::reference($refund);
        $sent = $this->attempt($refund, $connection) !== null;

        foreach ($rows as $row) {
            $id = (string) $row['creditnote_id'];
            $status = (string) ($row['status'] ?? '');
            $currency = strtoupper((string) ($row['currency_code'] ?? ''));
            $ours = (string) ($row['reference_number'] ?? '') === $reference;

            if (in_array($id, $own, true) || in_array($status, [InvoiceDocuments::VOID, InvoiceDocuments::DELETED], true) || ($ours && $sent)) {
                continue;
            }

            $same = !in_array($id, $found, true) && ($currency === '' || $currency === strtoupper($share->currency)) && is_numeric($row['total'] ?? null)
                && Decimal::cmp(Decimal::of($row['total']), $share->toDecimalString()) === 0;

            if ($ours || $same) {
                return ['creditnote_id' => $id, 'number' => (string) ($row['creditnote_number'] ?? $id)];
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null what the last create sent; null when nothing was sent yet */
    private function attempt(string $refund, Connection $connection): ?array
    {
        return $this->references->find($this->query($refund, $connection, self::ATTEMPT))?->metadata;
    }

    private function query(string $refund, Connection $connection, string $entity = self::ENTITY): ReferenceQuery
    {
        return new ReferenceQuery(ZohoConnections::PROVIDER, $entity, self::LOCAL_TYPE, $refund, $connection->id(), $connection->environment());
    }

    /** @param array<string, mixed> $metadata added to what the reference of the credit note holds */
    private function note(string $refund, Connection $connection, array $metadata): ExternalReference
    {
        $reference = $this->references->find($this->query($refund, $connection))
            ?? throw new ConflictException(ConflictException::REFERENCE, 'The reference of the credit note is gone.', ['entity' => self::ENTITY]);

        return $this->attach($reference->local, $reference->externalId, $metadata + ($reference->metadata ?? []));
    }

    /** @param array<string, mixed> $metadata */
    private function attach(ReferenceQuery $query, string $externalId, array $metadata): ExternalReference
    {
        return References::attach($this->references, new ReferenceBinding($query, $externalId, $metadata), ['creditnote_id' => $externalId]);
    }

    /** @return array<string, mixed> */
    private static function receipt(ExternalReference $reference, OrderSnapshot $order): array
    {
        $metadata = $reference->metadata ?? [];

        return [
            'order' => $order->localId,
            'creditnote_id' => $reference->externalId,
            'number' => (string) ($metadata['number'] ?? ''),
            'amount' => (string) ($metadata['amount'] ?? ''),
            'currency' => (string) ($metadata['currency'] ?? ''),
            'applied' => Decimal::cmp((string) ($metadata['applied'] ?? '0'), '0') > 0 ? $metadata['applied'] : null,
            'refunded' => $metadata['refunded'] ?? null,
            'invoice_id' => (string) ($metadata['invoice_id'] ?? ''),
            'adopted' => (bool) ($metadata['adopted'] ?? false),
        ] + array_filter([
            'correction_id' => $metadata['correction_id'] ?? null,
            'correction_error' => $metadata['correction_error'] ?? null,
            'correction_settlement_error' => $metadata['correction_settlement_error'] ?? null,
            'correction_applied_error' => $metadata['correction_applied_error'] ?? null,
        ]);
    }
}
