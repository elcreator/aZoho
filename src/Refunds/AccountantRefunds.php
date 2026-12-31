<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Refunds;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Documents\Corrections\CorrectionException;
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
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aFina\Support\SiteDay;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Delivery\Consumers;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\DeferredException;
use Elcreator\aZoho\Exceptions\PolicyException;
use Elcreator\aZoho\Exceptions\ValidationException;
use Elcreator\aZoho\Invoices\InvoiceBuilder;
use Elcreator\aZoho\Invoices\InvoiceDocuments;
use Elcreator\aZoho\Invoices\InvoiceExporter;
use Elcreator\aZoho\Payments\PaymentExporter;
use Elcreator\aZoho\Review\Reviews;
use Elcreator\aZoho\Routing\ConnectionRouter;
use Elcreator\aZoho\Support\Clock;
use Elcreator\aZoho\Support\Decimal;
use Elcreator\aZoho\Support\Redactor;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;

/**
 * `refund.export=accountant`: a refund of the shop becomes a task for the accountant, who makes its credit note in Zoho. The status check
 * finds that credit note ({@see CreditNoteDiscovery}) and compares it with the refund ({@see CreditNoteReconciler}). Nothing is created
 * in Zoho from here, and no money is given back in the shop from a credit note.
 */
final class AccountantRefunds
{
    public const TABLE = 'azoho_refund_tasks';

    public const WAITING = 'waiting';
    public const DIFFERS = 'differs';
    public const MATCHED = 'matched';
    public const APPROVED = 'approved';
    /** A person said that no credit note is to be made for the refund. Nothing opens it again. */
    public const DISMISSED = 'dismissed';

    /** Why a task lost its credit note: voided, or deleted in Zoho. */
    public const LOST_VOID = 'creditnote_void';
    public const LOST_GONE = 'creditnote_gone';

    /** Still waiting for the accountant, or for a credit note that fits. */
    public const OPEN = [self::WAITING, self::DIFFERS];

    /** What the task holds in aFina's correction ledger (`ledger_state`); null while it was not tried. */
    public const LEDGER_RESERVED = 'reserved';
    public const LEDGER_NOT_RESERVED = 'not_reserved';
    public const LEDGER_REFUSED = 'refused';
    public const LEDGER_RELEASED = 'released';
    /** The task was dismissed and what it reserved is not taken back yet: the status check tries it again. */
    public const LEDGER_RELEASING = 'releasing';

    /** How many reservations of dismissed tasks one status check takes back. */
    private const RELEASES = 20;

    public const FROM_REFUND = 'refund';
    public const FROM_BACKLOG = 'backlog';
    /** aZoho's own credit note of the refund was voided or deleted in Zoho, and one made by hand took its place. */
    public const FROM_REPLACED = 'replaced';

    /** Where the tasks made now come from. */
    private string $origin = self::FROM_REFUND;

    /**
     * @param (\Closure(string, string): void)|null $onMatched source and local id of an order whose refund found its credit note
     */
    public function __construct(
        private readonly InvoiceExporter $invoices,
        private readonly PaymentExporter $payments,
        private readonly InvoiceDocuments $documents,
        private readonly ExternalReferenceRepository $references,
        private readonly Reviews $reviews,
        private readonly Clock $clock,
        private readonly ?DocumentRegistry $registry = null,
        private readonly ?\Closure $onMatched = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?ConnectionRepository $connections = null,
        private readonly ?LedgerCorrections $ledger = null,
    ) {
    }

