<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Payments;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\References\ExternalReference;
use Elcreator\aZoho\Differences\AcceptedDifferences;
use Elcreator\aZoho\Invoices\InvoiceDocuments;
use Elcreator\aZoho\Support\Clock;
use Elcreator\aZoho\Support\Minor;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * `azoho_payments`: every payment aZoho knows on an exported invoice, whoever entered it, and which invoices have payments still to
 * read. A payment aZoho sends is written here before the request, so that it is never taken for one a person entered.
 */
final class PaymentRows
{
    public const TABLE = 'azoho_payments';
    public const IMPORTS = 'azoho_payment_imports';

    /** Sent by aZoho for money the shop received, or entered in Zoho. */
    public const SHOP = 'shop';
    public const ZOHO = 'zoho';

    public const SENDING = 'sending';
    public const LINKED = 'linked';

    /** May still turn out to be one aZoho sent. */
    public const WAITING = 'waiting';

    /** Waits for a person. */
    public const HELD = 'held';
    public const CAPTURED = 'captured';

    /** Waits for a person in aFina's review of money recorded in an accounting service. */
    public const EXTERNAL = 'external';

    /** A person said that it is no other money than the shop has. */
    public const DISMISSED = 'dismissed';

    /** Entered before payments were taken over. */
    public const HISTORY = 'history';

    /** Removed in Zoho before it was recorded, or taken out of the shop's money by a person in aFina. */
    public const GONE = 'gone';

    public function __construct(private readonly Clock $clock)
    {
    }

    /** Whether a payment of aFina was made from one entered in Zoho: it never goes back there, whatever the event tells of its provider. */
    public static function imported(string $financePaymentId): bool
    {
        return $financePaymentId !== '' && DB::table(self::TABLE)->where('finance_payment_id', $financePaymentId)->exists();
    }

    /**
     * Keeps that a payment is about to be sent, before it is.
     *
     * @param array<string, mixed> $sent as {@see PaymentExporter} keeps it for its own search
     */
    public function sending(Connection $connection, string $fact, array $sent): void
    {
        $this->shop($connection, $fact, 'attempt-' . substr(hash('sha256', $connection->id() . "\n" . $fact), 0, 40), self::SENDING, $sent);
    }

    /** Keeps the Zoho payment of a capture, also one an older version sent. */
    public function linked(Connection $connection, ExternalReference $payment): void
    {
        $this->shop($connection, (string) $payment->local->localId, $payment->externalId, self::LINKED, $payment->metadata ?? []);
    }

    /** @param array<string, mixed> $sent */
    private function shop(Connection $connection, string $fact, string $paymentId, string $status, array $sent): void
    {
        $applied = [];

        foreach (array_filter((array) ($sent['invoices'] ?? []), is_array(...)) as $row) {
            $applied[(string) ($row['invoice_id'] ?? '')] = $row['amount_applied'] ?? null;
        }

        $currency = strtoupper((string) ($sent['currency'] ?? ''));
        $documents = DB::table(InvoiceDocuments::TABLE)->where(['connection_id' => $connection->id(), 'doc_type' => InvoiceDocuments::TYPE])
            ->whereIn('zoho_id', array_map('strval', array_keys($applied)))->get(['zoho_id', 'local_type', 'local_id']);

        DB::connection()->transaction(function () use ($connection, $fact, $paymentId, $status, $sent, $applied, $currency, $documents): void {
            foreach ($documents as $document) {
                $key = $this->key($connection, $paymentId, (string) $document->zoho_id);
                $values = [
                    'connection_id' => $connection->id(),
                    'local_type' => $document->local_type,
                    'local_id' => $document->local_id,
                    'origin' => self::SHOP,
                    'status' => $status,
                    'amount_minor' => Minor::of($applied[(string) $document->zoho_id], $currency),
                    'currency' => strlen($currency) === 3 ? $currency : null,
                    'payment_minor' => Minor::of($sent['amount'] ?? null, $currency),
                    'paid_on' => $sent['date'] ?? null,
                    'payment_number' => ($sent['number'] ?? '') === '' ? null : mb_substr((string) $sent['number'], 0, 64),
                    'fact_id' => $fact,
                ];
                DB::table(self::TABLE)->insertOrIgnore($key + $values + ['created_at' => $this->now(), 'updated_at' => $this->now()]);
                // One seen in Zoho before aZoho knew it as its own is its own now. Money recorded from a payment is never forgotten.
                DB::table(self::TABLE)->where($key)->where('status', '<>', self::CAPTURED)->update($values + ['doubts' => null, 'updated_at' => $this->now()]);
            }

            if ($status === self::LINKED) {
                DB::table(self::TABLE)->where(['connection_id' => $connection->id(), 'fact_id' => $fact, 'status' => self::SENDING])->delete();
            }
        });
    }

