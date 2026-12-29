<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Invoices;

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
use Elcreator\aFina\Documents\DocumentTransitionException;
use Elcreator\aFina\Documents\DocumentTotals;
use Elcreator\aFina\Documents\StatusReport;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Minimisation\PanScanner;
use Elcreator\aFina\References\ExternalReference;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Differences\AcceptedDifferences;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\InDoubtException;
use Elcreator\aZoho\Exceptions\PolicyException;
use Elcreator\aZoho\Refunds\CreditNoteDocuments;
use Elcreator\aZoho\Routing\ConnectionRouter;
use Elcreator\aZoho\Support\Clock;
use Elcreator\aZoho\Support\Decimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;

/**
 * What aZoho knows of an exported invoice: the `azoho_documents` row (Zoho status, totals, drift),
 * the document in aFina's registry and the `InvoiceCreated` event (§20.2), published once.
 */
final class InvoiceDocuments
{
    public const TABLE = 'azoho_documents';
    public const TYPE = 'invoice';
    public const SOURCE = 'azoho';

    /** The event's entity type: the kernel takes no dots, so not `zoho.books.invoice` as references have. */
    public const EVENT_ENTITY = 'zoho_books_invoice';

    public const CREATED = 'InvoiceCreated';

    /** The document identifier naming the customer's Zoho contact. */
    public const CONTACT_IDENTIFIER = 'zoho_contact_id';

    public const DRAFT = 'draft';
    public const DELETED = 'deleted_remote';
    public const VOID = 'void';

    /** Statuses of an invoice that surely is issued; a draft waiting for an approval in Zoho has others. */
    private const ISSUED = ['sent', 'viewed', 'overdue', 'unpaid', 'partially_paid', 'paid'];

    /** How long after the issue aFina e-mails a document (BuyerMails::GIVE_UP_SECONDS). */
    private const MAILED_DAYS = 3;

    /** `drift_note` of an order changed after its invoice could not follow any more. */
    public const ORDER_CHANGED = 'order_changed';

    /** `drift_note` of a draft whose total was changed in Zoho: it is the accountant's, and aZoho no longer rewrites it. */
    public const EDITED = 'edited_in_zoho';

    private const EMITTED_CREATED = 1;

    /** Longer than one request to Zoho can take with a token refresh; also what ends the hold of a void that never ended. */
    private const VOIDING_SECONDS = 600;

    /** Every change of an invoice stored here ends an acceptance made for another one. */
    public readonly AcceptedDifferences $accepted;

    public function __construct(
        private readonly EventPublisher $publisher,
        private readonly ?DocumentRegistry $registry,
        private readonly Clock $clock,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->accepted = new AcceptedDifferences($clock);
    }

    /** Whether an invoice with this Zoho status surely is issued. */
    public static function issued(string $status): bool
    {
        return in_array($status, self::ISSUED, true);
    }

    /** @return list<object> issued invoices that changed in the days aFina would still e-mail them, and whose status it was not told, the latest first */
    public function untold(Connection $connection, int $limit): array
    {
        $since = Carbon::instance($this->clock->now()->modify('-' . self::MAILED_DAYS . ' days'));

        return DB::table(self::TABLE)->where(['connection_id' => $connection->id(), 'doc_type' => self::TYPE])->whereIn('status', self::ISSUED)->where('updated_at', '>=', $since)
            ->where(static fn (Builder $q) => $q->whereNull('mail_told')->orWhereColumn('mail_told', '<>', 'status'))
            ->orderByDesc('updated_at')->orderByDesc('id')->limit($limit)->get()->all();
    }

    public function mailTold(object $row, string $status): void
    {
        DB::table(self::TABLE)->where('id', $row->id)->update(['mail_told' => $status]);
    }

    public function find(Connection $connection, string $invoiceId): ?object
    {
        return DB::table(self::TABLE)->where(['connection_id' => $connection->id(), 'doc_type' => self::TYPE, 'zoho_id' => $invoiceId])->first();
    }