    /**
     * Leaves the refund of the order to the accountant: once, whatever the event is delivered again.
     *
     * @return array<string, mixed> the receipt; no personal data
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

        $refund = RefundExporter::identity($event, $order, count($shares) === 1);

        if (($task = $this->forRefund($connection, $refund)) !== null) {
            // A task stored by an attempt that stopped before the ledger was told.
            $this->reserve($connection, $task);

            return self::receipt($task);
        }

        // aZoho made its credit note while refunds were exported.
        if ($this->references->find(new ReferenceQuery(ZohoConnections::PROVIDER, RefundExporter::ENTITY, RefundExporter::LOCAL_TYPE, $refund, $connection->id(), $connection->environment())) !== null) {
            return ['skipped' => 'credit_note_of_azoho', 'order' => $order->localId];
        }

        $exportable = InvoiceExporter::exportable($order);
        $invoice = $exportable ? $this->invoices->reference($order, $connection) : $this->invoices->adoptLost($order, $connection);

        if ($invoice === null && !$exportable) {
            return ['skipped' => InvoiceExporter::SKIPPED_STATUS, 'order' => $order->localId];
        }

        if ($invoice === null) {
            throw new DeferredException(DeferredException::REFUND_INVOICE_MISSING, "Order {$order->localId} has no Zoho invoice yet.", ['order' => $order->localId],
                Consumers::invoiceSubject($order->source, $order->localId));
        }

        $method = trim((string) ($event->payload['method_code'] ?? ''));
        $amount = $share->toDecimalString();
        $now = $this->now();
        $values = [
            'environment' => $connection->environment(),
            'reference' => RefundExporter::reference($refund),
            'payment_id' => mb_substr($event->source_entity_id, 0, 64),
            'local_type' => ConnectionRouter::orderType($order),
            'local_id' => $order->localId,
            'invoice_id' => $invoice->externalId,
            'invoice_number' => $this->documents->find($connection, $invoice->externalId)?->zoho_number,
            'customer_id' => self::text($invoice->metadata['contact_id'] ?? null),
            'currency' => strtoupper($share->currency),
            'amount' => $amount,
            'returned' => $amount,
            'refunded_on' => $this->payments->date($event, $connection, 'refunded_at'),
            'method_code' => $method === '' ? null : mb_substr($method, 0, 64),
            'payment_mode' => self::optional(fn () => $this->payments->mode($method, $connection)),
            'account_id' => self::optional(fn () => $this->payments->account($method, $connection, $this->payments->voucher($connection, $event))),
            'provider_ref' => self::text($event->payload['provider_ref'] ?? null),
            'afina_refund_id' => is_string($event->payload['refund_id'] ?? null) && trim($event->payload['refund_id']) !== '' ? mb_substr(trim($event->payload['refund_id']), 0, 191) : null,
            'origin' => $this->origin,
            'status' => self::WAITING,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        // One transaction: a retry finds either no task or one whose question and credit notes to compare are stored with it.
        $receipt = DB::transaction(function () use ($connection, $refund, $values, $now): array {
            DB::table(self::TABLE)->insertOrIgnore(['connection_id' => $connection->id(), 'refund_key' => $refund] + $values);
            $task = $this->forRefund($connection, $refund) ?? throw new \LogicException('The task of the refund was not stored.');
            $this->ask($connection, $task);

            // A credit note made before the refund came is compared at the next check.
            $this->free($connection, $task)->update(['state' => CreditNoteDiscovery::DUE, 'updated_at' => $now]);

            return self::receipt($task);
        });

        $this->reserve($connection, $this->forRefund($connection, $refund) ?? throw new \LogicException('The task of the refund was not stored.'));

        return $receipt;
    }

    /**
     * Runs the work with the tasks it makes marked as coming from there.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public function from(string $origin, \Closure $work): mixed
    {
        [$before, $this->origin] = [$this->origin, $origin];

        try {
            return $work();
        } finally {
            $this->origin = $before;
        }
    }

    /**
     * The task of a refund whose credit note aZoho made was voided or deleted in Zoho and replaced by hand: from now on the refund is the
     * accountant's. The replacement takes the room of the voided one in aFina's correction ledger, in one lock where its lines are known.
     *
     * @param array<string, mixed> $values the columns that tell of the refund
     */
    public function replace(Connection $connection, string $refund, array $values): object
    {
        $now = $this->now();
        $task = DB::transaction(function () use ($connection, $refund, $values, $now): object {
            $made = DB::table(self::TABLE)->insertOrIgnore(['connection_id' => $connection->id(), 'refund_key' => $refund, 'environment' => $connection->environment(),
                'reference' => RefundExporter::reference($refund), 'origin' => self::FROM_REPLACED, 'status' => self::WAITING, 'created_at' => $now, 'updated_at' => $now] + $values);
            $task = $this->forRefund($connection, $refund) ?? throw new \LogicException('The task of the refund was not stored.');
            $made > 0 && $this->ask($connection, $task);

            return $task;
        });
        $this->reserve($connection, $task, $this->voided($connection, (string) $task->invoice_id));
        $this->withdrawVoided($connection, (string) $task->invoice_id);

        return $this->find((int) $task->id);
    }

    /**
     * Why aZoho must not make the credit note of this refund itself: the accountant has it, or one made by hand may be it.
     *
     * @return array{task: int}|array{creditnote_id: string, number: string}|null
     */
    public function blocking(Connection $connection, string $refund, string $invoiceId, string $customerId, Money $amount): ?array
    {
        if (($task = $this->forRefund($connection, $refund)) !== null) {
            return ['task' => (int) $task->id];
        }

        $similar = $this->notes($connection)->whereNull('task_id')->whereNotIn('status', [InvoiceDocuments::VOID, InvoiceDocuments::DELETED])
            ->where('currency', strtoupper($amount->currency))->where('total', $amount->toDecimalString())
            ->where(static fn (Builder $q) => $q->where('customer_id', $customerId)->orWhere('invoice_id', $invoiceId)->orWhere('applied', 'like', '%' . json_encode($invoiceId) . '%'))
            ->orderBy('id')->first();

        return $similar === null ? null : ['creditnote_id' => (string) $similar->creditnote_id, 'number' => (string) ($similar->number ?? $similar->creditnote_id)];
    }

    /**
     * What the accountant's credit notes that fit their refunds gave back as money from the invoice; what they applied to it is in its
     * `credits_applied` already. Only those used up count.
     */
    public function refundedCredits(Connection $connection, string $invoiceId): string
    {
        $sum = '0';

        foreach (DB::table(self::TABLE)->where(['connection_id' => $connection->id(), 'invoice_id' => $invoiceId])->whereIn('status', [self::MATCHED, self::APPROVED])
            ->whereNotNull('creditnote_id')->pluck('creditnote_id') as $id) {
            $note = $this->notes($connection)->where('creditnote_id', $id)->first();

            if ($note !== null && !in_array($note->status, [InvoiceDocuments::VOID, InvoiceDocuments::DELETED], true) && Decimal::cmp(Decimal::of($note->balance ?? '1'), '0') === 0) {
                $sum = Decimal::add($sum, Decimal::of($note->refunded ?? '0'));
            }
        }

        return $sum;
    }

    /**
     * Stores how the credit note compares with the task. One that fits closes the task, links the credit note to the refund and records it
     * in aFina's documents; one that does not leaves the task open with the exact difference. An approved task stays approved only while
     * the reconciliation is the one approved.
     *
     * @param array<string, mixed> $report of {@see CreditNoteReconciler::compare()}
     * @return object|null the task; null when a person dismissed it while the credit note was read, which stands
     */
    public function compared(Connection $connection, object $task, object $note, array $report): ?object
    {
        // With its questions in one transaction under the lock dismiss() takes, so neither leaves the other's question open.
        $task = DB::transaction(function () use ($connection, $task, $note, $report): ?object {
            $task = DB::table(self::TABLE)->where('id', $task->id)->lockForUpdate()->first();

            if ($task === null || $task->status === self::DISMISSED) {
                return null;
            }

            // An approval holds only for the reconciliation that was approved.
            $approved = $task->status === self::APPROVED && $task->approved_report !== null
                && json_decode((string) $task->approved_report, true) === json_decode(json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), true);
            $now = $this->now();

            DB::table(self::TABLE)->where('id', $task->id)->update(['status' => $approved ? self::APPROVED : ($report['matched'] ? self::MATCHED : self::DIFFERS),
                'creditnote_id' => $note->creditnote_id, 'creditnote_number' => $note->number,
                'report' => json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'checked_at' => $now, 'updated_at' => $now]);
            $this->notes($connection)->where('id', $note->id)->update(['task_id' => $task->id, 'updated_at' => $now]);
            $task = $this->find((int) $task->id);

            if ($task->status === self::DIFFERS) {
                $this->reviews->settled($connection, self::subject($task), 'The credit note was made in Zoho.', Reviews::CREDIT_NOTE_TASK);
                $this->reviews->raise($connection, Reviews::CREDIT_NOTE_DIFFERS, self::subject($task), self::details($task) + ['creditnote_number' => (string) $note->number,
                    'differences' => implode(', ', $report['differences'])]);
            } else {
                $this->reviews->settled($connection, self::subject($task), 'The credit note made in Zoho fits the refund.');
            }

            return $task;
        });

