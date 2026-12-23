<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Refunds;

use Carbon\Carbon;
use Elcreator\aFina\Checkpoints\Checkpoint;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Checkpoints\CheckpointScope;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\Corrections\CorrectionException;
use Elcreator\aFina\Documents\DocumentChange;
use Elcreator\aFina\Documents\DocumentConflictException;
use Elcreator\aFina\Documents\DocumentDates;
use Elcreator\aFina\Documents\DocumentException;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentRegistry;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\DocumentTotals;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\References\ExternalIdentity;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Http\ZohoClientFactory;
use Elcreator\aZoho\Http\ZohoHttpClient;
use Elcreator\aZoho\Invoices\InvoiceBuilder;
use Elcreator\aZoho\Invoices\InvoiceDocuments;
use Elcreator\aZoho\Support\Decimal;
use Elcreator\aZoho\Sync\StatusPoller;
use Illuminate\Support\Facades\DB;

/**
 * Records in aFina's correction ledger, by the external route, the credit notes of exported invoices that have no correction there:
 * those made before aZoho used the ledger, and those the accountant made in Zoho for no task. Only when a person asks
 * (`azoho:corrections:backfill`); a dry run by default, which writes nothing.
 *
 * It looks through what aZoho knows: its own credit notes, and those the status check found in Zoho. Each one with no correction is
 * read once from Zoho, for its state now; nothing else is sent there. A run stops before the share of the day's budget the status check
 * keeps to itself, and the next run with `--apply` goes on after the last credit note it looked at.
 */
final class CorrectionBackfill
{
    public const CONSUMER = 'azoho.backfill';
    public const CURSOR = 'azoho.corrections.backfill';

    /** Why the ledger is told of a credit note found for no task. */
    public const REASON = 'credit_note';

    public const MADE_BY_AZOHO = 'azoho';
    public const MADE_FOR_TASK = 'task';
    public const MADE_BY_HAND = 'hand';

    /** What is skipped, counted by why. */
    public const SKIPS = ['void', 'deleted', 'draft', 'task_open', 'unread', 'in_flight', 'several_invoices', 'no_document', 'unreadable'];

    public function __construct(
        private readonly AccountantRefunds $accountant,
        private readonly ZohoClientFactory $clients,
        private readonly ExternalReferenceRepository $references,
        private readonly CheckpointRepository $checkpoints,
        private readonly ?DocumentRegistry $registry = null,
        private readonly ?LedgerCorrections $ledger = null,
    ) {
    }

    /**
     * @param (\Closure(): bool)|null $goOn asked before each request to Zoho; false ends the run
     * @return array{ledger: bool, notes: list<array<string, string>>, skipped: array<string, int>, stopped: string|null} `notes`: the credit
     *     notes to record, each with its `outcome` (`listed`, `recorded`, `refused` or `unsettled` with a `reason`); `stopped`: why the run ended early
     * @throws AZohoException when Zoho does not answer; with `$apply`, the next run goes on with the credit note it was reading
     */
    public function run(Connection $connection, bool $apply, ?\Closure $goOn = null): array
    {
        $result = ['ledger' => $this->ledger?->installed() === true, 'notes' => [], 'skipped' => array_fill_keys(self::SKIPS, 0), 'stopped' => null];

        if (!$result['ledger']) {
            return $result;
        }

        $client = $this->clients->forConnection($connection);
        $stop = static fn (): ?string => match (true) {
            $goOn !== null && !$goOn() => 'cancelled',
            $client->dayBudgetUsed() >= StatusPoller::BUDGET_SHARE => 'budget',
            default => null,
        };
        $scope = new CheckpointScope(self::CONSUMER, self::CURSOR, $connection->id(), InvoiceDocuments::SOURCE, $connection->environment());
        // A dry run always looks at everything and moves nothing.
        $cursor = $apply ? ($this->checkpoints->get($scope)?->cursor ?? []) : [];
        $after = ['own' => (int) ($cursor['own'] ?? 0), 'found' => (int) ($cursor['found'] ?? 0)];
        $done = false;

        try {
            foreach (['own' => $this->own(...), 'found' => $this->found(...)] as $part => $one) {
                foreach ($this->rows($connection, $part, $after[$part]) as $row) {
                    $result = $one($connection, $client, $row, $apply, $stop, $result);

                    if ($result['stopped'] !== null) {
                        return $result;
                    }

                    $after[$part] = (int) $row->id;
                }
            }

            $done = true;
        } finally {
            if ($apply) {
                // A whole run starts from the first credit note again: one may have changed since.
                $this->checkpoints->locked($scope, static fn (Checkpoint $now) => $done ? ['own' => 0, 'found' => 0] : $after);
            }
        }

        return $result;
    }