    /**
     * Stores the state Zoho reported and compares its total with the order's (§14.3 step 6).
     *
     * @param array{zoho_id: string, number: string, status: string, total: string, balance: string, exchange_rate?: ?string} $invoice
     * @param bool $first only when nothing is stored of the invoice yet
     * @param bool $outdated whether the order changed and the invoice did not follow, which equal totals do not show
     */
    public function store(Connection $connection, OrderSnapshot $order, ExternalReference $reference, array $invoice, string $orderTotal, string $tolerance, bool $first = false, bool $outdated = false): object
    {
        $now = Carbon::instance($this->clock->now());
        $drift = Decimal::sub($invoice['total'], $orderTotal);
        $identity = ['connection_id' => $connection->id(), 'doc_type' => self::TYPE, 'zoho_id' => $invoice['zoho_id']];
        $values = [
            'external_ref_id' => $reference->id,
            'zoho_number' => $invoice['number'],
            'local_type' => ConnectionRouter::orderType($order),
            'local_id' => $order->localId,
            'status' => $invoice['status'],
            'finalized' => $invoice['status'] !== self::DRAFT,
            'currency' => strtoupper($order->currency),
            'total' => $invoice['total'],
            'exported_total' => null,
            'balance' => $invoice['balance'],
            'local_total' => $orderTotal,
            'drift_amount' => $drift,
            'drift_flag' => $outdated || Decimal::cmp(Decimal::abs($drift), $tolerance) > 0,
            'drift_note' => $outdated ? self::ORDER_CHANGED : null,
            'trigger_name' => $reference->metadata['trigger'] ?? null,
            'last_seen_at' => $now,
            'updated_at' => $now,
        ] + (isset($invoice['exchange_rate']) ? ['exchange_rate' => $invoice['exchange_rate']] : []);

        if ($first || DB::table(self::TABLE)->where($identity)->update($values) === 0) {
            DB::table(self::TABLE)->insertOrIgnore($identity + $values + ['created_at' => $now]);
        }

        $row = $this->find($connection, $invoice['zoho_id']);
        $this->accepted->invoiceStored($row);

        return $row;
    }

    public function status(object $row, string $status, ?string $balance = null): void
    {
        $now = Carbon::instance($this->clock->now());
        DB::table(self::TABLE)->where('id', $row->id)->update(['status' => $status, 'finalized' => $status !== self::DRAFT, 'last_seen_at' => $now, 'updated_at' => $now]
            + ($balance === null ? [] : ['balance' => $balance]));

        if (in_array($status, [self::VOID, self::DELETED], true)) {
            $this->accepted->invoiceStored((object) (['status' => $status] + (array) $row));
        }
    }

    /** The total aZoho last exported or took over itself; `total` may be a later one the status check found in Zoho. */
    public static function exportedTotal(object $row): string
    {
        return Decimal::of((string) ($row->exported_total ?? $row->total));
    }

    /**
     * Stores what the status check (§19.1) read of the invoice. It only tells: the total aZoho exported is kept beside a
     * new one, so an edit in Zoho is still recognised by the export and the cancellation, and a flagged order change stays flagged.
     *
     * @param array{status: ?string, number: ?string, total: ?string, balance: ?string, modified: ?\DateTimeImmutable} $seen null for what Zoho did not tell
     * @param \DateTimeImmutable $readAt when the reading began; a row stored since is newer and stays as it is
     * @param string $tolerance the largest gap to the order the export accepts
     * @return array{before: object, after: object}|null null when the row is newer
     */
    public function observe(Connection $connection, object $row, array $seen, \DateTimeImmutable $readAt, string $tolerance, ?ExternalReference $reference): ?array
    {
        return DB::connection()->transaction(function () use ($connection, $row, $seen, $readAt, $tolerance, $reference): ?array {
            $before = DB::table(self::TABLE)->where('id', $row->id)->lockForUpdate()->first();

            if ($before === null || self::seenSince($before, $readAt)) {
                return null;
            }

            $status = $seen['status'] ?? (string) $before->status;
            $values = [
                'status' => $status,
                'finalized' => $status !== self::DRAFT,
                'zoho_number' => $seen['number'] ?? $before->zoho_number,
                'balance' => $seen['balance'] ?? $before->balance,
                'zoho_last_modified_at' => $seen['modified']?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s') ?? $before->zoho_last_modified_at,
                'last_seen_at' => $readAt->format('Y-m-d H:i:s'),
                'updated_at' => Carbon::instance($this->clock->now()),
            ];

            if ($seen['total'] !== null && Decimal::cmp($seen['total'], (string) $before->total) !== 0) {
                $values += $this->otherTotal($before, $seen['total'], $tolerance);
            }

            DB::table(self::TABLE)->where('id', $before->id)->update($values);
            $after = DB::table(self::TABLE)->where('id', $before->id)->first();
            $this->accepted->invoiceStored($after);

            // Also what an export or payment stored before without telling aFina.
            if ($this->registry !== null && $reference !== null) {
                $this->follow($connection, $reference, $after);
            }

            return ['before' => $before, 'after' => $after];
        });
    }