    /** @return array<string, object> by Zoho payment id */
    public function ofInvoice(Connection $connection, string $invoiceId): array
    {
        $rows = [];

        foreach (DB::table(self::TABLE)->where(['connection_id' => $connection->id(), 'invoice_id' => $invoiceId])->orderBy('id')->get() as $row) {
            $rows[(string) $row->payment_id] = $row;
        }

        return $rows;
    }

    /** What was recorded of a Zoho payment for its other invoices. */
    public function recordedElsewhere(Connection $connection, string $paymentId, string $invoiceId): int
    {
        return (int) DB::table(self::TABLE)->where(['environment' => $connection->environment(), 'organization_id' => self::organization($connection), 'payment_id' => $paymentId,
            'status' => self::CAPTURED])->where('invoice_id', '<>', $invoiceId)->sum('amount_minor');
    }

    /** @param array<string, mixed> $values */
    public function save(Connection $connection, object $document, string $paymentId, array $values): object
    {
        $key = $this->key($connection, $paymentId, (string) $document->zoho_id);
        DB::table(self::TABLE)->insertOrIgnore($key + $values + ['connection_id' => $connection->id(), 'local_type' => $document->local_type, 'local_id' => $document->local_id,
            'origin' => self::ZOHO, 'status' => self::WAITING, 'created_at' => $this->now(), 'updated_at' => $this->now()]);
        DB::table(self::TABLE)->where($key)->where('origin', self::ZOHO)->update($values + ['updated_at' => $this->now()]);

        return DB::table(self::TABLE)->where($key)->first();
    }

    /** Waits until no status check decides on the payments of the invoice, and keeps the next one out until the transaction ends. */
    public function lock(string $connectionId, string $invoiceId): void
    {
        DB::table(InvoiceDocuments::TABLE)->where(['connection_id' => $connectionId, 'doc_type' => InvoiceDocuments::TYPE, 'zoho_id' => $invoiceId])->lockForUpdate()->value('id');
    }

    public function held(string $connectionId, string $paymentId, string $invoiceId): ?object
    {
        return DB::table(self::TABLE)->where(['connection_id' => $connectionId, 'payment_id' => $paymentId, 'invoice_id' => $invoiceId, 'status' => self::HELD])->first();
    }

    /** A payment entered in Zoho as aFina's ledger names it: the invoice is its allocation. */
    public function entered(string $connectionId, string $environment, string $organization, string $paymentId, string $invoiceId): ?object
    {
        return DB::table(self::TABLE)->where(['environment' => $environment, 'organization_id' => $organization, 'payment_id' => $paymentId, 'invoice_id' => $invoiceId,
            'connection_id' => $connectionId, 'origin' => self::ZOHO])->first();
    }

    /**
     * The rows of Zoho payments that count for other invoices, as aFina's ledger recorded them.
     *
     * @param list<array-key> $paymentIds
     * @return list<object>
     */
    public function countedElsewhere(Connection $connection, array $paymentIds, string $invoiceId): array
    {
        return $paymentIds === [] ? [] : DB::table(self::TABLE)->where(['environment' => $connection->environment(), 'organization_id' => self::organization($connection), 'connection_id' => $connection->id(),
            'origin' => self::ZOHO, 'status' => self::CAPTURED])->whereIn('payment_id', array_map('strval', $paymentIds))->where('invoice_id', '<>', $invoiceId)->whereNotNull('money_id')->orderBy('id')->get()->all();
    }

    /**
     * Reads the invoices again in the next check on which this payment, or one of these orders, has a payment that waits.
     *
     * @param non-empty-list<array{0: string, 1: string}> $orders source and local id
     * @return int invoices
     */
    public function againOpen(Connection $connection, string $paymentId, array $orders): int
    {
        $invoices = DB::table(self::TABLE)->where(['connection_id' => $connection->id(), 'origin' => self::ZOHO])->whereIn('status', [self::WAITING, self::HELD, self::EXTERNAL])
            ->where(static function (Builder $q) use ($paymentId, $orders): void {
                $q->where('payment_id', $paymentId);

                foreach ($orders as [$source, $id]) {
                    $q->orWhere(static fn (Builder $q) => $q->where(['local_type' => $source . '.order', 'local_id' => $id]));
                }
            })->distinct()->orderBy('invoice_id')->pluck('invoice_id')->all();

        foreach ($invoices as $invoice) {
            $this->again($connection->id(), (string) $invoice);
        }

        return count($invoices);
    }

    /** @param array<string, mixed> $values */
    public function update(object $row, array $values): void
    {
        DB::table(self::TABLE)->where('id', $row->id)->update($values + ['updated_at' => $this->now()]);
    }

    /**
     * Updates a payment that still has the status it was read with.
     *
     * @param array<string, mixed> $values
     */
    public function change(object $row, array $values): bool
    {
        return DB::table(self::TABLE)->where(['id' => $row->id, 'status' => $row->status])->update($values + ['updated_at' => $this->now()]) > 0;
    }