    /** @return iterable<object> */
    private function rows(Connection $connection, string $part, int $after): iterable
    {
        $query = $part === 'own'
            ? DB::table(InvoiceDocuments::TABLE)->where(['connection_id' => $connection->id(), 'doc_type' => CreditNoteDocuments::TYPE])->where('status', '!=', CreditNoteDocuments::PENDING)
            : $this->accountant->notes($connection);

        return $query->where('id', '>', $after)->lazyById(200, 'id');
    }

    /**
     * A credit note aZoho made for a refund: under the refund's key, so a later delivery of that refund finds it.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function own(Connection $connection, ZohoHttpClient $client, object $row, bool $apply, \Closure $stop, array $result): array
    {
        $id = (string) $row->zoho_id;

        if (($skip = self::gone((string) $row->status)) !== null) {
            return self::skip($result, $skip);
        }

        $invoiceId = (string) $row->parent_zoho_id;
        $original = LedgerCorrections::original($connection, $invoiceId);
        $document = $original === null ? null : $this->document($connection, $id);

        if ($original === null || ($document !== null && $this->ledger->holds($original, $document->id))) {
            return $result;
        }

        if ($document === null) {
            // aFina never held it: its order and payment links are not known here.
            return self::skip($result, 'no_document');
        }

        $reference = $this->references->reverse(new ExternalIdentity(ZohoConnections::PROVIDER, RefundExporter::ENTITY, $id, $connection->id(), $connection->environment()))[0] ?? null;
        $refund = $reference?->local->localId;
        $key = $refund === null ? null : LedgerCorrections::key($connection->id(), $refund);

        if ($key === null || ($reference->metadata['settled'] ?? false) !== true || $this->ledger->pending($original, $key) !== null) {
            // Its refund is still being delivered, and records it itself.
            return self::skip($result, 'in_flight');
        }

        [$detail, $result] = $this->read($client, $id, $stop, $result);

        if ($detail === null) {
            return $result;
        }

        if (count(CreditNoteReconciler::applied($detail)) > 1) {
            // Applied to other invoices since: what it took from the original is not known.
            return self::skip($result, 'several_invoices');
        }

        $note = self::entry($detail, $id, self::MADE_BY_AZOHO, $key, $this->invoiceNumber($connection, $invoiceId));

        if (!$apply) {
            return self::listed($result, $note);
        }

        return self::outcome($result, $note, fn (): array => ['id' => $this->ledger->backfill($original, $key, $note['currency'], $document->id, self::day($detail),
            str_starts_with($refund, 'cancel-') ? 'cancel' : 'refund', self::rates($detail), LedgerCorrections::evidence($note['number'], $id), LedgerCorrections::ACTOR)]);
    }

    /**
     * A credit note the status check found in Zoho: of a closed task under the task's key, as when it was matched; one for no task under
     * a key of its own.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function found(Connection $connection, ZohoHttpClient $client, object $row, bool $apply, \Closure $stop, array $result): array
    {
        $id = (string) $row->creditnote_id;

        if (($skip = self::gone((string) $row->status)) !== null) {
            return self::skip($result, $skip);
        }

        $all = AccountantRefunds::invoicesOf($row);
        $invoices = array_values(array_filter($all, static fn (string $invoice) => LedgerCorrections::original($connection, $invoice) !== null));

        if ($invoices === []) {
            return $result;
        }

        $original = LedgerCorrections::original($connection, $invoices[0]);
        $document = $this->document($connection, $id);

        if ($document !== null && $this->ledger->holds($original, $document->id) && !$this->unsettled($connection, $original, $document->id, $row)) {
            return $result;
        }

        if (in_array($row->state, [CreditNoteDiscovery::DUE, CreditNoteDiscovery::READING], true)) {
            // The status check has not compared it with the refunds yet: it may be a task's.
            return self::skip($result, 'unread');
        }

        if (count($all) > 1) {
            // What it took from each invoice is not known.
            return self::skip($result, 'several_invoices');
        }

        $task = $row->task_id === null ? null : $this->accountant->find((int) $row->task_id);
        $open = $task === null && array_filter($this->accountant->candidates($connection, $row), static fn (object $t) => in_array($t->status, AccountantRefunds::OPEN, true)) !== [];

        if ($open || ($task !== null && !in_array($task->status, [AccountantRefunds::MATCHED, AccountantRefunds::APPROVED], true))) {
            // Not recorded before the comparison is approved; one left unlinked, such as one that fits two tasks, may still be a task's.
            return self::skip($result, 'task_open');
        }

        [$detail, $result] = $this->read($client, $id, $stop, $result);

        if ($detail === null) {
            return $result;
        }

        if (CreditNoteDiscovery::changed($row, $detail)) {
            // Changed in Zoho since the status check read it, so its invoices and task may be others now: the status check reads it again;
            // a task's it records when it still fits, one for no task a later run.
            $apply && $this->accountant->notes($connection)->where('id', $row->id)->update(['state' => CreditNoteDiscovery::DUE,
                'updated_at' => Carbon::instance($this->clients->clock()->now())->setTimezone('UTC')->format('Y-m-d H:i:s')]);

            return self::skip($result, 'unread');
        }

        $key = $task === null ? LedgerCorrections::creditNoteKey($connection->id(), $id) : LedgerCorrections::key($connection->id(), (string) $task->refund_key);
        $note = self::entry($detail, $id, $task === null ? self::MADE_BY_HAND : self::MADE_FOR_TASK, $key, $this->invoiceNumber($connection, $invoices[0]));

        if (!$apply) {
            return self::listed($result, $note);
        }

        if ($task !== null) {
            return self::outcome($result, $note, fn (): ?array => $this->accountant->recordMatched($connection, $task, $row));
        }

        return self::outcome($result, $note, function () use ($connection, $original, $invoices, $detail, $document, $key, $note, $id): ?array {
            $documentId = $document?->id ?? $this->register($connection, $invoices[0], $detail);

            return $documentId === null ? null : ['id' => $this->ledger->backfill($original, $key, $note['currency'], $documentId, self::day($detail), self::REASON,
                self::rates($detail), LedgerCorrections::evidence($note['number'], $id), 'accountant')];
        });
    }

    /**
     * Whether the held credit note of a closed task still waits for the task's aFina refund to settle it, as after a refusal of the
     * ledger: it is recorded again then, which settles it.
     */
    private function unsettled(Connection $connection, string $original, string $documentId, object $row): bool
    {
        $task = $row->task_id === null ? null : $this->accountant->find((int) $row->task_id);
        $refundId = $task?->afina_refund_id ?? null;

        return $task !== null && in_array($task->status, [AccountantRefunds::MATCHED, AccountantRefunds::APPROVED], true)
            && is_string($refundId) && $refundId !== '' && is_numeric($row->refunded ?? null) && Decimal::cmp(Decimal::of($row->refunded), '0') > 0
            && Decimal::cmp(Decimal::of($task->returned), '0') > 0 && $this->ledger->unsettledBy($original, LedgerCorrections::key($connection->id(), (string) $task->refund_key), $documentId, $refundId);
    }