    /**
     * Stores that Zoho no longer has the invoice.
     *
     * @return bool whether that is new; false also when the row is newer than the reading
     */
    public function missing(object $row, \DateTimeImmutable $readAt): bool
    {
        return DB::connection()->transaction(function () use ($row, $readAt): bool {
            $current = DB::table(self::TABLE)->where('id', $row->id)->lockForUpdate()->first();

            if ($current === null || self::seenSince($current, $readAt) || $current->status === self::DELETED) {
                return false;
            }

            DB::table(self::TABLE)->where('id', $current->id)->update(['status' => self::DELETED, 'finalized' => true,
                'last_seen_at' => $readAt->format('Y-m-d H:i:s'), 'updated_at' => Carbon::instance($this->clock->now())]);
            $this->accepted->invoiceStored((object) (['status' => self::DELETED] + (array) $current));

            return true;
        });
    }

    /**
     * @return list<object> invoices Zoho changed since their content was compared with the order, the one waiting longest first.
     *     One without a time of change is read by the search for deleted ones.
     */
    public function unread(string $connectionId, int $limit): array
    {
        return DB::table(self::TABLE)->where(['connection_id' => $connectionId, 'doc_type' => self::TYPE])->where('status', '<>', self::DELETED)->whereNotNull('zoho_last_modified_at')
            ->where(static fn (Builder $q) => $q->whereNull('content_read_at')->orWhereColumn('content_read_at', '<', 'zoho_last_modified_at'))
            ->orderBy('content_tried_at')->orderBy('id')->limit($limit)->get()->all();
    }

    /** Puts an invoice behind the others in {@see unread()}; before Zoho is asked, so that one it cannot answer for does not hold them up. */
    public function trying(object $row): void
    {
        DB::table(self::TABLE)->where('id', $row->id)->update(['content_tried_at' => $this->clock->now()->format('Y-m-d H:i:s')]);
    }

    /** @param \DateTimeImmutable|null $modified its `last_modified_time` */
    public function contentRead(object $row, ?\DateTimeImmutable $modified, \DateTimeImmutable $readAt): void
    {
        DB::table(self::TABLE)->where('id', $row->id)->update(['content_read_at' => AcceptedDifferences::compared($modified, $readAt)]);
    }

    /** Times are kept in whole seconds, so the same second counts as later. */
    private static function seenSince(object $row, \DateTimeImmutable $readAt): bool
    {
        return $row->last_seen_at !== null && (string) $row->last_seen_at >= $readAt->format('Y-m-d H:i:s');
    }

