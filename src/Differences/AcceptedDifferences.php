<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Differences;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aZoho\Invoices\InvoiceDocuments;
use Elcreator\aZoho\Support\Clock;
use Elcreator\aZoho\Support\Decimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The differences between an order and its invoice a person accepted. An acceptance lies beside `drift_flag` and changes no decision of the
 * export, the cancellation or a refund. It holds for one content of both sides and ends with it; ended ones stay as history.
 *
 * The flag stays while an acceptance is in force, and after it ended for another content, so that the new difference is asked about.
 * What takes the flag, as the two are equal again, ends the acceptance too.
 */
final class AcceptedDifferences
{
    public const TABLE = 'azoho_accepted_differences';

    public const ORDER_CHANGED = 'order_changed';
    public const INVOICE_CHANGED = 'invoice_changed';

    /** The totals are the same now. */
    public const EQUAL = 'equal';

    public const VOID = 'void';
    public const DELETED = 'deleted';

    /** Made by a version of aZoho that compared other fields. */
    public const FORMAT = 'format';

    /** Zoho tells times in seconds, by its own clock: after a change this fresh the content is compared once more. */
    private const FRESH_SECONDS = 60;

    /** How often an invoice Zoho gives no time of change for is compared. */
    private const UNDATED_HOURS = 24;

    public function __construct(private readonly Clock $clock)
    {
    }

    /** The acceptance in force for an invoice; inside a transaction as it is now, not as the transaction first saw it. */
    public function open(int $documentId, bool $lock = false): ?object
    {
        return DB::table(self::TABLE)->where('open_document_id', $documentId)->when($lock, static fn (Builder $q) => $q->lockForUpdate())->first();
    }

    /**
     * Whether an invoice has an acceptance in force, as a condition on `azoho_documents`.
     *
     * @param Builder $invoices a query on `azoho_documents`
     */
    public static function whereOpen(Builder $invoices, bool $open = true): Builder
    {
        $accepted = static fn (Builder $q) => $q->from(self::TABLE)->whereColumn(self::TABLE . '.open_document_id', InvoiceDocuments::TABLE . '.id');

        return $open ? $invoices->whereExists($accepted) : $invoices->whereNotExists($accepted);
    }

    /**
     * @param object $row the invoice, locked by the caller
     * @param array{order_total: string, invoice_total: string, order_hash: string, invoice_hash: string, order_revision: int, compared_modified_at: ?string, accepted_by: int, accepted_by_name: ?string, reason: string} $values
     */
    public function insert(object $row, array $values): int
    {
        return DB::table(self::TABLE)->insertGetId($values + [
            'document_id' => $row->id,
            'open_document_id' => $row->id,
            'connection_id' => $row->connection_id,
            'zoho_id' => $row->zoho_id,
            'local_type' => $row->local_type,
            'local_id' => $row->local_id,
            'currency' => $row->currency,
            'hash_version' => Content::VERSION,
            'compare_tried_at' => $this->now(),
            'accepted_at' => $this->now(),
        ]);
    }

    /** Ends an acceptance, unless it ended meanwhile. Another content is a difference to ask about, also when the totals do not show it. */
    public function end(object $accepted, string $reason): void
    {
        DB::connection()->transaction(function () use ($accepted, $reason): void {
            // The invoice first, as everywhere, so that two runs do not block each other.
            DB::table(InvoiceDocuments::TABLE)->where('id', $accepted->document_id)->lockForUpdate()->value('id');
            $ended = DB::table(self::TABLE)->where('id', $accepted->id)->whereNull('ended_at')->update(['open_document_id' => null, 'ended_at' => $this->now(), 'end_reason' => $reason]);

            if ($ended > 0 && in_array($reason, [self::ORDER_CHANGED, self::INVOICE_CHANGED, self::FORMAT], true)) {
                // Only an order that is again as it was invoiced takes a flag with this note.
                DB::table(InvoiceDocuments::TABLE)->where(['id' => $accepted->document_id, 'drift_flag' => false])->update(['drift_flag' => true, 'drift_note' => InvoiceDocuments::ORDER_CHANGED]);
            }
        });
    }

    /**
     * Ends the acceptance of an invoice whose order has another content now. It waits for an acceptance being stored at this moment.
     *
     * @param bool $equal whether the total of the order is the one of the invoice by now
     * @return object|null the one still in force for the order as it is
     */
    public function orderSeen(object $row, OrderSnapshot $order, bool $equal): ?object
    {
        return DB::connection()->transaction(function () use ($row, $order, $equal): ?object {
            DB::table(InvoiceDocuments::TABLE)->where('id', $row->id)->lockForUpdate()->value('id');
            $accepted = $this->open((int) $row->id, true);

            // An order read before the one that was accepted tells nothing.
            if ($accepted === null || $order->revision < (int) $accepted->order_revision) {
                return $accepted;
            }

            $ended = match (true) {
                (int) $accepted->hash_version !== Content::VERSION => self::FORMAT,
                $accepted->order_hash === Content::order($order) => null,
                // A difference of the lines alone, with equal totals, does not end by them.
                default => $equal && Decimal::cmp((string) $accepted->order_total, (string) $accepted->invoice_total) !== 0 ? self::EQUAL : self::ORDER_CHANGED,
            };

            if ($ended === null) {
                return $accepted;
            }

            $this->end($accepted, $ended);

            return null;
        });
    }