    /**
     * The credit note as Zoho has it now; null, counted as skipped, when it is gone, void or a draft, or when the run must stop first.
     *
     * @param array<string, mixed> $result
     * @return array{0: array<string, mixed>|null, 1: array<string, mixed>}
     */
    private function read(ZohoHttpClient $client, string $id, \Closure $stop, array $result): array
    {
        if (($why = $stop()) !== null) {
            return [null, ['stopped' => $why] + $result];
        }

        try {
            $detail = $client->get('/creditnotes/' . rawurlencode($id))->json('creditnote');
        } catch (AZohoException $e) {
            return match (true) {
                ($e->context['http_status'] ?? null) === 404 => [null, self::skip($result, 'deleted')],
                // One answer that cannot be read must not hold up the rest at every run; a throttle or an outage stops the run.
                $e instanceof TransientException && $e->errorCode === TransientException::INVALID_RESPONSE => [null, self::skip($result, 'unreadable')],
                default => throw $e,
            };
        }

        if (!is_array($detail) || (string) ($detail['creditnote_id'] ?? '') !== $id) {
            return [null, self::skip($result, 'unreadable')];
        }

        $status = (string) ($detail['status'] ?? '');
        $skip = self::gone($status) ?? ($status === InvoiceDocuments::DRAFT ? 'draft' : null);

        return $skip === null ? [$detail, $result] : [null, self::skip($result, $skip)];
    }