    /** @return array<string, mixed> */
    private function otherTotal(object $before, string $total, string $tolerance): array
    {
        $exported = self::exportedTotal($before);
        $drift = Decimal::sub($total, Decimal::of((string) ($before->local_total ?? $exported)));
        $values = ['total' => $total, 'exported_total' => Decimal::cmp($total, $exported) === 0 ? null : $exported, 'drift_amount' => $drift];

        $flags = static fn (string $amount): bool => Decimal::cmp(Decimal::abs($amount), $tolerance) > 0;

        // In between, only the export knows the tolerance of this order: a flag it set stays, one for more than `$tolerance` is over.
        return $before->drift_note === self::ORDER_CHANGED ? $values : $values + match (true) {
            Decimal::cmp($drift, '0') === 0 => ['drift_flag' => false, 'drift_note' => null],
            $flags($drift) => ['drift_flag' => true, 'drift_note' => $values['exported_total'] === null ? null : self::EDITED],
            $before->drift_note === self::EDITED && $flags(Decimal::of((string) $before->drift_amount)) => ['drift_flag' => false, 'drift_note' => null],
            default => [],
        };
    }

    /** Moves the document in aFina after Zoho: a draft that was finalized is issued, a void one cancelled. Nothing is registered anew. */
    private function follow(Connection $connection, ExternalReference $reference, object $row): void
    {
        if ($row->status === self::VOID) {
            $this->cancelDocument($connection, $row);
        } elseif (in_array($row->status, self::ISSUED, true) && $this->document($connection, $row)?->status() === DocumentStatus::DRAFT) {
            $this->record($connection, preg_replace('/\.order$/D', '', (string) $row->local_type), (string) $row->local_id, $reference, $row);
        }
    }

    /**
     * Sends the void of the invoice while no refund can credit it. Refunds and voids of an invoice decide one after
     * another under the lock of its row, which is not held while Zoho is asked. A refund stays held back until `voiding_until`,
     * also after a void that went through, for one that read the invoice before; a void Zoho surely did not apply ends that at once.
     *
     * @param \Closure(): void $send
     * @throws PolicyException CANCEL_WITH_PAYMENTS when a credit note came first
     * @throws AZohoException what $send throws
     */
    public function voiding(object $row, \Closure $send): void
    {
        $until = $this->clock->now()->modify('+' . self::VOIDING_SECONDS . ' seconds')->format('Y-m-d H:i:s');
        $before = DB::connection()->transaction(static function () use ($row, $until): ?string {
            $current = DB::table(self::TABLE)->where('id', $row->id)->lockForUpdate()->first();

            if (DB::table(self::TABLE)->where(['connection_id' => $row->connection_id, 'doc_type' => CreditNoteDocuments::TYPE, 'parent_zoho_id' => $row->zoho_id])
                ->whereNotIn('status', [self::VOID, self::DELETED])->exists()) {
                throw new PolicyException(PolicyException::CANCEL_WITH_PAYMENTS, "A credit note of Zoho invoice {$row->zoho_number} was made or is on the way.", ['invoice_id' => $row->zoho_id]);
            }

            DB::table(self::TABLE)->where('id', $row->id)->update(['voiding_until' => $until]);

            return $current?->voiding_until;
        });

        try {
            $send();
        } catch (InDoubtException $e) {
            throw $e;
        } catch (AZohoException $e) {
            // Back to what an earlier void in doubt left; not when another void took over since.
            DB::table(self::TABLE)->where(['id' => $row->id, 'voiding_until' => $until])->update(['voiding_until' => $before]);

            throw $e;
        }
    }

    /** Whether a void of the invoice may have been on the way at `$at`, a time of the {@see Clock}, or since. */
    public static function voidingAfter(?object $row, \DateTimeImmutable $at): bool
    {
        return ($row->voiding_until ?? null) !== null && (string) $row->voiding_until >= $at->format('Y-m-d H:i:s');
    }

    /** Flags an invoice the order no longer matches; nothing is corrected in Zoho (§9.2). */
    public function outdated(object $row, string $orderTotal): void
    {
        DB::table(self::TABLE)->where('id', $row->id)->update([
            'local_total' => $orderTotal,
            'drift_amount' => Decimal::sub(Decimal::of((string) $row->total), $orderTotal),
            'drift_flag' => true,
            'drift_note' => self::ORDER_CHANGED,
            'updated_at' => Carbon::instance($this->clock->now()),
        ]);
    }

