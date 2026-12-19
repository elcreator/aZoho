<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Refunds;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\References\ExternalReference;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceException;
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
use Elcreator\aZoho\Support\Settings;

/**
 * One refund becomes one Zoho credit note per order (§17): created from the order's invoice, applied to what is
 * left to pay on it, and the rest refunded. Each step is an operation of its own. A repeated event walks them
 * again and finds the done ones done; after a lost answer Zoho is read before anything is sent again.
 */
final class RefundExporter
{
    public const ENTITY = 'zoho.books.creditnote';

    /** What the last create sent, so a lost answer is looked up by that. */
    private const ATTEMPT = 'azoho.creditnote_attempt';

    private const LOCAL_TYPE = 'refund_fact';
    private const PREFIX = 'REFUND-';
    private const MAX_REFERENCE = 50;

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
    ) {
    }

    public function enabled(Connection $connection): bool
    {
        return (bool) Settings::get($connection, $this->package, 'refund.export', false);
    }

    /**
     * @return array<string, mixed> what was recorded for the order, for the delivery receipt; no personal data
     * @throws AZohoException
     */
    public function record(Connection $connection, IntegrationEvent $event, OrderSnapshot $order): array
    {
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

            $reference = $this->create($connection, $event, $order, $refund, $share, $invoice->externalId, count($shares) === 1);
        }

        if (($reference->metadata['settled'] ?? false) !== true) {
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
     * Whether credit notes cover the whole invoice, as Zoho has them now. One aZoho made counts once it is settled and
     * used up, one made by hand as far as it is applied to the invoice.
     *
     * @param array<string, mixed> $invoice as Zoho has it now
     * @return bool|null null while a credit note aZoho made is not settled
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

            $metadata = array_values($this->references->reverseMany(ZohoConnections::PROVIDER, self::ENTITY, [$id], $connection->id(), $connection->environment()))[0]->metadata ?? [];

            if (($metadata['settled'] ?? false) !== true || $creditNote['status'] === InvoiceDocuments::DRAFT || Decimal::cmp($creditNote['balance'], '0') !== 0) {
                return null;
            }

            // What went to the invoice is in its `credits_applied` already.
            $credited = Decimal::add($credited, Decimal::sub($creditNote['total'], (string) ($metadata['applied'] ?? '0')));
        }

        return Decimal::cmp($total, '0') > 0 && Decimal::cmp($credited, $total) >= 0;
    }

    /** Creates the credit note, or finds the one an interrupted run created, and keeps its reference. */
    private function create(Connection $connection, IntegrationEvent $event, OrderSnapshot $order, string $refund, Money $share, string $invoiceId, bool $single): ExternalReference
    {
        $client = $this->clients->forConnection($connection);
        $ambiguous = [];
        $result = $this->write($connection, 'creditnote.create', ZohoOperations::key($connection->id(), 'creditnote.create', 'refund-' . $refund),
            ['refund' => $refund, 'order' => $order->localId, 'amount_minor' => $share->amount_minor, 'currency' => $share->currency],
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
     * @return array{zoho_id: string, number: string}
     */
    private function send(ZohoHttpClient $client, Connection $connection, IntegrationEvent $event, OrderSnapshot $order, string $refund, Money $share, string $invoiceId, bool $single): array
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

        if ($currency !== $share->currency || strtoupper($order->currency) !== $currency) {
            throw new ValidationException(ValidationException::REFUND_CURRENCY, "The refund is in {$share->currency}, {$label} in {$currency}.", $context);
        }

        $amount = PaymentExporter::plain($share->toDecimalString(), $currency);
        $rate = $this->rate($connection, $invoice, $currency);
        $named = array_values(array_filter((array) ($event->payload['lines'] ?? []), is_array(...)));
        $payload = $this->builder->build($invoice, $order, $connection, $amount, $named, $single);

        if (Decimal::cmp($amount, Decimal::of($invoice['balance'] ?? '0')) > 0) {
            // A credit note that could not be refunded for a missing mapping is not made at all.
            $this->account($event, $connection);
        }

        $this->keep($connection, $order, $refund, $invoiceId, $invoice, $amount, $label, $seen);
        $sent = [
            'reference' => self::reference($refund),
            'customer_id' => (string) ($invoice['customer_id'] ?? ''),
            'invoice_id' => $invoiceId,
            'date' => $this->payments->date($event, $connection, 'refunded_at'),
            'amount' => $amount,
            'currency' => $currency,
            'rate' => $rate,
        ];
        $this->attach($this->query($refund, $connection, self::ATTEMPT), 'attempt-' . hash('sha256', $connection->id() . "\n" . $refund), $sent);
        $body = ['customer_id' => $sent['customer_id'], 'reference_number' => $sent['reference'], 'date' => $sent['date']]
            + ($rate === null ? [] : ['exchange_rate' => (float) $rate]) + $payload;

        try {
            $creditNote = self::state($client->post('/creditnotes', $body)->json('creditnote', []));
        } catch (InDoubtException $e) {
            throw $e;
        } catch (AZohoException $e) {
            $this->documents->release($connection, $refund);

            throw $e;
        }

        if ($creditNote['zoho_id'] === '') {
            throw new InDoubtException('Zoho accepted the credit note without returning its id.');
        }

        return ['zoho_id' => $creditNote['zoho_id'], 'number' => $creditNote['number']];
    }

    /**
     * All credit notes of an invoice together never exceed it; one made by hand counts as far as it is applied to the invoice.
     *
     * @param array<string, mixed> $invoice
     * @param \DateTimeImmutable $seen when it was read first
     */
    private function keep(Connection $connection, OrderSnapshot $order, string $refund, string $invoiceId, array $invoice, string $amount, string $label, \DateTimeImmutable $seen): void
    {
        // Also makes sure of the stored invoice, whose row is the lock.
        $this->invoices->describe($order, $connection);
        $applied = $this->applied($connection, $invoiceId, $label);

        if (Decimal::cmp($applied, '0') > 0) {
            // Read before, it may lack one of these and so hide as much of what was credited by hand.
            $invoice = $this->invoices->raw($connection, $invoiceId) ?? [];
        }

        if (!is_numeric($invoice['credits_applied'] ?? null) || Decimal::cmp(Decimal::of($invoice['credits_applied']), $applied) < 0) {
            throw new PolicyException(PolicyException::CREDITS_UNCLEAR, "Zoho does not show the {$applied} aZoho applied to {$label}.", ['order' => $order->localId, 'invoice_id' => $invoiceId]);
        }

        $elsewhere = Decimal::sub(Decimal::of($invoice['credits_applied']), $applied);
        $total = Decimal::of($invoice['total'] ?? '0');

        if (!$this->documents->reserve($connection, $order, $refund, $invoiceId, $total, $elsewhere, $amount, $seen)) {
            throw new PolicyException(PolicyException::CREDIT_EXCEEDS_INVOICE, "Less than {$amount} of {$label} is left to credit.",
                ['order' => $order->localId, 'invoice_id' => $invoiceId, 'amount' => $amount]);
        }
    }

    /** What aZoho's own credit notes that still stand in Zoho put on the invoice; also stores how Zoho has them now. */
    private function applied(Connection $connection, string $invoiceId, string $label): string
    {
        $ids = $this->documents->confirmed($connection, $invoiceId);
        $recorded = [];

        // Before Zoho is read, so it can only show more than what is recorded.
        foreach ($ids === [] ? [] : $this->references->reverseMany(ZohoConnections::PROVIDER, self::ENTITY, $ids, $connection->id(), $connection->environment()) as $own) {
            $recorded[$own->externalId] = $own->metadata ?? [];
        }

        $applied = '0';

        foreach ($ids as $id) {
            $creditNote = $this->read($connection, $id);
            $this->documents->refresh($connection, $id, $creditNote);

            if ($creditNote === null || $creditNote['status'] === InvoiceDocuments::VOID) {
                continue;
            }

            $own = (string) ($recorded[$id]['applied'] ?? '0');

            // Less used than recorded: its application or refund was undone in Zoho, so `applied` no longer tells what is on the invoice.
            if (Decimal::cmp(Decimal::sub($creditNote['total'], $creditNote['balance']), Decimal::add($own, (string) ($recorded[$id]['refunded'] ?? '0'))) < 0) {
                throw new PolicyException(PolicyException::CREDITS_UNCLEAR, "Zoho credit note {$creditNote['number']} of {$label} is no longer used as aZoho used it.",
                    ['invoice_id' => $invoiceId, 'creditnote_id' => $id]);
            }

            $applied = Decimal::add($applied, $own);
        }

        return $applied;
    }

    /** Applies the credit note to what is left to pay on the invoice and refunds the rest (§17.2). */
    private function settle(Connection $connection, IntegrationEvent $event, OrderSnapshot $order, string $refund, ExternalReference $reference): ExternalReference
    {
        $creditNote = $this->read($connection, $reference->externalId);
        $creditNote === null ? $this->documents->refresh($connection, $reference->externalId, null) : $this->documents->store($connection, $order, $reference, $creditNote);
        $this->usable($creditNote, $reference);
        $this->documents->register($connection, $order, $reference, $event);

        try {
            $applied = $this->apply($connection, $refund, $reference);
            $reference = $this->note($refund, $connection, ['applied' => $applied]);
            $rest = PaymentExporter::plain(Decimal::sub((string) $reference->metadata['amount'], $applied), (string) $reference->metadata['currency']);

            if (Decimal::cmp($rest, '0') > 0) {
                $refundId = $this->refund($connection, $event, $refund, $reference, $rest);
                $reference = $this->note($refund, $connection, ['refunded' => $rest, 'refund_id' => $refundId]);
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

        return $this->note($refund, $connection, ['settled' => true]);
    }

    /** @return string what of the credit note went to the invoice; 0 when that has nothing left to pay */
    private function apply(Connection $connection, string $refund, ExternalReference $reference): string
    {
        $client = $this->clients->forConnection($connection);
        $id = $reference->externalId;
        $invoiceId = (string) $reference->metadata['invoice_id'];
        $currency = (string) $reference->metadata['currency'];
        $ambiguous = [];

        return (string) $this->write($connection, 'creditnote.apply', ZohoOperations::key($connection->id(), 'creditnote.apply', $id, $invoiceId),
            ['creditnote_id' => $id, 'invoice_id' => $invoiceId],
            function () use ($client, $connection, $refund, $reference, $id, $invoiceId, $currency): array {
                $creditNote = $this->usable($this->read($connection, $id), $reference);

                if (Decimal::cmp($creditNote['balance'], $creditNote['total']) !== 0) {
                    throw self::changed($reference, 'was used in Zoho already');
                }

                $invoice = $this->invoices->current($connection, $invoiceId);

                if ($invoice === null || $invoice['status'] === InvoiceDocuments::VOID) {
                    throw new PolicyException($invoice === null ? PolicyException::REFUND_INVOICE_DELETED : PolicyException::REFUND_ON_VOID,
                        'The invoice of the credit note is void or deleted.', ['invoice_id' => $invoiceId, 'creditnote_id' => $id]);
                }

                $amount = PaymentExporter::plain(PaymentExporter::least($creditNote['balance'], $invoice['balance']), $currency);

                if (Decimal::cmp($amount, '0') <= 0) {
                    return ['applied' => '0'];
                }

                $this->note($refund, $connection, ['applying' => $amount, 'invoice_balance' => $invoice['balance']]);
                $client->post('/creditnotes/' . rawurlencode($id) . '/invoices', ['invoices' => [['invoice_id' => $invoiceId, 'amount_applied' => (float) $amount]]]);

                return ['applied' => $amount];
            },
            function () use ($connection, $refund, $id, $invoiceId, &$ambiguous): Recovery {
                $sent = $this->references->find($this->query($refund, $connection))?->metadata ?? [];

                if (!isset($sent['applying'])) {
                    return Recovery::absent();
                }

                $creditNote = $this->read($connection, $id);

                if ($creditNote !== null && $creditNote['status'] === 'open' && Decimal::cmp($creditNote['balance'], $creditNote['total']) === 0) {
                    return Recovery::absent();
                }

                $invoice = $creditNote === null ? null : $this->invoices->current($connection, $invoiceId);

                // Found only when both documents moved by exactly what was sent.
                if ($invoice !== null && Decimal::cmp(Decimal::sub($creditNote['total'], $creditNote['balance']), $sent['applying']) === 0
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
        $ambiguous = [];

        return (string) $this->write($connection, 'creditnote.refund', ZohoOperations::key($connection->id(), 'creditnote.refund', 'refund-' . $refund),
            ['creditnote_id' => $reference->externalId, 'refund' => $refund],
            function () use ($client, $connection, $event, $refund, $reference, $path, $amount): array {
                $creditNote = $this->usable($this->read($connection, $reference->externalId), $reference);

                if (Decimal::cmp($creditNote['balance'], $amount) !== 0) {
                    throw self::changed($reference, "has {$creditNote['balance']} left instead of {$amount}");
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
            function () use ($client, $connection, $refund, $reference, $path, $amount, &$ambiguous): Recovery {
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
                    if ($creditNote !== null && $creditNote['status'] === 'open' && Decimal::cmp($creditNote['balance'], $amount) === 0) {
                        return Recovery::absent();
                    }
                }

                $ambiguous = [$reference->externalId];

                return Recovery::inconclusive('Zoho does not tell whether the credit note was refunded.');
            }, $ambiguous)['refund_id'];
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
                . " {$creditNote['currency']}, the refund of {$metadata['amount']} {$metadata['currency']}.", ['creditnote_id' => $reference->externalId]);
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
        try {
            return self::state($this->clients->forConnection($connection)->get('/creditnotes/' . rawurlencode($creditNoteId))->json('creditnote', []));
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

        return [$this->payments->mode($method, $connection), $this->payments->account($method, $connection)];
    }

    /** What tells this refund of this order from every other, at most 64 characters as the reference table takes. */
    private static function identity(IntegrationEvent $event, OrderSnapshot $order, bool $single): string
    {
        $fact = PaymentExporter::fact($event);

        return $single ? $fact : substr(hash('sha256', $fact . "\n" . PaymentExporter::key($order->source, $order->localId)), 0, 40);
    }

    /** The reference of the credit note, by which a lost one is found again. */
    private static function reference(string $refund): string
    {
        return strlen(self::PREFIX . $refund) <= self::MAX_REFERENCE ? self::PREFIX . $refund : self::PREFIX . substr(hash('sha256', $refund), 0, 40);
    }

    /** The provider's own id of the refund, which the accountant finds in its reports. */
    private static function providerReference(IntegrationEvent $event, string $refund): string
    {
        $reference = trim((string) ($event->payload['provider_ref'] ?? ''));

        return $reference !== '' && strlen($reference) <= self::MAX_REFERENCE ? $reference : self::reference($refund);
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
        try {
            return $this->references->attach(new ReferenceBinding($query, $externalId, $metadata));
        } catch (ReferenceException $e) {
            throw new ConflictException(ConflictException::REFERENCE, $e->getMessage(), ['entity' => $query->entityType, 'creditnote_id' => $externalId]);
        }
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
        ];
    }
}