    /**
     * The invoices whose payments are to be read: Zoho changed them since, or something on them is to be looked at again. The one
     * waiting longest is first.
     *
     * @return list<object> rows of `azoho_documents`
     */
    public function due(Connection $connection, int $limit): array
    {
        return DB::table(InvoiceDocuments::TABLE)->where(['connection_id' => $connection->id(), 'doc_type' => InvoiceDocuments::TYPE])
            ->where(fn (Builder $q) => $q->where('payments_next_at', '<=', $this->now())
                ->orWhere(static fn (Builder $q) => $q->whereNotNull('zoho_last_modified_at')
                    ->where(static fn (Builder $q) => $q->whereNull('payments_read_at')->orWhereColumn('payments_read_at', '<', 'zoho_last_modified_at')))
                // The check of open invoices found it deleted, which moves no time.
                ->orWhere(static fn (Builder $q) => $q->where('status', InvoiceDocuments::DELETED)->whereExists(static fn (Builder $q) => $q->from(self::TABLE)
                    ->whereColumn(self::TABLE . '.invoice_id', InvoiceDocuments::TABLE . '.zoho_id')->whereColumn(self::TABLE . '.connection_id', InvoiceDocuments::TABLE . '.connection_id')
                    ->where(self::TABLE . '.status', self::CAPTURED)->whereNull(self::TABLE . '.problem'))))
            ->orderBy('payments_tried_at')->orderBy('id')->limit($limit)->get()->all();
    }

    /** Puts an invoice behind the others before Zoho is asked, so that one it cannot answer for does not hold them up. */
    public function trying(object $document): void
    {
        DB::table(InvoiceDocuments::TABLE)->where('id', $document->id)->update(['payments_tried_at' => $this->now()]);
    }

    /**
     * @param \DateTimeImmutable|null $modified `last_modified_time` of the invoice the payments were read for
     * @param \DateTimeImmutable|null $next when to read them again although nothing changed
     */
    public function read(object $document, ?\DateTimeImmutable $modified, \DateTimeImmutable $readAt, ?\DateTimeImmutable $next = null): void
    {
        DB::table(InvoiceDocuments::TABLE)->where('id', $document->id)->update(['payments_read_at' => AcceptedDifferences::compared($modified, $readAt),
            'payments_next_at' => $next?->format('Y-m-d H:i:s')]);
    }

    /** An invoice whose balance says enough. */
    public function looked(object $document, \DateTimeImmutable $at): void
    {
        $this->read($document, $document->zoho_last_modified_at === null ? null : new \DateTimeImmutable((string) $document->zoho_last_modified_at, new \DateTimeZone('UTC')), $at);
    }

    /** Leaves an invoice until then, or until Zoho changes it again. */
    public function postpone(object $document, \DateTimeImmutable $until): void
    {
        DB::table(InvoiceDocuments::TABLE)->where('id', $document->id)->update(['payments_read_at' => $document->zoho_last_modified_at, 'payments_next_at' => $until->format('Y-m-d H:i:s')]);
    }

    /** Reads the payments of an invoice in the next check. */
    public function again(string $connectionId, string $invoiceId): void
    {
        DB::table(InvoiceDocuments::TABLE)->where(['connection_id' => $connectionId, 'doc_type' => InvoiceDocuments::TYPE, 'zoho_id' => $invoiceId])->update(['payments_next_at' => $this->now()]);
    }

    /** What was entered in Zoho before this is not recorded by itself; null when that holds for nothing. */
    public function since(Connection $connection): ?\DateTimeImmutable
    {
        $since = DB::table(self::IMPORTS)->where('connection_id', $connection->id())->value('since');

        return $since === null ? null : new \DateTimeImmutable((string) $since, new \DateTimeZone('UTC'));
    }

    /** While payments are not taken over: what is entered now stays out when that is switched on again. */
    public function skip(Connection $connection): void
    {
        DB::table(self::IMPORTS)->updateOrInsert(['connection_id' => $connection->id()], ['since' => $this->now()]);
        DB::table(InvoiceDocuments::TABLE)->where(['connection_id' => $connection->id(), 'doc_type' => InvoiceDocuments::TYPE])->whereNotNull('zoho_last_modified_at')
            ->where(static fn (Builder $q) => $q->whereNull('payments_read_at')->orWhereColumn('payments_read_at', '<', 'zoho_last_modified_at'))
            ->update(['payments_read_at' => DB::raw('zoho_last_modified_at'), 'payments_next_at' => null]);
    }

    public static function organization(Connection $connection): string
    {
        return (string) ($connection->config()['organization_id'] ?? '');
    }

    /** @return array{environment: string, organization_id: string, payment_id: string, invoice_id: string} */
    private function key(Connection $connection, string $paymentId, string $invoiceId): array
    {
        return ['environment' => $connection->environment(), 'organization_id' => self::organization($connection), 'payment_id' => $paymentId, 'invoice_id' => $invoiceId];
    }

    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s');
    }
}