    /**
     * Keeps a draft as the accountant changed it.
     *
     * @param array{total: string, balance: string} $invoice as Zoho has it now
     */
    public function edited(object $row, array $invoice, string $orderTotal): void
    {
        $now = Carbon::instance($this->clock->now());
        DB::table(self::TABLE)->where('id', $row->id)->update([
            'total' => $invoice['total'],
            'exported_total' => null,
            'balance' => $invoice['balance'],
            'local_total' => $orderTotal,
            'drift_amount' => Decimal::sub($invoice['total'], $orderTotal),
            'drift_flag' => true,
            'drift_note' => self::EDITED,
            'last_seen_at' => $now,
            'updated_at' => $now,
        ]);
        $this->accepted->invoiceStored((object) (['total' => $invoice['total'], 'drift_flag' => true] + (array) $row));
    }

    /** Corrects the amounts of a flagged invoice whose order has another total by now; the flag and the note stay for the export to decide. */
    public function orderTotal(object $row, string $orderTotal): void
    {
        DB::table(self::TABLE)->where(['id' => $row->id, 'drift_flag' => true])->update([
            'local_total' => $orderTotal,
            'drift_amount' => DB::raw('total - ' . Decimal::of($orderTotal)),
            'updated_at' => Carbon::instance($this->clock->now()),
        ]);
    }

    /** The order is again as it was invoiced: takes the flag of {@see outdated()} back. */
    public function current(object $row, string $orderTotal, string $tolerance): void
    {
        if ($row->drift_note !== self::ORDER_CHANGED) {
            return;
        }

        $drift = Decimal::sub(Decimal::of((string) $row->total), $orderTotal);
        $differs = Decimal::cmp(Decimal::abs($drift), $tolerance) > 0;
        DB::connection()->transaction(function () use ($row, $orderTotal, $drift, $differs): void {
            DB::table(self::TABLE)->where('id', $row->id)->update([
                'local_total' => $orderTotal,
                'drift_amount' => $drift,
                'drift_flag' => $differs,
                'drift_note' => null,
                'updated_at' => Carbon::instance($this->clock->now()),
            ]);

            // One for a change that is on no invoice, such as the language, is still in force here.
            if (!$differs && ($open = $this->accepted->open((int) $row->id, true)) !== null) {
                $this->accepted->end($open, AcceptedDifferences::EQUAL);
            }
        });
    }

    /**
     * The invoice in aFina's document registry: a draft until Zoho finalized it, then issued with
     * frozen content. A later edit in Zoho does not rewrite the issued record; a void cancels it.
     */
    public function register(Connection $connection, OrderSnapshot $order, ExternalReference $reference, object $row): void
    {
        if ($this->registry === null || $row->status === self::DELETED) {
            return;
        }

        $row->status === self::VOID ? $this->cancelDocument($connection, $row) : $this->record($connection, $order->source, $order->localId, $reference, $row);
    }

    public function document(Connection $connection, object $row): ?LegalDocument
    {
        return (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $connection->id(), $connection->environment(), (string) $row->zoho_id);
    }

    private function cancelDocument(Connection $connection, object $row): void
    {
        $document = $this->document($connection, $row);

        if ($document !== null && $document->status() !== DocumentStatus::CANCELLED) {
            $this->registry->transition($document->id, new StatusReport(DocumentStatus::LIFECYCLE, DocumentStatus::CANCELLED, reason: 'void', source: ZohoConnections::PROVIDER));
        }
    }