        if ($task === null || $task->status === self::DIFFERS) {
            return $task;
        }

        $this->correct($connection, $task, $note, $this->register($connection, $task, $note));
        $this->onMatched !== null && ($this->onMatched)(self::source($task), (string) $task->local_id);

        return $task;
    }

    /**
     * The credit note no longer fits a task it closed, or is gone: the task waits again, also an approved one. Who approved it and why stay
     * in the `approved_*` columns and in the resolved review until a new approval. One voided or deleted in Zoho is cancelled in aFina's
     * documents and withdrawn from its correction ledger, so another credit note found for the task can be recorded there. A task dismissed
     * meanwhile stays dismissed.
     */
    public function lost(Connection $connection, object $task, string $why): void
    {
        if (in_array($why, [self::LOST_VOID, self::LOST_GONE], true)) {
            $this->withdraw($connection, $task, $why === self::LOST_VOID ? 'void' : 'deleted');
        }

        DB::transaction(function () use ($connection, $task, $why): void {
            $locked = DB::table(self::TABLE)->where('id', $task->id)->lockForUpdate()->first();

            if ($locked === null || $locked->status === self::DISMISSED) {
                return;
            }

            DB::table(self::TABLE)->where('id', $task->id)->update(['status' => self::WAITING, 'creditnote_id' => null, 'creditnote_number' => null, 'report' => null, 'updated_at' => $this->now()]);
            $this->reviews->settled($connection, self::subject($task), 'The credit note no longer belongs to the refund.', Reviews::CREDIT_NOTE_DIFFERS);
            $this->ask($connection, $this->find((int) $task->id), $why);
            $this->readFreeAgain($connection, $task);
        });
    }

    /** Another credit note of the customer or the invoice that found no task, or several, may find one now. */
    private function readFreeAgain(Connection|string $connection, object $task): void
    {
        $this->free($connection, $task)->whereNotIn('status', [InvoiceDocuments::VOID, InvoiceDocuments::DELETED])
            ->update(['state' => CreditNoteDiscovery::DUE, 'updated_at' => $this->now()]);
    }

    /**
     * Ends a task with no credit note: a person says, and why, that none is to be made. What it reserved in aFina's correction ledger is
     * free again; a refusal there leaves the dismissal as it is, and the status check tries again. Nothing is sent to Zoho. Nothing opens
     * the task again: neither the refund delivered again nor a credit note found for it later, which a person is told of.
     *
     * @param string $actor `manager:<id>` of a signed-in person; an agent or a command is refused
     * @throws ValidationException REASON_MISSING, TASK_PEOPLE_ONLY, or TASK_NOT_DISMISSIBLE for a task whose credit note fits or was
     *     approved, or one dismissed before
     */
    public function dismiss(int $id, string $actor, ?string $name, string $reason): object
    {
        $reason = trim($reason);

        if (preg_match('~^manager:([1-9]\d{0,9})$~D', $actor, $by) !== 1) {
            throw new ValidationException(ValidationException::TASK_PEOPLE_ONLY, 'Only a signed-in person can dismiss a refund task.');
        }

        if ($reason === '') {
            throw new ValidationException(ValidationException::REASON_MISSING, 'A reason is required to dismiss a refund task.');
        }

        $installed = $this->ledger?->installed() === true;
        $task = DB::transaction(function () use ($id, $by, $name, $reason, $installed): object {
            $task = DB::table(self::TABLE)->where('id', $id)->lockForUpdate()->first();

            if ($task === null || !in_array($task->status, self::OPEN, true)) {
                throw new ValidationException(ValidationException::TASK_NOT_DISMISSIBLE, 'Only a task that waits for its credit note, or whose credit note differs, can be dismissed.');
            }

            $now = $this->now();
            $connection = (string) $task->connection_id;
            $reason = mb_substr(Redactor::text($reason, 500), 0, 500);
            // A reservation another run is making is not on the task yet, so it is looked for as well.
            $release = $task->ledger_state === self::LEDGER_RESERVED || ($task->ledger_state === null && $installed);
            // Its credit note is another's now or nobody's; the number and the comparison stay to be seen.
            DB::table(self::TABLE)->where('id', $id)->update(['status' => self::DISMISSED, 'creditnote_id' => null, 'dismissed_by' => (int) $by[1],
                'dismissed_by_name' => $name === null ? null : mb_substr($name, 0, 100), 'dismissal_reason' => $reason, 'dismissed_ts' => $this->clock->now()->getTimestamp(),
                'dismissed_zone' => class_exists(SiteDay::class) ? SiteDay::zone() : null, 'updated_at' => $now] + ($release ? ['ledger_state' => self::LEDGER_RELEASING] : []));
            $this->notes($connection)->where('task_id', $id)->update(['task_id' => null, 'state' => CreditNoteDiscovery::DUE, 'updated_at' => $now]);
            $this->readFreeAgain($connection, $task);
            DB::table(Reviews::TABLE)->where(['connection_id' => $connection, 'subject_key' => self::subject($task), 'status' => Reviews::OPEN])
                ->update(['status' => Reviews::DISMISSED, 'open_marker' => null, 'action' => 'dismissed', 'closed_by' => mb_substr($name ?? $by[0], 0, 64),
                    'reason' => $reason, 'updated_at' => $now]);

            return $this->find($id);
        });

        // Outside it, as aFina's correction ledger asks.
        if ($task->ledger_state === self::LEDGER_RELEASING && ($connection = $this->connection($task)) !== null) {
            $this->releaseDismissed($connection, $task);
        }

        return $this->find($id);
    }

    /** Takes back what dismissed tasks still hold in aFina's correction ledger; the ones that failed longest ago first. */
    public function releaseAllDismissed(Connection $connection): void
    {
        if ($this->ledger?->installed() !== true) {
            return;
        }

        foreach (DB::table(self::TABLE)->where(['connection_id' => $connection->id(), 'status' => self::DISMISSED, 'ledger_state' => self::LEDGER_RELEASING])
            ->orderBy('updated_at')->orderBy('id')->limit(self::RELEASES)->get() as $task) {
            $this->releaseDismissed($connection, $task);
        }
    }

    private function releaseDismissed(Connection $connection, object $task): void
    {
        if ($this->ledger?->installed() !== true) {
            return;
        }

        try {
            // Nothing reserved any more: the reservation was issued with a credit note that differs since, or was never made. One that
            // reserve() put on the task since it was read stays to be released.
            $this->release($connection, $task)
                || DB::table(self::TABLE)->where(['id' => $task->id, 'correction_id' => $task->correction_id])->update(['ledger_state' => null]);
        } catch (CorrectionException|QueryException $e) {
            $this->logger?->warning("aZoho: aFina's correction ledger kept the reservation of a dismissed refund task", ['task' => (int) $task->id,
                'reason' => $e instanceof CorrectionException ? $e->reason : 'database']);
        }

        DB::table(self::TABLE)->where('id', $task->id)->update(['updated_at' => $this->now()]);
    }

    /**
     * Records that a person checked the report of the task and agrees with it, also with a difference it shows; the task is closed then. A
     * credit note approved with a difference is recorded in aFina's documents and its order told now, as one that fits was when compared.
     *
     * @throws ValidationException REASON_MISSING without a reason
     * @throws ValidationException TASK_NOT_APPROVABLE for a task without a credit note, or one approved before
     */
    public function approve(int $id, int $userId, ?string $name, string $reason): object
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new ValidationException(ValidationException::REASON_MISSING, 'A reason is required to approve the reconciliation.');
        }

        [$task, $connection] = DB::connection()->transaction(function () use ($id, $userId, $name, $reason): array {
            $task = DB::table(self::TABLE)->where('id', $id)->lockForUpdate()->first();

            if ($task === null || $task->creditnote_id === null || in_array($task->status, [self::APPROVED, self::DISMISSED], true)) {
                throw new ValidationException(ValidationException::TASK_NOT_APPROVABLE, 'Only a task with a credit note found in Zoho can be approved, and only once.');
            }

            $now = $this->now();
            DB::table(self::TABLE)->where('id', $id)->update(['status' => self::APPROVED, 'approved_by' => $userId, 'approved_by_name' => $name === null ? null : mb_substr($name, 0, 100),
                'approval_reason' => mb_substr(Redactor::text($reason, 500), 0, 500), 'approved_report' => $task->report, 'approved_at' => $now, 'updated_at' => $now]);
            $connection = (string) $task->connection_id;
            DB::table(Reviews::TABLE)->where(['connection_id' => $connection, 'subject_key' => self::subject($task), 'status' => Reviews::OPEN])
                ->update(['status' => Reviews::RESOLVED, 'open_marker' => null, 'action' => 'approved', 'closed_by' => mb_substr($name ?? (string) $userId, 0, 64),
                    'reason' => mb_substr(Redactor::text($reason, 500), 0, 500), 'updated_at' => $now]);

            // Inside the transaction: a failure leaves the task to be approved again.
            $registered = $task->status === self::DIFFERS ? $this->registerApproved($task) : null;

            return [$this->find($id), $registered];
        });

        // Outside it, as aFina's correction ledger asks; a refusal there is logged and leaves the approval as it is.
        if ($connection !== null && ($note = $this->notes($connection)->where('creditnote_id', $task->creditnote_id)->first()) !== null) {
            $this->correct($connection, $task, $note,
                (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $connection->id(), $connection->environment(), (string) $note->creditnote_id)?->id);
        }

        $connection === null || $this->onMatched === null || ($this->onMatched)(self::source($task), (string) $task->local_id);

        return $task;
    }

    /** @return Connection|null the connection the credit note was recorded for; null when it is not there to be recorded */
    private function registerApproved(object $task): ?Connection
    {
        $connection = $this->connection($task);
        $note = $this->notes((string) $task->connection_id)->where('creditnote_id', $task->creditnote_id)->first();

        if ($connection === null || $note === null || in_array($note->status, [InvoiceDocuments::VOID, InvoiceDocuments::DELETED], true)) {
            return null;
        }

        $this->register($connection, $task, $note);

        return $connection;
    }

    /** Null when it was removed. */
    private function connection(object $task): ?Connection
    {
        try {
            return $this->connections?->get((string) $task->connection_id);
        } catch (ConnectionException) {
            return null;
        }
    }

    public function find(int $id): ?object
    {
        return DB::table(self::TABLE)->where('id', $id)->first();
    }

    public function forRefund(Connection $connection, string $refund): ?object
    {
        return DB::table(self::TABLE)->where(['connection_id' => $connection->id(), 'refund_key' => $refund])->first();
    }

    /** @return list<object> the tasks the credit note may belong to, the oldest first */
    public function candidates(Connection $connection, object $note): array
    {
        return $this->near($connection, $note)->where('status', '!=', self::DISMISSED)
            // A task keeps the first credit note it was compared with until that one is gone.
            ->where(static fn (Builder $q) => $q->where(static fn (Builder $q) => $q->whereIn('status', self::OPEN)->whereNull('creditnote_id'))->orWhere('creditnote_id', $note->creditnote_id))
            ->get()->all();
    }

    /** @return list<object> the dismissed tasks the credit note may have been made for, the oldest first; it never belongs to them */
    public function dismissed(Connection $connection, object $note): array
    {
        return $this->near($connection, $note)->where('status', self::DISMISSED)->get()->all();
    }

    private function near(Connection $connection, object $note): Builder
    {
        return DB::table(self::TABLE)->where('connection_id', $connection->id())
            ->where(static fn (Builder $q) => $q->where('reference', (string) $note->reference)->orWhereIn('invoice_id', self::invoicesOf($note))
                ->orWhere('customer_id', (string) $note->customer_id))
            ->orderBy('id');
    }

    /** Whether another credit note made by hand for no task has the customer, currency and amount of this one, so either may be meant. */
    public function rival(Connection $connection, object $note): bool
    {
        return $this->notes($connection)->where('id', '!=', $note->id)->whereNull('task_id')->whereNotIn('status', [InvoiceDocuments::VOID, InvoiceDocuments::DELETED])
            ->where(['customer_id' => $note->customer_id, 'currency' => $note->currency, 'total' => $note->total])->exists();
    }

    /** @return list<string> the invoices a stored credit note was made from or is applied to */
    public static function invoicesOf(object $note): array
    {
        $applied = array_map('strval', array_keys((array) json_decode((string) ($note->applied ?? ''), true)));

        return array_values(array_unique(array_filter(array_merge($applied, [(string) ($note->invoice_id ?? '')]), static fn (string $id) => $id !== '')));
    }

    /** The credit notes linked to no task that may be the one of this task: of its customer, made from its invoice or applied to it. */
    private function free(Connection|string $connection, object $task): Builder
    {
        return $this->notes($connection)->whereNull('task_id')->where(static fn (Builder $q) => $q->where('customer_id', $task->customer_id)
            ->orWhere('invoice_id', (string) $task->invoice_id)->orWhere('applied', 'like', '%' . json_encode((string) $task->invoice_id) . '%'));
    }

    /**
     * @param list<string> $statuses
     * @return list<object> the latest first
     */
    public function list(?string $connectionId, array $statuses, int $offset, int $limit, ?string $order = null): array
    {
        return DB::table(self::TABLE)->when($connectionId !== null, static fn (Builder $q) => $q->where('connection_id', $connectionId))
            ->when($statuses !== [], static fn (Builder $q) => $q->whereIn('status', $statuses))->when($order !== null, static fn (Builder $q) => $q->where('local_id', $order))
            ->orderByDesc('id')->offset($offset)->limit($limit)->get()->all();
    }

    /** @return array<string, list<object>> the tasks of these orders by local id */
    public function ofOrders(Connection $connection, array $orderIds): array
    {
        $found = [];

        foreach ($orderIds === [] ? [] : DB::table(self::TABLE)->where('connection_id', $connection->id())->whereIn('local_id', array_map('strval', $orderIds))->orderBy('id')->get() as $task) {
            $found[(string) $task->local_id][] = $task;
        }

        return $found;
    }

    public function notes(Connection|string $connection): Builder
    {
        return DB::table(CreditNoteDiscovery::TABLE)->where('connection_id', $connection instanceof Connection ? $connection->id() : $connection);
    }

    public static function subject(object $task): string
    {
        return 'refund-task:' . $task->id;
    }

    /** @return array<string, scalar|null> what the accountant needs; no personal data */
    public static function details(object $task): array
    {
        return [
            'order' => (string) $task->local_id,
            'invoice_id' => (string) $task->invoice_id,
            'invoice_number' => (string) ($task->invoice_number ?? ''),
            'amount' => PaymentExporter::plain(Decimal::of($task->amount), (string) $task->currency),
            'returned' => PaymentExporter::plain(Decimal::of($task->returned), (string) $task->currency),
            'currency' => (string) $task->currency,
            'refunded_on' => (string) ($task->refunded_on ?? ''),
            'method_code' => (string) ($task->method_code ?? ''),
            'reference' => (string) $task->reference,
        ] + (($task->ledger_refusal ?? null) === null ? [] : ['ledger_refusal' => (string) $task->ledger_refusal]);
    }

    private function ask(Connection $connection, object $task, string $why = ''): void
    {
        $this->reviews->raise($connection, Reviews::CREDIT_NOTE_TASK, self::subject($task), self::details($task) + ($why === '' ? [] : ['why' => [$why]]));
    }

    /**
     * The credit note in aFina's registry, linked to the invoice it corrects, its order and the refund.
     *
     * @return string|null aFina's id of the credit note; null without a registry
     */
    private function register(Connection $connection, object $task, object $note): ?string
    {
        if ($this->registry === null) {
            return null;
        }

        $country = strtoupper((string) ($connection->config()['organization']['country_code'] ?? ''));
        $currency = (string) ($note->currency ?? $task->currency);
        $exponent = CurrencyTable::exponent($currency);
        $invoice = (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $connection->id(), $connection->environment(), (string) $task->invoice_id);

        try {
            return $this->registry->record(new DocumentChange(
                provider: ZohoConnections::PROVIDER,
                environment: $connection->environment(),
                kind: LegalDocument::CREDIT_NOTE,
                externalId: (string) $note->creditnote_id,
                connectionId: $connection->id(),
                issuerId: 'zoho:' . ($connection->config()['organization_id'] ?? ''),
                jurisdiction: preg_match('/^[A-Z]{2}$/D', $country) === 1 ? $country : null,
                number: (string) ($note->number ?? '') !== '' ? (string) $note->number : null,
                dates: new DocumentDates(InvoiceBuilder::zone($connection)->getName(), (string) ($note->issued_on ?? $task->refunded_on)),
                totals: $exponent === null || $note->total === null ? null : new DocumentTotals(Money::fromDecimalString(Decimal::round(Decimal::of($note->total), $exponent), $currency)),
                links: array_values(array_filter([
                    DocumentLink::order(self::source($task), (string) $task->local_id),
                    $invoice === null ? null : DocumentLink::document($invoice->id, 'corrects'),
                    DocumentLink::payment((string) $task->payment_id, 'refund'),
                ])),
                identifiers: (string) ($note->customer_id ?? '') !== '' ? [InvoiceDocuments::CONTACT_IDENTIFIER => (string) $note->customer_id] : [],
            ))->document->id;
        } catch (DocumentConflictException $e) {
            $this->logger?->warning('aZoho: the credit note differs from the one recorded as issued', ['creditnote_id' => (string) $note->creditnote_id, 'fields' => $e->fields]);
        }

        return (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $connection->id(), $connection->environment(), (string) $note->creditnote_id)?->id;
    }

    /**
     * Records the credit note the accountant made in Zoho in aFina's correction ledger by the external route, under the
     * key aZoho would have used for the refund, so a reservation it left issues with it; then names the aFina refund that
     * paid it back. A refusal of the ledger is logged and changes nothing of the task.
     *
     * @return array{id?: string, refused?: string}|null the correction, or the ledger's reason to refuse it; null with no
     *     ledger or document to record it with
     */
    private function correct(Connection $connection, object $task, object $note, ?string $documentId): ?array
    {
        $ledger = $documentId === null || $this->ledger?->installed() !== true ? null : $this->ledger;
        $original = $ledger === null ? null : LedgerCorrections::original($connection, (string) $task->invoice_id);

        if ($original === null) {
            return null;
        }

        // A voided one the ledger could not withdraw when its task lost it would keep the room of this one.
        $this->withdrawVoided($connection, (string) $task->invoice_id);
        $currency = (string) $task->currency;
        $actor = self::actor($task);
        $evidence = LedgerCorrections::evidence((string) ($note->number ?? ''), (string) $note->creditnote_id);
        $issuedOn = is_string($note->issued_on ?? null) && $note->issued_on !== '' ? substr($note->issued_on, 0, 10) : null;

        try {
            $id = $ledger->record($original, LedgerCorrections::key($connection->id(), (string) $task->refund_key), $currency, $documentId, $issuedOn, 'refund', [],
                $evidence, $actor)['id'];
            $refundId = $task->afina_refund_id ?? null;
            $settled = self::settledMinor($task, $note);

            if (is_string($refundId) && $refundId !== '' && $settled > 0) {
                $ledger->settle($id, $refundId, $settled, $currency,
                    $task->refunded_on === null ? null : substr((string) $task->refunded_on, 0, 10));
            }
        } catch (CorrectionException|\InvalidArgumentException $e) {
            $reason = $e instanceof CorrectionException ? $e->reason : 'invalid';
            $this->logger?->warning("aZoho: aFina's correction ledger refused the credit note made in Zoho", ['creditnote_id' => (string) $note->creditnote_id,
                'reason' => $reason]);

            return isset($id) ? ['id' => $id, 'refused' => $reason] : ['refused' => $reason];
        }

        return ['id' => $id];
    }

    /**
     * What the credit note gave back of the task's refund, in minor units: an approved difference may leave it below the refund;
     * never more than the refund. 0 when it is not known.
     */
    public static function settledMinor(object $task, object $note): int
    {
        $exponent = CurrencyTable::exponent((string) $task->currency);
        $refunded = is_numeric($note->refunded ?? null) ? Decimal::of($note->refunded) : '0';
        $settled = Decimal::cmp($refunded, Decimal::of($task->returned)) < 0 ? $refunded : Decimal::of($task->returned);

        return $exponent === null || Decimal::cmp($settled, '0') <= 0 ? 0
            : Money::fromDecimalString(Decimal::round($settled, $exponent), (string) $task->currency)->amount_minor;
    }

    /**
     * Records the credit note of a closed task in aFina's documents and its correction ledger, as when it was matched: for one
     * matched before aZoho used the ledger.
     *
     * @return array{id?: string, refused?: string}|null as {@see self::correct()}
     */
    public function recordMatched(Connection $connection, object $task, object $note): ?array
    {
        return $this->correct($connection, $task, $note, $this->register($connection, $task, $note));
    }

    /** Who made the task's credit note, as the correction ledger names them: `manager:<id>` of who approved it, else `accountant`. */
    public static function actor(object $task): string
    {
        return $task->status === self::APPROVED && $task->approved_by !== null ? 'manager:' . $task->approved_by : 'accountant';
    }

    /** Cancels the task's credit note in aFina's documents and withdraws its correction; a refusal of the ledger is logged. */
    private function withdraw(Connection $connection, object $task, string $reason): void
    {
        $this->cancelNote($connection, $task->creditnote_id === null ? null : (string) $task->creditnote_id, (string) $task->invoice_id, $reason);
    }

    /**
     * Withdraws a credit note voided or deleted in Zoho that no task holds: one that stopped fitting its task while open was recorded
     * for it, and nothing else would cancel it now.
     */
    public function voidedUnlinked(Connection $connection, object $note, string $reason): void
    {
        foreach (self::invoicesOf($note) ?: [''] as $invoiceId) {
            $this->cancelNote($connection, (string) $note->creditnote_id, $invoiceId, $reason);
        }
    }

    private function cancelNote(Connection $connection, ?string $creditNoteId, string $invoiceId, string $reason): void
    {
        $document = $creditNoteId === null
            ? null : (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $connection->id(), $connection->environment(), $creditNoteId);

        if ($document === null) {
            return;
        }

        if ($this->registry !== null && $document->status() !== DocumentStatus::CANCELLED) {
            $this->registry->transition($document->id, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, reason: $reason, source: ZohoConnections::PROVIDER));
        }

        $invoiceId === '' || $this->withdrawVoided($connection, $invoiceId, [$document->id]);
    }

    /**
     * Withdraws from aFina's correction ledger what it still counts of the accountant's credit notes of the invoice voided or deleted in
     * Zoho. One the ledger refuses, or one an older aFina could not withdraw, stays counted: the next credit note recorded for the invoice,
     * or the next count of its credit notes, tries again.
     *
     * @param list<string> $documentIds aFina's ids of more such credit notes
     */
    public function withdrawVoided(Connection $connection, string $invoiceId, array $documentIds = []): void
    {
        $ledger = $this->ledger?->installed() === true && $this->ledger->withdraws() ? $this->ledger : null;
        $original = $ledger === null ? null : LedgerCorrections::original($connection, $invoiceId);

        foreach ($original === null ? [] : $ledger->standing($original, array_values(array_unique(array_merge($documentIds, $this->voided($connection, $invoiceId))))) as $id) {
            try {
                $ledger->withdraw($id);
            } catch (CorrectionException $e) {
                $this->logger?->warning("aZoho: aFina's correction ledger did not withdraw the credit note voided in Zoho", ['correction_id' => $id, 'reason' => $e->reason]);
            }
        }
    }

    /**
     * aFina's ids of the accountant's credit notes voided or deleted in Zoho that may correct the invoice: made from it, applied to it, or
     * of a customer of its refunds; each cancelled in aFina's documents when its task lost it. With them aZoho's own of the invoice, which
     * one made by hand may have replaced. The ledger tells which it counts for the invoice.
     *
     * @return list<string>
     */
    public function voided(Connection $connection, string $invoiceId): array
    {
        $ids = array_values($this->cancelledOf($connection, $invoiceId, true));

        foreach (DB::table(InvoiceDocuments::TABLE)->where(['connection_id' => $connection->id(), 'doc_type' => CreditNoteDocuments::TYPE, 'parent_zoho_id' => $invoiceId])
            ->whereIn('status', [InvoiceDocuments::VOID, InvoiceDocuments::DELETED])->pluck('zoho_id') as $own) {
            $document = (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $connection->id(), $connection->environment(), (string) $own);
            $document?->status() === DocumentStatus::CANCELLED && $ids[] = $document->id;
        }

        return $ids;
    }

    /**
     * Zoho's ids of the accountant's credit notes of the invoice that aFina holds as cancelled, voided or open when last read, but not
     * deleted: one opened again since is counted neither in aFina's documents nor in its correction ledger. One of the customer of its
     * refunds counts only when aFina linked it to the invoice.
     *
     * @return list<string>
     */
    public function cancelled(Connection $connection, string $invoiceId): array
    {
        return array_keys($this->cancelledOf($connection, $invoiceId, false));
    }

    /** @return array<string, string> aFina's ids of the cancelled ones by Zoho's */
    private function cancelledOf(Connection $connection, string $invoiceId, bool $lost): array
    {
        $customers = DB::table(self::TABLE)->where(['connection_id' => $connection->id(), 'invoice_id' => $invoiceId])->whereNotNull('customer_id')->distinct()
            ->pluck('customer_id')->map('strval')->all();
        $documents = new DocumentQueries();
        $notes = $lost ? $this->notes($connection)->whereIn('status', [InvoiceDocuments::VOID, InvoiceDocuments::DELETED])
            : $this->notes($connection)->where('status', '!=', InvoiceDocuments::DELETED);
        $invoice = $lost ? null : $documents->findByExternal(ZohoConnections::PROVIDER, $connection->id(), $connection->environment(), $invoiceId)?->id;
        $ids = [];

        foreach ($notes->where(static fn (Builder $q) => $q->where('invoice_id', $invoiceId)->orWhere('applied', 'like', '%' . json_encode($invoiceId) . '%')
            ->orWhereIn('customer_id', $customers))->orderBy('id')->get(['creditnote_id', 'invoice_id', 'applied']) as $note) {
            $document = $documents->findByExternal(ZohoConnections::PROVIDER, $connection->id(), $connection->environment(), (string) $note->creditnote_id);
            // The ledger tells which voided ones it counts for the invoice; nothing tells it of one opened again.
            $of = $lost || in_array($invoiceId, self::invoicesOf($note), true)
                || ($invoice !== null && in_array($invoice, array_map(static fn (DocumentLink $link) => $link->id, $document?->linksOf(DocumentLink::DOCUMENT) ?? []), true));

            if ($of && $document?->status() === DocumentStatus::CANCELLED) {
                $ids[(string) $note->creditnote_id] = $document->id;
            }
        }

        return $ids;
    }

    /**
     * Holds the task's credit note in aFina's correction ledger, blocked as the accountant's, when its lines are known in advance:
     * the whole invoice is refunded, or the invoice has a single tax rate; the amounts come from Zoho's invoice. Any other task
     * reserves nothing, as the accountant chooses the lines. A reservation aZoho left under the refund's key before refunds went
     * to the accountant is blocked the same way. A refusal of the ledger is kept with the task and shown with it; the task stays
     * open. Done once per task: an invoice Zoho did not answer is read again only when the refund is delivered again. A task
     * the credit note poller matched meanwhile reserves nothing: its credit note is recorded from what it says.
     *
     * @param list<string> $voided aFina's ids of voided credit notes whose room it takes
     */
    private function reserve(Connection $connection, object $task, array $voided = []): void
    {
        $ledger = $this->ledger?->installed() === true ? $this->ledger : null;
        $original = $ledger === null || !self::reservable($task) ? null : LedgerCorrections::original($connection, (string) $task->invoice_id);

        if ($original === null) {
            return;
        }

        $key = LedgerCorrections::key($connection->id(), (string) $task->refund_key);
        $currency = (string) $task->currency;
        $rates = null;

        try {
            $rates = $ledger->pending($original, $key) !== null ? [] : $this->rates($connection, $task);

            // Reading Zoho's invoice takes a while: the poller may have matched the task's credit note in the meantime.
            if (!self::reservable($this->find((int) $task->id))) {
                return;
            }

            $id = $rates === null ? null : $ledger->reserveBlocked($original, $key, $currency, $rates, 'refund', $ledger->standing($original, $voided));
            $update = ['ledger_state' => $id === null ? self::LEDGER_NOT_RESERVED : self::LEDGER_RESERVED, 'correction_id' => $id];
        } catch (CorrectionException $e) {
            $update = ['ledger_state' => self::LEDGER_REFUSED, 'ledger_refusal' => mb_substr($e->reason, 0, 64)];
        } catch (\InvalidArgumentException) {
            // Amounts of the invoice the ledger cannot take: the accountant's credit note counts from its own total.
            $update = ['ledger_state' => self::LEDGER_NOT_RESERVED, 'correction_id' => null];
        } catch (AZohoException $e) {
            $this->logger?->warning('aZoho: Zoho did not answer the invoice of a refund task, so nothing is reserved for it', ['task' => (int) $task->id, 'code' => $e->errorCode]);

            return;
        }

        // Under the task's lock, which the poller's match waits for, so a task it closed gets no state or question of the reservation.
        $kept = DB::transaction(function () use ($connection, $task, $update, $rates): bool {
            $locked = DB::table(self::TABLE)->where('id', $task->id)->lockForUpdate()->first();

            if (!self::reservable($locked)) {
                $id = $update['correction_id'] ?? null;

                // A concurrent delivery of the refund stored the same reservation: it is the task's, so it is kept.
                if ($id !== null && (string) ($locked->correction_id ?? '') === $id) {
                    return true;
                }

                // Dismissed before this reservation was there to be released: marked, so a failure below is tried again by the status check.
                if ($id !== null && $rates !== [] && $locked?->status === self::DISMISSED) {
                    DB::table(self::TABLE)->where('id', $task->id)->update(['ledger_state' => self::LEDGER_RELEASING, 'correction_id' => $id]);
                }

                return false;
            }

            DB::table(self::TABLE)->where('id', $task->id)->update($update + ['updated_at' => $this->now()]);
            isset($update['ledger_refusal']) && $this->ask($connection, $this->find((int) $task->id));

            return true;
        });

        // Matched or dismissed while the ledger reserved: what this call reserved is taken back unless the match issued it already
        // or the task refers to it.
        if (!$kept && $rates !== [] && ($update['correction_id'] ?? null) !== null) {
            $now = $this->find((int) $task->id);

            if ($now?->status === self::DISMISSED) {
                $this->releaseDismissed($connection, $now);

                return;
            }

            try {
                $ledger->abandon($update['correction_id'], LedgerCorrections::TASK_MATCHED);
            } catch (CorrectionException $e) {
                $this->logger?->warning("aZoho: aFina's correction ledger kept the reservation of a task matched meanwhile", ['task' => (int) $task->id, 'reason' => $e->reason]);
            }
        }
    }

    /** Whether the task is open with nothing tried in aFina's correction ledger yet. */
    private static function reservable(?object $task): bool
    {
        return $task !== null && ($task->ledger_state ?? null) === null && $task->creditnote_id === null && in_array($task->status, self::OPEN, true);
    }

    /**
     * @return array<string, array{0: int, 1: int}>|null the task's credit note per rate, from Zoho's invoice; null when its lines are
     *     the accountant's choice or the invoice does not tell them
     * @throws AZohoException
     */
    private function rates(Connection $connection, object $task): ?array
    {
        $currency = (string) $task->currency;
        $exponent = CurrencyTable::exponent($currency);
        $invoice = $exponent === null ? null : $this->invoices->raw($connection, (string) $task->invoice_id);

        return $invoice === null ? null
            : LedgerCorrections::fromInvoice($invoice, Money::fromDecimalString(Decimal::round(Decimal::of($task->amount), $exponent), $currency)->amount_minor, $currency);
    }

    /**
     * The task ends with no credit note: what it reserved in aFina's correction ledger is free again, with `$reason` (a reason
     * code, {@see LedgerCorrections::TASK_ENDED} by default). Nothing changes in Zoho, and the task itself stays as it is: it is
     * ended by {@see self::dismiss()}.
     *
     * @throws ValidationException REASON_MISSING without a reason
     * @throws CorrectionException
     *
     * @return bool whether a reservation was taken back
     */
    public function release(Connection $connection, object $task, string $reason = LedgerCorrections::TASK_ENDED): bool
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new ValidationException(ValidationException::REASON_MISSING, 'A reason is required to release the reservation of a task.');
        }

        $ledger = $this->ledger?->installed() === true ? $this->ledger : null;
        $original = $ledger === null || $task->creditnote_id !== null ? null : LedgerCorrections::original($connection, (string) $task->invoice_id);
        $pending = $original === null ? null : $ledger->pending($original, LedgerCorrections::key($connection->id(), (string) $task->refund_key));

        if ($pending === null) {
            return false;
        }

        $ledger->abandon($pending, mb_substr($reason, 0, 64));
        DB::table(self::TABLE)->where('id', $task->id)->update(['ledger_state' => self::LEDGER_RELEASED, 'updated_at' => $this->now()]);

        return true;
    }

    /** The commerce source of the task's order: its local type is `{source}.order`. */
    public static function source(object $task): string
    {
        return substr((string) $task->local_type, 0, -strlen('.order'));
    }

    /** @return array<string, mixed> */
    private static function receipt(object $task): array
    {
        return ['order' => (string) $task->local_id, 'accountant_task' => (int) $task->id, 'status' => (string) $task->status, 'invoice_id' => (string) $task->invoice_id,
            'amount' => PaymentExporter::plain(Decimal::of($task->amount), (string) $task->currency), 'currency' => (string) $task->currency];
    }

    /** A mapping that is missing is only not compared. */
    private static function optional(\Closure $read): ?string
    {
        try {
            $value = $read();
        } catch (AZohoException) {
            return null;
        }

        return is_string($value) && $value !== '' ? mb_substr($value, 0, 64) : null;
    }

    private static function text(mixed $value): ?string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';

        return $text === '' ? null : mb_substr($text, 0, 64);
    }

    private function now(): string
    {
        return Carbon::instance($this->clock->now())->setTimezone('UTC')->format('Y-m-d H:i:s');
    }
}