    /**
     * A credit note for no task in aFina's documents, linked to the invoice it corrects and that invoice's order.
     *
     * @param array<string, mixed> $detail
     */
    private function register(Connection $connection, string $invoiceId, array $detail): ?string
    {
        $invoice = DB::table(InvoiceDocuments::TABLE)->where(['connection_id' => $connection->id(), 'doc_type' => InvoiceDocuments::TYPE, 'zoho_id' => $invoiceId])->first();
        $original = (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $connection->id(), $connection->environment(), $invoiceId);
        $id = (string) $detail['creditnote_id'];
        $currency = strtoupper((string) ($detail['currency_code'] ?? ''));
        $exponent = CurrencyTable::exponent($currency);
        $country = strtoupper((string) ($connection->config()['organization']['country_code'] ?? ''));

        if ($this->registry === null || $original === null || $exponent === null || !is_numeric($detail['total'] ?? null) || self::day($detail) === null) {
            return null;
        }

        try {
            return $this->registry->record(new DocumentChange(
                provider: ZohoConnections::PROVIDER,
                environment: $connection->environment(),
                kind: LegalDocument::CREDIT_NOTE,
                externalId: $id,
                connectionId: $connection->id(),
                issuerId: 'zoho:' . ($connection->config()['organization_id'] ?? ''),
                jurisdiction: preg_match('/^[A-Z]{2}$/D', $country) === 1 ? $country : null,
                number: (string) ($detail['creditnote_number'] ?? '') !== '' ? (string) $detail['creditnote_number'] : null,
                dates: new DocumentDates(InvoiceBuilder::zone($connection)->getName(), self::day($detail)),
                totals: new DocumentTotals(Money::fromDecimalString(Decimal::round(Decimal::of($detail['total']), $exponent), $currency)),
                links: array_values(array_filter([
                    $invoice === null ? null : DocumentLink::order(substr((string) $invoice->local_type, 0, -strlen('.order')), (string) $invoice->local_id),
                    DocumentLink::document($original->id, 'corrects'),
                ])),
                identifiers: (string) ($detail['customer_id'] ?? '') !== '' ? [InvoiceDocuments::CONTACT_IDENTIFIER => (string) $detail['customer_id']] : [],
            ))->document->id;
        } catch (DocumentConflictException) {
            return $this->document($connection, $id)?->id;
        }
    }

    private function document(Connection $connection, string $creditNoteId): ?LegalDocument
    {
        return (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $connection->id(), $connection->environment(), $creditNoteId);
    }

    private function invoiceNumber(Connection $connection, string $invoiceId): string
    {
        return (string) (DB::table(InvoiceDocuments::TABLE)->where(['connection_id' => $connection->id(), 'doc_type' => InvoiceDocuments::TYPE, 'zoho_id' => $invoiceId])
            ->value('zoho_number') ?? $invoiceId);
    }

    /**
     * @param array<string, mixed> $result
     * @param array<string, string> $note
     * @param \Closure(): (array{id?: string, refused?: string}|null) $record
     * @return array<string, mixed>
     */
    private static function outcome(array $result, array $note, \Closure $record): array
    {
        try {
            $done = $record() ?? ['refused' => 'no_document'];
        } catch (CorrectionException $e) {
            $done = ['refused' => $e->reason];
        } catch (\InvalidArgumentException) {
            $done = ['refused' => 'invalid'];
        } catch (DocumentException) {
            // aFina's documents refused to hold it.
            $done = ['refused' => 'document_refused'];
        }

        $result['notes'][] = $note + match (true) {
            !isset($done['refused']) => ['outcome' => 'recorded'],
            // Recorded, but the ledger refused the refund that settles it: a later run tries the settlement again.
            isset($done['id']) => ['outcome' => 'unsettled', 'reason' => $done['refused']],
            default => ['outcome' => 'refused', 'reason' => $done['refused']],
        };

        return $result;
    }

    /**
     * @param array<string, mixed> $result
     * @param array<string, string> $note
     * @return array<string, mixed>
     */
    private static function listed(array $result, array $note): array
    {
        $result['notes'][] = $note + ['outcome' => 'listed'];

        return $result;
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private static function skip(array $result, string $why): array
    {
        $result['skipped'][$why]++;

        return $result;
    }

    /** `void` or `deleted` for a credit note of that status, else null. */
    private static function gone(string $status): ?string
    {
        return match ($status) {
            InvoiceDocuments::VOID => 'void',
            InvoiceDocuments::DELETED => 'deleted',
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $detail
     * @return array<string, string>
     */
    private static function entry(array $detail, string $id, string $madeBy, string $key, string $invoice): array
    {
        return ['creditnote_id' => $id, 'number' => (string) ($detail['creditnote_number'] ?? ''), 'invoice' => $invoice,
            'total' => is_numeric($detail['total'] ?? null) ? Decimal::of($detail['total']) : '', 'currency' => strtoupper((string) ($detail['currency_code'] ?? '')),
            'made_by' => $madeBy, 'key' => $key];
    }

    /** @param array<string, mixed> $detail */
    private static function day(array $detail): ?string
    {
        return is_string($detail['date'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $detail['date']) === 1 ? $detail['date'] : null;
    }

    /**
     * Tax base and VAT per rate of the whole credit note, from its own lines; null when they do not add up to its total.
     *
     * @param array<string, mixed> $detail
     * @return array<string, array{0: int, 1: int}>|null
     */
    private static function rates(array $detail): ?array
    {
        $currency = strtoupper((string) ($detail['currency_code'] ?? ''));
        $exponent = CurrencyTable::exponent($currency);

        if ($exponent === null || !is_numeric($detail['total'] ?? null)) {
            return null;
        }

        try {
            return LedgerCorrections::fromInvoice($detail, Money::fromDecimalString(Decimal::round(Decimal::of($detail['total']), $exponent), $currency)->amount_minor, $currency);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