    private function record(Connection $connection, string $source, string $localId, ExternalReference $reference, object $row): void
    {
        $country = strtoupper((string) ($connection->config()['organization']['country_code'] ?? ''));
        $total = self::money((string) $row->total, (string) $row->currency);
        $contact = (string) ($reference->metadata['contact_id'] ?? '');

        try {
            $this->registry->record(new DocumentChange(
                provider: ZohoConnections::PROVIDER,
                environment: $connection->environment(),
                kind: LegalDocument::INVOICE,
                externalId: (string) $row->zoho_id,
                connectionId: $connection->id(),
                issuerId: 'zoho:' . ($connection->config()['organization_id'] ?? ''),
                jurisdiction: preg_match('/^[A-Z]{2}$/D', $country) === 1 ? $country : null,
                number: (string) $row->zoho_number !== '' ? (string) $row->zoho_number : null,
                dates: new DocumentDates(InvoiceBuilder::zone($connection)->getName(), $reference->metadata['date'] ?? null),
                totals: $total !== null && $total->amount_minor >= 0 ? new DocumentTotals($total) : null,
                links: [DocumentLink::order($source, $localId)],
                identifiers: $contact !== '' ? [self::CONTACT_IDENTIFIER => $contact] : [],
                lifecycle: (bool) $row->finalized ? DocumentStatus::ISSUED : DocumentStatus::DRAFT,
            ));
        } catch (DocumentConflictException $e) {
            $this->logger?->warning('aZoho: the invoice differs from the one recorded as issued', ['invoice_id' => $row->zoho_id, 'fields' => $e->fields]);
        } catch (DocumentTransitionException) {
            // Opened again in Zoho after it was void: aFina keeps a cancelled document cancelled.
            $this->logger?->warning('aZoho: the invoice is open again in Zoho, but cancelled in aFina', ['invoice_id' => $row->zoho_id]);
        }
    }

    /**
     * Publishes `InvoiceCreated` unless it was: the bit and the event commit together. The payload has
     * no `invoice_id` (§21 lists one): aFina refuses payload digits that pass for a card number, as one
     * Zoho id in ten does. The id is the event's `source_entity_id`, which is not scanned.
     */
    public function announce(Connection $connection, OrderSnapshot $order, ExternalReference $reference, object $row, ?IntegrationEvent $cause): void
    {
        DB::connection()->transaction(function () use ($connection, $order, $reference, $row, $cause): void {
            $current = DB::table(self::TABLE)->where('id', $row->id)->lockForUpdate()->first();

            if ($current === null || ((int) $current->emitted & self::EMITTED_CREATED) !== 0) {
                return;
            }

            $now = Timestamp::format($this->clock->now());
            $correlation = $cause?->correlation_id ?? IntegrationEvent::newId();
            DB::table(self::TABLE)->where('id', $row->id)->update(['emitted' => (int) $current->emitted | self::EMITTED_CREATED, 'correlation_id' => $correlation]);
            $this->publisher->publish(new IntegrationEvent(
                IntegrationEvent::newId(), self::CREATED, 1, self::SOURCE, self::EVENT_ENTITY, (string) $current->zoho_id, $connection->id(), $now, $now, $correlation, $cause?->event_id,
                [
                    'service' => 'books',
                    'environment' => $connection->environment(),
                    'organization_id' => self::unlikeCard((string) ($connection->config()['organization_id'] ?? '')),
                    'invoice_number' => self::unlikeCard((string) $current->zoho_number),
                    'status' => (string) $current->status,
                    'currency' => (string) $current->currency,
                    'total_minor' => self::money((string) $current->total, (string) $current->currency)?->amount_minor,
                    'balance_minor' => self::money((string) $current->balance, (string) $current->currency)?->amount_minor,
                    'date' => $reference->metadata['date'] ?? null,
                    'reference_number' => self::unlikeCard((string) ($reference->metadata['reference'] ?? '')),
                    'role' => 'primary',
                    'local' => ['type' => ConnectionRouter::orderType($order), 'id' => $order->localId],
                    'trigger' => $reference->metadata['trigger'] ?? null,
                    'adopted' => (bool) ($reference->metadata['adopted'] ?? false),
                    'drift_amount_minor' => self::money((string) $current->drift_amount, (string) $current->currency)?->amount_minor,
                ],
            ));
        });
    }

    /** Null for a number aFina would take for a card's, which would refuse the whole event. */
    private static function unlikeCard(string $value): ?string
    {
        return $value === '' || PanScanner::hasPan($value) ? null : $value;
    }

    private static function money(string $amount, string $currency): ?Money
    {
        $exponent = CurrencyTable::exponent($currency);

        return $exponent === null ? null : Money::fromDecimalString(Decimal::round($amount, $exponent), $currency);
    }
}