    /**
     * Ends the acceptance of an invoice that was just stored with another total, as void, as deleted, or without its flag, as the totals
     * agree within the tolerance by now. A payment or a sent draft ends nothing.
     */
    public function invoiceStored(object $row): void
    {
        $accepted = $this->open((int) $row->id, true);

        if ($accepted === null) {
            return;
        }

        $total = (string) $row->total;
        $ended = match (true) {
            $row->status === InvoiceDocuments::VOID => self::VOID,
            $row->status === InvoiceDocuments::DELETED => self::DELETED,
            // Equal totals were never the difference that was accepted.
            !(bool) $row->drift_flag && Decimal::cmp((string) $accepted->order_total, (string) $accepted->invoice_total) !== 0 => self::EQUAL,
            Decimal::cmp($total, (string) $accepted->invoice_total) === 0 => null,
            Decimal::cmp($total, (string) $accepted->order_total) === 0 => self::EQUAL,
            default => self::INVOICE_CHANGED,
        };
        $ended === null || $this->end($accepted, $ended);
    }

    /** Puts an acceptance behind the others in {@see changed()}; before Zoho is asked, so that one it cannot answer for does not hold them up. */
    public function trying(object $accepted): void
    {
        DB::table(self::TABLE)->where('id', $accepted->id)->update(['compare_tried_at' => $this->now()]);
    }

    /**
     * Compares the invoice Zoho gave by id with the accepted one.
     *
     * @param object $accepted read before Zoho was asked, so that the answer is not older than what was accepted
     * @param array<string, mixed> $invoice
     * @param \DateTimeImmutable|null $modified its `last_modified_time`
     */
    public function invoiceRead(object $accepted, array $invoice, ?\DateTimeImmutable $modified, \DateTimeImmutable $readAt): void
    {
        $hash = Content::invoice($invoice);

        if ($hash === null) {
            return;
        }

        $ended = match (true) {
            (int) $accepted->hash_version !== Content::VERSION => self::FORMAT,
            $accepted->invoice_hash !== $hash => self::INVOICE_CHANGED,
            default => null,
        };

        if ($ended !== null) {
            $this->end($accepted, $ended);

            return;
        }

        DB::table(self::TABLE)->where('id', $accepted->id)->update(['compared_modified_at' => self::compared($modified, $readAt)]);
    }

    /** What to store as compared for an invoice read at `$readAt`; null when it may change again within the same second. */
    public static function compared(?\DateTimeImmutable $modified, \DateTimeImmutable $readAt): ?string
    {
        return $modified === null || $modified > $readAt->modify('-' . self::FRESH_SECONDS . ' seconds') ? null
            : $modified->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * @return list<object> `azoho_documents` rows of accepted invoices Zoho changed since their content was compared, or whose time of
     *     change is not known and which were not read for a day; the one waiting longest first
     */
    public function changed(string $connectionId, int $limit): array
    {
        $undated = $this->clock->now()->modify('-' . self::UNDATED_HOURS . ' hours')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');

        return DB::table(self::TABLE . ' as a')->join(InvoiceDocuments::TABLE . ' as d', 'd.id', '=', 'a.open_document_id')
            ->where('a.connection_id', $connectionId)
            ->where(static fn (Builder $q) => $q
                ->where(static fn (Builder $q) => $q->whereNull('d.zoho_last_modified_at')->where('a.compare_tried_at', '<=', $undated))
                ->orWhere(static fn (Builder $q) => $q->whereNotNull('d.zoho_last_modified_at')
                    ->where(static fn (Builder $q) => $q->whereNull('a.compared_modified_at')->orWhereColumn('a.compared_modified_at', '<', 'd.zoho_last_modified_at'))))
            ->orderBy('a.compare_tried_at')->orderBy('a.id')->limit($limit)->get(['d.*'])->all();
    }

    /**
     * @param list<int> $documentIds
     * @return array<int, list<object>> by document, the latest first
     */
    public static function of(array $documentIds): array
    {
        $found = [];

        foreach ($documentIds === [] ? [] : DB::table(self::TABLE)->whereIn('document_id', $documentIds)->orderByDesc('id')->get() as $accepted) {
            $found[(int) $accepted->document_id][] = $accepted;
        }

        return $found;
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
