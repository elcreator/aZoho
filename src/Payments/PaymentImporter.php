<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Payments;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Internal\InternalCapture;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\Payments\PaymentRecord;
use Elcreator\aFina\References\ExternalReference;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceException;
use Elcreator\aFina\Support\SiteDay;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Contacts\CustomerLinks;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\PolicyException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Exceptions\ValidationException;
use Elcreator\aZoho\Http\ZohoClientFactory;
use Elcreator\aZoho\Http\ZohoHttpClient;
use Elcreator\aZoho\Invoices\InvoiceBuilder;
use Elcreator\aZoho\Invoices\InvoiceDocuments;
use Elcreator\aZoho\Invoices\InvoiceExporter;
use Elcreator\aZoho\Operations\ZohoOperations;
use Elcreator\aZoho\Orders\OrderSource;
use Elcreator\aZoho\Review\Reviews;
use Elcreator\aZoho\Routing\ConnectionRouter;
use Elcreator\aZoho\Support\Decimal;
use Elcreator\aZoho\Support\Minor;
use Elcreator\aZoho\Support\Settings;
use Elcreator\aZoho\Sync\StatusPoller;
use Elcreator\aZoho\Vouchers\OrderVouchers;
use Elcreator\aZoho\Vouchers\VoucherUses;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;

/**
 * A payment somebody entered in Zoho on an exported invoice pays the order in the shop: it is recorded in aFina Finance as a capture of
 * the internal source `zoho`, in one transaction with its row of `azoho_payments`.
 *
 * - Only a payment Zoho names, and the part of it applied to the invoice, counts. A `paid` status, a credit note or a write-off is none.
 * - Zoho is read first and everything is decided after it, under the lock of the invoice. aZoho keeps what it sends before it sends it, so
 *   a payment of its own that was listed is known by then, or is waited for.
 * - What is not certain is held for a person ({@see Reviews::PAYMENT_DECISION}). A doubt can be answered with "a real payment"; with a
 *   block the payment cannot be recorded at all.
 * - Finance is never changed or reversed from here: a recorded payment that differs in Zoho later is a review.
 * - With an aFina that keeps money recorded in an accounting service ({@see ExternalMoney}), a payment is reported to that ledger
 *   instead of being captured here, and its later changes in Zoho go there too, the day included from aFina 0.1.86. A payment aZoho captured itself before stays as it
 *   is (its row has no `money_id`) and is never reported, so it is not counted twice.
 */
final class PaymentImporter
{
    /** The internal payment source, and the `provider` of its events. */
    public const SOURCE = ZohoConnections::PROVIDER;

    public const AUTO = 'auto';
    public const REVIEW = 'review';
    public const OFF = 'off';

    /** Invoices read in one run: 2 requests each, and 1 for each payment aZoho did not send. */
    public const READS = 10;

    /** More payments of one order than this are not added up. */
    public const RECORDS = 500;

    /** Starts the stored reason of a payment that cannot be recorded. */
    public const BLOCK = 'block:';

    /**
     * Holds for what Zoho shows of the payment or the order it is for, which a person in aFina's review must not
     * overrule. A list that came back short or shop payments not known yet are no such answer.
     */
    private const FIRM = ['customer', 'currency', 'date', 'order'];

    /** Changed invoices looked at in one run; most need no request. */
    private const LOOKS = 500;

    /** Entered so shortly after the update that another clock may have it before. */
    private const SINCE_SECONDS = 600;

    private const WAIT_SECONDS = 600;
    private const HELD_SECONDS = 86400;

    /** After an answer that tells nothing about the payments of an invoice. */
    private const RETRY_SECONDS = 21600;

    /**
     * @param \Closure(): ?InternalPayments $finance null when aFina Finance cannot record payments of Zoho
     * @param \Closure(OrderSnapshot): list<PaymentRecord> $financePayments the order's payments in Finance, at most {@see self::RECORDS}
     * @param array<string, mixed> $package `cms.settings.aZoho`
     */
    public function __construct(
        private readonly PaymentRows $rows,
        private readonly Reviews $reviews,
        private readonly InvoiceExporter $invoices,
        private readonly OrderSource $orders,
        private readonly ZohoClientFactory $clients,
        private readonly ExternalReferenceRepository $references,
        private readonly ZohoOperations $operations,
        private readonly \Closure $finance,
        private readonly \Closure $financePayments,
        private readonly array $package,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?ExternalMoney $money = null,
        private readonly ?CustomerLinks $links = null,
    ) {
    }

    /** Whether a payment that pays part of what the order owes counts by itself; otherwise aFina asks a person. */
    public function parts(Connection $connection): bool
    {
        return (bool) Settings::get($connection, $this->package, 'payments.import_parts', true);
    }

    /** aFina's ledger of money recorded in an accounting service, when this aFina has it. */
    private function ledger(): ?ExternalMoney
    {
        return $this->money !== null && $this->money->installed() ? $this->money : null;
    }

    public function mode(Connection $connection): string
    {
        // Not set: payments that aZoho does not send get into Zoho another way, and reading them back would ask about each one.
        $mode = Settings::get($connection, $this->package, 'payments.import')
            ?? ((bool) Settings::get($connection, $this->package, 'payments.export', true) ? self::AUTO : self::OFF);

        // A value aZoho does not know records nothing by itself.
        return $mode === false ? self::OFF : (in_array($mode, [self::AUTO, self::OFF], true) ? $mode : self::REVIEW);
    }

    /**
     * Reads the payments of the invoices Zoho changed.
     *
     * @param \Closure(): ?string $stop
     * @param array<string, mixed> $result of the status check
     * @return array<string, mixed>
     * @throws AZohoException when Zoho does not answer; what was recorded before stays, the rest is read in the next run
     */
    public function run(Connection $connection, \Closure $stop, array $result): array
    {
        if ($this->mode($connection) === self::OFF) {
            $this->rows->skip($connection);

            return $result;
        }

        if (($this->finance)() === null) {
            return $result;
        }

        $reads = 0;

        foreach ($this->rows->due($connection, self::LOOKS) as $document) {
            if ($this->explained($connection, $document)) {
                $this->rows->looked($document, $this->clients->clock()->now());

                continue;
            }

            if ($reads++ >= self::READS) {
                break;
            }

            if (($why = $stop()) !== null) {
                return ['stopped' => $result['stopped'] ?? $why] + $result;
            }

            $this->rows->trying($document);

            try {
                $captured = $this->invoice($connection, $document, $stop);
            } catch (AZohoException $e) {
                if (!$e instanceof ValidationException && !$e instanceof PolicyException && !in_array($e->errorCode, [TransientException::UNKNOWN, TransientException::INVALID_RESPONSE], true)) {
                    throw $e;
                }

                // Zoho refuses to answer for this one, or not as documented; the others and the rest of the check go on.
                $this->logger?->warning('aZoho: the payments of an invoice cannot be read', ['connection_id' => $connection->id(), 'invoice_id' => (string) $document->zoho_id, 'code' => $e->errorCode]);
                $this->rows->postpone($document, $this->clients->clock()->now()->modify('+' . self::RETRY_SECONDS . ' seconds'));

                continue;
            }

            if (is_string($captured)) {
                return ['stopped' => $result['stopped'] ?? $captured] + $result;
            }

            $result['payments'] += $captured;
        }

        return $result;
    }

    /**
     * Takes over what a person decided in aFina's ledger on a payment entered in Zoho, as the ledger holds it now. It tells
     * the ledger nothing and does not ask Zoho. Call it in a transaction.
     *
     * @param object $row of `azoho_payments`
     * @return array{status: string, order: ?array{0: string, 1: string}}|null the new status and the order the payment counts for; null when nothing changed
     */
    public function takeUp(Connection $connection, object $row): ?array
    {
        $held = $row->money_id === null ? null : $this->ledger()?->held($connection, (string) $row->payment_id, (string) $row->invoice_id);

        if ($held === null || $held['movement'] !== $row->money_id) {
            return null;
        }

        if ($row->status === PaymentRows::CAPTURED) {
            // Gone from the invoice and taken out of the shop's money. One the accountant settled otherwise keeps its order and
            // still counts; one still on the invoice stays as it is, as its next reading would ask about it once more.
            $out = $row->problem === 'removed' && ExternalMoney::tells() && in_array($held['state'], [ExternalMoney::REVERSED, ExternalMoney::DEALLOCATED], true) && $held['order'] === null && $held['payment'] === null;
            $values = $out ? ['status' => PaymentRows::GONE, 'problem' => null] : null;
        } else {
            $values = in_array($row->status, [PaymentRows::WAITING, PaymentRows::HELD, PaymentRows::EXTERNAL], true) ? array_diff_key(self::outcome($held), ['matched' => true]) : null;
            $values = $values === null || $values['status'] === PaymentRows::EXTERNAL ? null
                : $values + ['doubts' => null] + ($values['status'] === PaymentRows::CAPTURED ? ['ledger_kind' => $held['kind']] : []);
        }

        if ($values === null || !$this->rows->change($row, $values)) {
            return null;
        }

        $this->reviews->settled($connection, self::subject((string) $row->invoice_id, (string) $row->payment_id), match ($values['status']) {
            PaymentRows::CAPTURED => 'The payment is recorded.',
            PaymentRows::GONE => 'The payment was taken out of the order in aFina.',
            default => 'aFina does not count the payment.',
        });

        return ['status' => $values['status'], 'order' => $held['order']];
    }

    /** Whether all that was paid on the invoice is what aZoho sent, by what it knows already. */
    private function explained(Connection $connection, object $document): bool
    {
        $rows = $this->rows->ofInvoice($connection, (string) $document->zoho_id);

        if (array_filter($rows, static fn (object $row) => $row->origin !== PaymentRows::SHOP) !== []) {
            return false;
        }

        if (in_array($document->status, [InvoiceDocuments::DRAFT, InvoiceDocuments::VOID, InvoiceDocuments::DELETED], true)) {
            return true;
        }

        $linked = array_filter($rows, static fn (object $row) => $row->status === PaymentRows::LINKED);

        if ($document->balance === null || array_filter($linked, static fn (object $row) => $row->amount_minor === null) !== []) {
            return false;
        }

        return Minor::of(Decimal::sub((string) $document->total, (string) $document->balance), (string) $document->currency) === self::sum($linked);
    }

    /**
     * @param \Closure(): ?string $stop
     * @return int|string payments recorded, or why the run ends before all of them were read
     */
    private function invoice(Connection $connection, object $document, \Closure $stop): int|string
    {
        $client = $this->clients->forConnection($connection);
        $id = (string) $document->zoho_id;
        $readAt = $this->clients->clock()->now();
        $listed = $this->listed($client, $id);
        $invoice = $this->invoices->raw($connection, $id);

        if ($listed === null && $invoice !== null) {
            throw new ValidationException(ValidationException::ZOHO, "Zoho has the invoice {$id}, but no list of its payments.");
        }

        if ($invoice !== null && (string) ($invoice['invoice_id'] ?? '') !== $id) {
            throw new TransientException(TransientException::INVALID_RESPONSE, 'Zoho answered without the invoice.');
        }

        $listed = $invoice === null ? ['payments' => [], 'complete' => true] : $listed;
        $bound = $this->bound($connection, array_keys($listed['payments']));
        $known = $this->rows->ofInvoice($connection, $id);

        foreach (array_map('strval', array_keys($listed['payments'])) as $paymentId) {
            if (isset($bound[$paymentId]) || in_array($known[$paymentId]->status ?? null, [PaymentRows::LINKED, PaymentRows::DISMISSED, PaymentRows::HISTORY], true)) {
                continue;
            }

            if (($why = $stop()) !== null) {
                return $why;
            }

            $detail = $this->detail($client, $paymentId);

            if ($detail === null) {
                // Deleted since the list was read.
                unset($listed['payments'][$paymentId]);

                continue;
            }

            $listed['payments'][$paymentId]['detail'] = $detail;
        }

        $gone = [];

        // A payment the ledger has that is no longer on the invoice: deleted, or taken off it. Only a full list tells.
        foreach ($listed['complete'] && $this->ledger() !== null ? $known : [] as $paymentId => $row) {
            if ($row->origin !== PaymentRows::ZOHO || $row->money_id === null || !in_array($row->status, [PaymentRows::CAPTURED, PaymentRows::EXTERNAL], true)
                || $row->problem === 'removed' || isset($listed['payments'][$paymentId])) {
                continue;
            }

            if (($why = $stop()) !== null) {
                return $why;
            }

            $detail = $this->detail($client, (string) $paymentId);
            $applied = array_filter($detail['invoices'] ?? [], static fn (array $a) => (string) ($a['invoice_id'] ?? '') === $id);

            if ($detail === null || $applied === []) {
                $gone[(string) $paymentId] = $detail === null ? ExternalMoney::REVERSED : ExternalMoney::DEALLOCATED;
            }
        }

        $order = $invoice === null ? null : $this->order($connection, $document, $invoice);

        return DB::connection()->transaction(fn (): int => $this->settle($connection, $document, $invoice, $listed, $order, $readAt, $gone));
    }

    /**
     * The payments of the invoice by id, each with what the list tells.
     *
     * @return array{payments: array<array-key, array{row: array<string, mixed>, applications: list<string>, detail: ?array<string, mixed>}>, complete: bool}|null null when Zoho has no such invoice
     */
    private function listed(ZohoHttpClient $client, string $invoiceId): ?array
    {
        try {
            $response = $client->get('/invoices/' . rawurlencode($invoiceId) . '/payments');
        } catch (AZohoException $e) {
            return ($e->context['http_status'] ?? null) === 404 ? null : throw $e;
        }

        $rows = $response->json('payments');

        if (!is_array($rows)) {
            throw new TransientException(TransientException::INVALID_RESPONSE, 'Zoho answered the payments of an invoice without a list.');
        }

        $payments = [];
        $complete = !(bool) $response->json('page_context.has_more_page', false);

        foreach ($rows as $row) {
            $id = is_array($row) && is_scalar($row['payment_id'] ?? null) ? trim((string) $row['payment_id']) : '';

            if ($id === '' || strlen($id) > 64) {
                $complete = false;

                continue;
            }

            $payments[$id] ??= ['row' => $row, 'applications' => [], 'detail' => null];

            if (is_scalar($row['invoice_payment_id'] ?? null)) {
                $payments[$id]['applications'][] = (string) $row['invoice_payment_id'];
            }
        }

        return ['payments' => $payments, 'complete' => $complete];
    }

    /** @return array<string, mixed>|null null when Zoho has it no more */
    private function detail(ZohoHttpClient $client, string $paymentId): ?array
    {
        try {
            $payment = $client->get('/customerpayments/' . rawurlencode($paymentId))->json('payment');
        } catch (AZohoException $e) {
            return ($e->context['http_status'] ?? null) === 404 ? null : throw $e;
        }

        // Without a valid list of the invoices it applies to, the payment would read as taken off every invoice.
        return is_array($payment) && (string) ($payment['payment_id'] ?? '') === $paymentId && is_array($payment['invoices'] ?? null)
            && array_filter($payment['invoices'], static fn ($a) => !is_array($a) || !is_scalar($a['invoice_id'] ?? null) || trim((string) $a['invoice_id']) === '') === [] ? $payment
            : throw new TransientException(TransientException::INVALID_RESPONSE, 'Zoho answered without the payment or the invoices it applies to.');
    }

    /**
     * The order of the invoice, or why its payments cannot be recorded for it.
     *
     * @param array<string, mixed> $invoice
     * @return array{order: ?OrderSnapshot, block: ?string}
     */
    private function order(Connection $connection, object $document, array $invoice): array
    {
        try {
            $order = $this->orders->get((string) $document->local_id);
        } catch (NotFoundException) {
            return ['order' => null, 'block' => 'order'];
        }

        if ($order->deleted || $order->status === 0 || ConnectionRouter::orderType($order) !== $document->local_type || $order->environment !== $connection->environment()) {
            return ['order' => null, 'block' => 'order'];
        }

        try {
            $this->invoices->assertCustomer($order, $connection, ['zoho_id' => (string) ($invoice['invoice_id'] ?? ''), 'number' => (string) ($invoice['invoice_number'] ?? ''),
                'status' => (string) ($invoice['status'] ?? ''), 'customer_id' => (string) ($invoice['customer_id'] ?? '')]);
        } catch (PolicyException $e) {
            $this->links?->ask($connection, $e);

            return ['order' => $order, 'block' => 'customer'];
        }

        $this->links?->agree($connection, [$order->localId]);

        return ['order' => $order, 'block' => null];
    }

    /**
     * Decides on every listed payment, inside the transaction of the caller.
     *
     * @param array<string, mixed>|null $invoice null when it was deleted in Zoho
     * @param array{payments: array<array-key, array<string, mixed>>, complete: bool} $listed
     * @param array{order: ?OrderSnapshot, block: ?string}|null $order
     * @param array<string, string> $gone how payments of the ledger left the invoice, by id
     * @return int payments recorded
     */
    private function settle(Connection $connection, object $document, ?array $invoice, array $listed, ?array $order, \DateTimeImmutable $readAt, array $gone = []): int
    {
        DB::table(InvoiceDocuments::TABLE)->where('id', $document->id)->lockForUpdate()->value('id');
        $id = (string) $document->zoho_id;

        foreach ($this->bound($connection, array_keys($listed['payments'])) as $paymentId => $reference) {
            $this->rows->linked($connection, $reference);
            $this->reviews->settled($connection, self::subject($id, (string) $paymentId), 'aZoho sent this payment itself.');
        }

        // Counted here or for another invoice, but taken out by a person in aFina: the event was lost.
        $counted = array_filter($this->rows->ofInvoice($connection, $id), static fn (object $row) => $row->status === PaymentRows::CAPTURED);
        $wake = [];

        foreach ([...array_values($counted), ...$this->rows->countedElsewhere($connection, array_keys($listed['payments']), $id)] as $row) {
            if ($this->takeUp($connection, $row) !== null) {
                $wake[] = [substr((string) $row->local_type, 0, -strlen('.order')), (string) $row->local_id];
            }
        }

        $rows = $this->rows->ofInvoice($connection, $id);
        $payments = [];

        foreach ($listed['payments'] as $paymentId => $payment) {
            $row = $rows[$paymentId] ?? null;

            if (is_array($payment['detail']) && ($row === null || ($row->origin === PaymentRows::ZOHO && !in_array($row->status, [PaymentRows::DISMISSED, PaymentRows::HISTORY], true)))) {
                $payments[$paymentId] = ['id' => (string) $paymentId, 'invoice_id' => $id] + self::read($id, (array) $invoice, $payment);
            }
        }

        uasort($payments, static fn (array $a, array $b) => [$a['paid_on'], strlen($a['id']), $a['id']] <=> [$b['paid_on'], strlen($b['id']), $b['id']]);
        $state = $payments === [] ? [] : $this->state($connection, (array) $invoice, $listed, $rows, $payments, $order);
        $recorded = 0;
        $wait = [];

        foreach ($payments as $payment) {
            $row = $rows[$payment['id']] ?? null;

            if ($row?->status === PaymentRows::CAPTURED) {
                $this->reported($connection, $document, $row, $payment, $state) || $this->compare($connection, $document, $row, $payment);

                continue;
            }

            $outcome = $this->decide($connection, $document, $row, $payment, $state);
            $recorded += (int) ($outcome === PaymentRows::CAPTURED);

            if (isset([PaymentRows::WAITING => 1, PaymentRows::HELD => 1, PaymentRows::EXTERNAL => 1][$outcome])) {
                $wait[] = $outcome === PaymentRows::WAITING ? self::WAIT_SECONDS : self::HELD_SECONDS;
            }
        }

        foreach ($listed['complete'] ? $rows : [] as $paymentId => $row) {
            if ($row->origin === PaymentRows::ZOHO && !isset($listed['payments'][$paymentId])) {
                // One that still names the invoice is read again soon.
                $this->missing($connection, $document, $row, $gone[(string) $paymentId] ?? null) || $wait[] = self::WAIT_SECONDS;
            }
        }

        $modified = ($invoice === null ? null : StatusPoller::seen($invoice)['modified'])
            ?? ($document->zoho_last_modified_at === null ? null : new \DateTimeImmutable((string) $document->zoho_last_modified_at, new \DateTimeZone('UTC')));
        $this->rows->read($document, $modified, $readAt, $wait === [] ? null : $this->clients->clock()->now()->modify('+' . min($wait) . ' seconds'));

        if ($recorded > 0) {
            $wake[] = [$order['order']->source, $order['order']->localId];
        }

        foreach (array_unique($wake, SORT_REGULAR) as [$source, $local]) {
            // After the events are published, as this takes the lock of the signals. A cancellation or refund that waits looks again.
            Parking::wakeKey(DB::connection(), Subject::of(['source' => $source, 'entity_type' => 'order', 'entity_id' => $local])->key(), Carbon::now());
        }

        return $recorded;
    }

    /**
     * What Zoho tells of a payment for this invoice. An amount it does not tell exactly is null, never zero.
     *
     * @param array<string, mixed> $invoice
     * @param array<string, mixed> $payment
     * @return array<string, mixed>
     */
    private static function read(string $invoiceId, array $invoice, array $payment): array
    {
        $detail = $payment['detail'];
        $row = $payment['row'];
        $currency = is_string($detail['currency_code'] ?? null) ? strtoupper(trim($detail['currency_code'])) : '';
        $total = Minor::of($detail['amount'] ?? null, $currency);
        $here = 0;
        $all = 0;
        $withheld = false;

        foreach (is_array($detail['invoices'] ?? null) ? $detail['invoices'] : [] as $application) {
            $amount = is_array($application) ? Minor::of($application['amount_applied'] ?? null, $currency) : null;

            if ($amount === null || $amount < 0) {
                $here = $all = null;

                break;
            }

            $all += $amount;

            if ((string) ($application['invoice_id'] ?? '') === $invoiceId) {
                $here += $amount;
                $withheld = $withheld || Minor::of($application['tax_amount_withheld'] ?? 0, $currency) !== 0;
            }
        }

        $refunded = Minor::of($detail['amount_refunded'] ?? 0, $currency);
        $description = $detail['description'] ?? $row['description'] ?? null;
        $number = $detail['payment_number'] ?? $row['payment_number'] ?? null;
        $date = is_string($detail['date'] ?? null) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $detail['date'], $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $detail['date'] : null;

        return [
            'currency' => $currency,
            // Nothing applied here, or more applied than was paid, contradicts the list.
            'amount' => $here === null || $here <= 0 || $total === null || $refunded === null || $all > $total ? null : $here,
            'total' => $total,
            // Neither on an invoice nor given back.
            'excess' => $all === null || $total === null ? 0 : max(0, $total - $all - (int) $refunded),
            'refunded' => $refunded !== 0,
            'withheld' => $withheld,
            'paid_on' => $date,
            'mode' => is_scalar($detail['payment_mode'] ?? null) ? mb_substr(trim((string) $detail['payment_mode']), 0, 64) : '',
            'status' => is_string($detail['status'] ?? null) ? strtolower(trim($detail['status'])) : '',
            'created' => StatusPoller::time($detail['created_time'] ?? null),
            'description' => is_scalar($description) ? trim((string) $description) : null,
            'customer' => (string) ($detail['customer_id'] ?? '') !== '' && (string) $detail['customer_id'] === (string) ($invoice['customer_id'] ?? ''),
            'number' => is_scalar($number) ? mb_substr((string) $number, 0, 64) : null,
            'applications' => $payment['applications'] === [] ? null : substr(implode(',', array_unique($payment['applications'])), 0, 191),
            'reference' => is_scalar($detail['reference_number'] ?? null) ? trim((string) $detail['reference_number']) : null,
        ];
    }

    /**
     * What the payments of the invoice are weighed against: what Finance has for the order and what aZoho sent for it.
     *
     * @param array<string, mixed> $invoice
     * @param array{payments: array<array-key, array<string, mixed>>, complete: bool} $listed
     * @param array<array-key, object> $rows
     * @param array<array-key, array<string, mixed>> $payments
     * @param array{order: ?OrderSnapshot, block: ?string}|null $context
     * @return array<string, mixed>
     */
    private function state(Connection $connection, array $invoice, array $listed, array $rows, array $payments, ?array $context): array
    {
        $order = $context['order'] ?? null;
        $currency = strtoupper((string) ($invoice['currency_code'] ?? ''));
        $shops = array_filter($rows, static fn (object $row) => $row->origin === PaymentRows::SHOP);
        $own = self::sum(array_filter($shops, static fn (object $row) => $row->status === PaymentRows::LINKED && isset($listed['payments'][$row->payment_id])));
        $foreign = array_sum(array_map(static fn (array $payment) => (int) $payment['amount'], $payments));
        $made = Minor::of($invoice['payment_made'] ?? null, $currency);
        $state = [
            'order' => $order,
            'block' => $context['block'] ?? ($order === null ? 'order' : null),
            'currency' => $currency,
            'complete' => $listed['complete'],
            'unsettled' => $this->unsettled($connection, $shops),
            // Of what aZoho sent for this invoice, so that a copy of it is recognised.
            'marks' => array_values(array_map(static fn (object $row) => PaymentExporter::mark((string) $row->fact_id), $shops)),
            'own' => $own,
            'sum' => $made !== null && $own + $foreign <= $made,
            'invoice_total' => Minor::of($invoice['total'] ?? null, $currency),
            // What promotional gift cards took off the invoice; Finance counts them as money of the order.
            'discount' => 0,
            'shop' => null, 'kept' => null, 'imported' => null, 'counted' => [],
        ];

        if ($order === null || count($records = ($this->financePayments)($order)) >= self::RECORDS) {
            return $state;
        }

        $vouchers = OrderVouchers::applied($this->invoices->reference($order, $connection)?->metadata);
        $discounts = $vouchers->discounts();
        $shop = $kept = $imported = 0;
        $counted = [];

        foreach ($records as $record) {
            if ($record->capturedMinor <= 0 || in_array($record->id, $discounts, true)) {
                continue;
            }

            if (strcasecmp($record->currency, $order->currency) !== 0) {
                return $state;
            }

            $net = max(0, $record->capturedMinor - $record->refundedMinor);

            if ($record->provider === self::SOURCE) {
                $imported += $net;
                $counted[] = $record->id;
            } else {
                $shop += $record->capturedMinor;
                $kept += $net;
            }
        }

        return ['discount' => $vouchers->used(VoucherUses::PROMOTIONAL), 'shop' => $shop, 'kept' => $kept, 'imported' => $imported, 'counted' => $counted] + $state;
    }

    /**
     * Whether a payment aZoho sent to the invoice may be in Zoho without aZoho knowing which one it is.
     *
     * @param array<array-key, object> $shops
     */
    private function unsettled(Connection $connection, array $shops): bool
    {
        $sending = array_filter($shops, static fn (object $row) => $row->status === PaymentRows::SENDING);

        return $sending !== [] && $this->operations->unsettled(array_values(array_map(static fn (object $row) => PaymentExporter::operation($connection, (string) $row->fact_id), $sending)));
    }

    /**
     * @param array<string, mixed> $payment
     * @param array<string, mixed> $state `imported` grows with every payment recorded
     * @return string the status the payment has now
     */
    private function decide(Connection $connection, object $document, ?object $row, array $payment, array &$state): string
    {
        $values = [
            'amount_minor' => $payment['amount'], 'payment_minor' => $payment['total'], 'currency' => strlen($payment['currency']) === 3 ? $payment['currency'] : null,
            'paid_on' => $payment['paid_on'], 'payment_mode' => $payment['mode'] === '' ? null : $payment['mode'], 'payment_number' => $payment['number'],
            'application_id' => $payment['applications'], 'method_code' => $this->method($connection, $payment['mode']),
        ];
        $since = $this->rows->since($connection);
        $save = fn (array $more = []): object => $this->rows->save($connection, $document, $payment['id'], $more + $values);

        if ($row === null && $since !== null && $payment['created'] !== null && $payment['created'] < $since) {
            return $save(['status' => PaymentRows::HISTORY])->status;
        }

        $row ??= $save(['status' => PaymentRows::WAITING]);

        // aFina's review decides on a payment the ledger has; aZoho only tells it what Zoho shows now.
        if ($row->money_id !== null && $this->ledger() !== null) {
            $block = $this->block($connection, $payment, $state);

            // Whatever the row holds, the invoice is read again soon, once the day Zoho shows can be reported.
            if ($block === null && $this->early($connection, $payment)) {
                // Until then the question the ledger holds shows the day before the change: closed, so that nobody counts the payment with it.
                if ($this->ledger()->standing($connection, $payment['id'], (string) $document->zoho_id) === ExternalMoney::WAITS) {
                    $this->ledger()->withdraw($connection, $payment['id'], (string) $document->zoho_id, ExternalMoney::DEALLOCATED, 'zoho:date');
                    $save(['status' => PaymentRows::GONE]);
                }

                return PaymentRows::WAITING;
            }

            $captured = $block === null ? $this->capture($connection, $document, $payment, (string) $values['method_code'], $state, $row) : null;

            if (is_array($captured)) {
                return $this->captured($connection, $document, $save, $captured, $payment, $state);
            }

            $standing = $this->ledger()->standing($connection, $payment['id'], (string) $document->zoho_id);
            // Counted, or with an aFina that cannot tell, or behind a hold that is no answer of Zoho: as before 0.1.84.
            $before = $standing === null || $standing === ExternalMoney::COUNTED || !in_array($block, self::FIRM, true);

            // What Zoho shows no longer passes the checks: the review the ledger holds is closed, so that nobody approves it. It opens again when the payment passes them.
            if ($before && $row->status === PaymentRows::EXTERNAL && $state['order'] !== null && in_array($flaw = $this->flaw($connection, $payment, $state), ['customer', 'currency', 'date'], true)) {
                $this->ledger()->withdraw($connection, $payment['id'], (string) $document->zoho_id, ExternalMoney::DEALLOCATED, 'zoho:' . $flaw);

                return $save(['status' => PaymentRows::GONE])->status;
            }

            // Otherwise aZoho's own hold below closes the ledger's review first.
            if ($before) {
                return $row->status;
            }
        }

        // While it is not known what became of a payment aZoho sends, this one may be it. After a day a person is asked.
        if ($state['unsettled'] && $row->status === PaymentRows::WAITING
            && (string) $row->created_at > $this->clients->clock()->now()->modify('-' . self::HELD_SECONDS . ' seconds')->format('Y-m-d H:i:s')) {
            return $save()->status;
        }

        $block = $this->block($connection, $payment, $state);
        $doubts = $block === null ? $this->doubts($connection, $document, $payment, $values['method_code'], $since, $state) : [];
        $as = 'as:' . $payment['amount'] . ':' . $payment['paid_on'];
        $accepted = (array) json_decode((string) $row->accepted, true);
        $note = null;

        // An answer holds for the payment and the doubts the person saw.
        if ($block === null && array_diff($doubts, ($accepted[0] ?? null) === $as ? $accepted : []) === []) {
            // Read again soon, once the day Zoho shows can be reported.
            if ($this->early($connection, $payment)) {
                return $save(['status' => PaymentRows::WAITING])->status;
            }

            $captured = $this->capture($connection, $document, $payment, (string) $values['method_code'], $state);

            if (is_array($captured)) {
                return $this->captured($connection, $document, $save, $captured, $payment, $state);
            }

            [$block, $note] = ['finance', $captured];
        }

        $this->release($connection, $document, $payment, $block);
        $save(['status' => PaymentRows::HELD, 'doubts' => json_encode($block !== null ? [self::BLOCK . $block] : [$as, ...$doubts])]);
        $this->reviews->raise($connection, Reviews::PAYMENT_DECISION, self::subject((string) $document->zoho_id, $payment['id']), self::details($document, $payment) + [
            'shop_has' => $state['kept'] === null ? null : Minor::text($state['kept'] + $state['imported'], $state['currency']),
            'note' => $note,
            'recordable' => $block === null,
            'why' => $block !== null ? [$block] : $doubts,
        ]);

        return PaymentRows::HELD;
    }

    /**
     * Keeps what Finance or the ledger made of the payment.
     *
     * @param \Closure(array<string, mixed>): object $save
     * @param array<string, mixed> $captured
     * @param array<string, mixed> $payment
     * @param array<string, mixed> $state
     */
    private function captured(Connection $connection, object $document, \Closure $save, array $captured, array $payment, array &$state): string
    {
        $status = $captured['status'];
        $save(array_diff_key($captured, ['matched' => true]) + ['doubts' => null]);
        $this->reviews->settled($connection, self::subject((string) $document->zoho_id, $payment['id']), match ($status) {
            PaymentRows::CAPTURED => 'The payment is recorded.',
            PaymentRows::EXTERNAL => 'aFina asks a person what the payment counts for.',
            default => 'aFina does not count the payment.',
        });
        // A payment the shop recorded, or one Finance has counted already (adopted by a person), is in the sums.
        $id = $captured['finance_payment_id'] ?? null;

        if ($status === PaymentRows::CAPTURED && !($captured['matched'] ?? false) && !in_array($id, $state['counted'], true)) {
            $state['imported'] += $payment['amount'];
            $state['counted'][] = $id;
        }

        return $status;
    }

    /**
     * Before aZoho holds a payment back for what Zoho shows: a review of aFina's ledger that waits for it is closed as
     * the payment taken off the invoice, so nobody adopts it there. It opens again when the payment passes the checks.
     *
     * @param array<string, mixed> $payment
     */
    private function release(Connection $connection, object $document, array $payment, ?string $block): void
    {
        $invoiceId = (string) $document->zoho_id;

        if (in_array($block, self::FIRM, true) && ($ledger = $this->ledger()) !== null && $ledger->standing($connection, $payment['id'], $invoiceId) === ExternalMoney::WAITS) {
            $ledger->withdraw($connection, $payment['id'], $invoiceId, ExternalMoney::DEALLOCATED, 'zoho:' . $block);
        }
    }

    /**
     * Why the payment cannot be recorded, whatever a person says.
     *
     * @param array<string, mixed> $payment
     * @param array<string, mixed> $state
     */
    private function block(Connection $connection, array $payment, array $state): ?string
    {
        return match (true) {
            !$state['complete'] => 'list',
            $state['block'] !== null => $state['block'],
            default => $this->flaw($connection, $payment, $state) ?? ($state['shop'] === null || $state['invoice_total'] === null ? 'shop_payments' : null),
        };
    }

    /**
     * What is wrong with the payment itself, whatever the rest of the invoice is.
     *
     * @param array<string, mixed> $payment
     * @param array<string, mixed> $state
     */
    private function flaw(Connection $connection, array $payment, array $state): ?string
    {
        return match (true) {
            !$payment['customer'] => 'customer',
            $payment['currency'] === '' || $payment['currency'] !== $state['currency'] || $payment['currency'] !== strtoupper($state['order']->currency) => 'currency',
            $payment['amount'] === null => 'amount',
            $payment['paid_on'] === null || $payment['paid_on'] > $this->today($connection) => 'date',
            default => null,
        };
    }

    /**
     * The latest day a payment may have without being an error. In Zoho that is the organization's; a day that has begun on
     * the website counts too where aFina keeps the website's days. One that has begun in the organization only is no error
     * either: {@see self::early()} waits for it.
     */
    private function today(Connection $connection): string
    {
        $now = $this->clients->clock()->now();
        $day = $now->setTimezone(InvoiceBuilder::zone($connection))->format('Y-m-d');

        return $this->ledger()?->takesDay() ? max($day, SiteDay::of($now)) : $day;
    }

    /**
     * What a person has to look at before the payment is recorded. A number in it asks again when it changes.
     *
     * @param array<string, mixed> $payment
     * @param array<string, mixed> $state
     * @return list<string>
     */
    private function doubts(Connection $connection, object $document, array $payment, ?string $method, ?\DateTimeImmutable $since, array $state): array
    {
        $order = $state['order'];
        $missing = $state['shop'] - $state['own'];
        $before = max($state['kept'], $state['own']) + $state['imported'];
        $marked = $payment['description'] !== null && PaymentExporter::marked($payment['description']);
        $copy = $marked && array_filter($state['marks'], static fn (string $mark) => str_ends_with($payment['description'], $mark)) !== [];
        $elsewhere = $this->rows->recordedElsewhere($connection, $payment['id'], (string) $document->zoho_id);

        return array_keys(array_filter([
            'review' => $this->mode($connection) !== self::AUTO,
            // `created_time` is not documented for a payment, and its day may lie before the day it was entered.
            'before_update' => $since !== null && ($payment['created'] !== null ? $payment['created'] < $since->modify('+' . self::SINCE_SECONDS . ' seconds')
                : $payment['paid_on'] <= $since->setTimezone(InvoiceBuilder::zone($connection))->format('Y-m-d')),
            'copy' => $copy,
            'origin' => $payment['description'] === null || ($marked && !$copy),
            'export' => $state['unsettled'],
            'cancelled' => !InvoiceExporter::exportable($order),
            'method' => $method === null,
            'status' => $payment['status'] !== 'success',
            'excess:' . $payment['excess'] => $payment['excess'] > 0,
            'refunded' => $payment['refunded'],
            'withheld' => $payment['withheld'],
            'sum' => !$state['sum'],
            'moved:' . $elsewhere => $elsewhere > 0 && $elsewhere + $payment['amount'] > $payment['total'],
            // aFina's ledger asks about more than the order owes itself.
            'paid:' . $before => $this->ledger() === null && $before + $payment['amount'] > max($order->total->amount_minor - $state['discount'], $state['invoice_total']),
            // The shop has money Zoho does not show: perhaps this payment is that money, entered by hand.
            'shop:' . $missing => $missing > 0,
        ]));
    }

    /** The method code of the shop for a payment mode of Zoho; null for one the settings do not name. */
    private function method(Connection $connection, string $mode): ?string
    {
        $key = static fn (string $name): string => (string) preg_replace('/[^a-z0-9]/', '', strtolower($name));
        $methods = Settings::get($connection, $this->package, 'payments.import_methods', []);

        foreach (is_array($methods) ? $methods : [] as $name => $code) {
            if ($mode !== '' && $key((string) $name) === $key($mode) && is_string($code) && $code !== '' && strlen($code) <= 64) {
                return $code;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payment
     * @param array<string, mixed> $state
     * @param object|null $row the row of a payment the ledger knows already, as it was before this reading
     * @return array<string, mixed>|string the values of the row, or why Finance refused
     */
    private function capture(Connection $connection, object $document, array $payment, string $method, array $state, ?object $row = null): array|string
    {
        $order = $state['order'];
        $total = min($order->total->amount_minor, $state['invoice_total']);
        $kind = max($state['kept'], $state['own']) + $state['imported'] + $payment['amount'] >= $total ? 'final' : 'deposit';
        // Zoho keeps the day only. Finance refuses a time ahead.
        $noon = self::noon($connection, $payment['paid_on']);
        $now = self::now();
        $ledger = $this->ledger();
        $daily = $ledger !== null && $ledger->takesDay();
        // aFina before 0.1.87 compares the day of the time a movement is reported with, so for its ledger that is always the day of the local noon, however
        // early it is read. A time ahead on a later day only reaches a payment already counted: {@see self::early()} holds others back.
        $occurred = Timestamp::format($ledger === null || $noon->format('Y-m-d') === $now->format('Y-m-d') ? min($noon, $now) : $noon);
        // A counted payment's day is told only once Zoho showed another one than recorded: an earlier version could date it a
        // UTC day before, which naming the unchanged day now would report as a change.
        $counted = $ledger !== null && $row !== null && $ledger->standing($connection, $payment['id'], $payment['invoice_id']) === ExternalMoney::COUNTED;
        $changed = $counted && (!empty($row->day_changed) || substr((string) $row->paid_on, 0, 10) !== $payment['paid_on']);

        if ($counted && !$changed) {
            $occurred = null;
        }

        // The day as Zoho shows it: aFina finds the time for Finance itself, by the website's time zone.
        $day = $daily && $occurred !== null ? $payment['paid_on'] : null;

        try {
            if ($ledger !== null) {
                // A savepoint, as below.
                $result = DB::connection()->transaction(fn () => $ledger->observe($connection, $order, $document, $payment['id'], new Money($payment['amount'], $payment['currency']),
                    $daily ? null : $occurred, $method, $kind, $payment['reference'] ?? null, $this->parts($connection), $day));

                // Kept only where the ledger took the day, so one told before it could is not repeated to it later.
                $told = $changed && property_exists($row, 'day_changed') && $ledger->asksDay() ? ['day_changed' => true] : [];

                return self::outcome($result) + ['ledger_kind' => $kind] + $told;
            }

            $capture = new InternalCapture(self::SOURCE, self::reference($connection, $payment['id'], $payment['invoice_id']), new Money($payment['amount'], $payment['currency']),
                $connection->environment(), $kind, $order->source, $order->localId, $method, 'order', $occurred);
            $finance = ($this->finance)() ?? throw new FinanceException('Finance does not take payments of Zoho.');
            // A savepoint: what Finance refuses leaves the other payments alone.
            $result = DB::connection()->transaction(static fn () => $finance->capture($capture));
        } catch (FinanceException|ReferenceException $e) {
            return mb_substr($e->getMessage(), 0, 200);
        }

        return ['status' => PaymentRows::CAPTURED, 'finance_payment_id' => $result->paymentId, 'ledger_kind' => $kind];
    }

    /**
     * Whether it is too early to tell aFina's ledger of a payment it has not counted, as Finance refuses a time ahead: its day
     * has not begun on the website, or with an aFina before 0.1.87, in UTC.
     *
     * @param array<string, mixed> $payment
     */
    private function early(Connection $connection, array $payment): bool
    {
        if (($ledger = $this->ledger()) === null || $payment['paid_on'] === null) {
            return false;
        }

        return $ledger->takesDay() ? !SiteDay::hasBegun($payment['paid_on'])
            : self::noon($connection, $payment['paid_on'])->format('Y-m-d') > self::now()->format('Y-m-d');
    }

    /** Noon of the day in the organization's time zone, but not before that day begins in UTC: more than 12 hours ahead noon is still the day before. */
    private static function noon(Connection $connection, string $day): \DateTimeImmutable
    {
        $utc = new \DateTimeZone('UTC');
        $noon = (new \DateTimeImmutable($day . ' 12:00:00', InvoiceBuilder::zone($connection)))->setTimezone($utc);

        return max($noon, new \DateTimeImmutable($day . ' 00:00:00', $utc));
    }

    private static function now(): \DateTimeImmutable
    {
        return Carbon::now()->toDateTimeImmutable()->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * The row's status for what the ledger made of a payment.
     *
     * @param array{status: string, state: string, movement: string, payment: ?string, code: ?string} $result
     * @return array<string, mixed>
     */
    private static function outcome(array $result): array
    {
        $values = ['money_id' => $result['movement'] === '' ? null : $result['movement']];

        return match (true) {
            $result['state'] === ExternalMoney::ADOPTED && $result['payment'] !== null => $values + ['status' => PaymentRows::CAPTURED, 'finance_payment_id' => $result['payment'],
                'matched' => $result['status'] === ExternalMoney::MATCHED, 'problem' => null],
            in_array($result['state'], [ExternalMoney::DECLINED, ExternalMoney::OWN_EXPORT], true) => $values + ['status' => PaymentRows::DISMISSED],
            default => $values + ['status' => PaymentRows::EXTERNAL],
        };
    }

    /**
     * Tells the ledger what Zoho shows now of a payment it has adopted: another amount is its change, the same one nothing.
     * With aFina 0.1.84 or later, another customer than the invoice's is the payment taken off the invoice, which the
     * ledger asks the accountant about. Another day is asked about by the ledger too where it does that
     * ({@see ExternalMoney::asksDay()}, aFina 0.1.86), and by aZoho itself before. Finance keeps the payment as it was
     * recorded either way.
     *
     * @param array<string, mixed> $payment
     * @param array<string, mixed> $state
     * @return bool false for a payment aZoho recorded itself, or one the ledger cannot be told of now
     */
    private function reported(Connection $connection, object $document, object $row, array $payment, array $state): bool
    {
        if ($row->money_id === null || ($ledger = $this->ledger()) === null || $payment['amount'] === null || $payment['currency'] !== (string) $row->currency
            || $payment['paid_on'] === null || $state['order'] === null) {
            return false;
        }

        $current = ExternalMoney::current();

        if ($current && !$payment['customer']) {
            $ledger->withdraw($connection, $payment['id'], (string) $document->zoho_id, ExternalMoney::DEALLOCATED, 'zoho:customer');

            return true;
        }

        $result = $this->capture($connection, $document, $payment, (string) $row->method_code, $state, $row);

        if (!is_array($result)) {
            return false;
        }

        if (isset($result['day_changed']) && !$row->day_changed) {
            $this->rows->update($row, ['day_changed' => true]);
        }

        $asked = $ledger->asksDay();
        $day = $asked || $payment['paid_on'] === substr((string) $row->paid_on, 0, 10) ? null : 'day:' . $payment['paid_on'];

        // Asked by aZoho before aFina did it: closed now that the ledger has been told the day.
        if ($asked && str_starts_with((string) $row->problem, 'day:')) {
            $this->rows->update($row, ['problem' => null]);
            $this->reviews->settled($connection, self::subject((string) $document->zoho_id, (string) $row->payment_id), 'aFina watches the day of this payment now.');
        } elseif ($current && ($day !== null || $row->problem !== null)) {
            $this->problem($connection, $document, $row, $day, $day === null ? [] : ['now' => Minor::text($payment['amount'], $payment['currency']), 'paid_on_now' => $payment['paid_on']]);
        } elseif ($row->problem !== null) {
            $this->rows->update($row, ['problem' => null]);
        }

        return true;
    }

    /** A letter before each id: aFina takes bare digits of this length for a card number when their check digit fits. */
    public static function reference(Connection $connection, string $paymentId, string $invoiceId): string
    {
        return self::SOURCE . ':' . $connection->environment() . ':o' . PaymentRows::organization($connection) . ':p' . $paymentId . ':i' . $invoiceId;
    }

    /**
     * A recorded payment against what Zoho has now. Each other state is asked about once.
     *
     * @param array<string, mixed> $payment
     */
    private function compare(Connection $connection, object $document, object $row, array $payment): void
    {
        $same = $payment['amount'] === (int) $row->amount_minor && $payment['currency'] === $row->currency && $payment['paid_on'] === substr((string) $row->paid_on, 0, 10);
        $this->problem($connection, $document, $row, $same ? null : 'changed:' . ($payment['amount'] ?? '?') . ':' . ($payment['paid_on'] ?? '?'), $same ? [] : [
            'now' => Minor::text($payment['amount'], $payment['currency'] === '' ? null : $payment['currency']), 'paid_on_now' => $payment['paid_on']]);
    }

    /** @return bool false when the ledger has the payment and it is not known yet how it left the invoice */
    private function missing(Connection $connection, object $document, object $row, ?string $how = null): bool
    {
        if ($row->money_id !== null && ($ledger = $this->ledger()) !== null && in_array($row->status, [PaymentRows::CAPTURED, PaymentRows::EXTERNAL], true)) {
            // aFina's review shows what it changes; without knowing how it left, it is asked again in the next run.
            if ($how === null) {
                return $row->problem === 'removed';
            }

            $ledger->withdraw($connection, (string) $row->payment_id, (string) $document->zoho_id, $how);
            $this->rows->update($row, $row->status === PaymentRows::EXTERNAL ? ['status' => PaymentRows::GONE] : ['problem' => 'removed']);

            return true;
        }

        if ($row->status === PaymentRows::CAPTURED) {
            $this->problem($connection, $document, $row, 'removed');
        } elseif (in_array($row->status, [PaymentRows::WAITING, PaymentRows::HELD], true)) {
            $this->rows->update($row, ['status' => PaymentRows::GONE]);
            $this->reviews->settled($connection, self::subject((string) $document->zoho_id, (string) $row->payment_id), 'The payment is no longer on the invoice.');
        }

        return true;
    }

    /** @param array<string, scalar|null> $details */
    private function problem(Connection $connection, object $document, object $row, ?string $problem, array $details = []): void
    {
        if ($problem === $row->problem) {
            return;
        }

        $subject = self::subject((string) $document->zoho_id, (string) $row->payment_id);
        $this->rows->update($row, ['problem' => $problem]);
        $this->reviews->settled($connection, $subject, $problem === null ? 'The payment is in Zoho as it was recorded.' : 'The payment changed again.');

        if ($problem !== null) {
            $this->reviews->raise($connection, $problem === 'removed' ? Reviews::PAYMENT_REMOVED : Reviews::PAYMENT_CHANGED, $subject,
                self::details($document, ['id' => $row->payment_id, 'number' => $row->payment_number, 'amount' => (int) $row->amount_minor, 'currency' => (string) $row->currency,
                    'paid_on' => substr((string) $row->paid_on, 0, 10), 'mode' => (string) $row->payment_mode]) + $details + ['finance_payment_id' => $row->finance_payment_id]);
        }
    }

    public static function subject(string $invoiceId, string $paymentId): string
    {
        return 'zoho_payment:' . $paymentId . ':' . substr(hash('sha256', $invoiceId), 0, 12);
    }

    /**
     * @param array<string, mixed> $payment
     * @return array<string, scalar|null>
     */
    private static function details(object $document, array $payment): array
    {
        return ['order' => (string) $document->local_id, 'invoice_id' => (string) $document->zoho_id, 'invoice' => (string) $document->zoho_number, 'payment_id' => (string) $payment['id'],
            'payment' => $payment['number'], 'amount' => Minor::text($payment['amount'], $payment['currency'] === '' ? null : $payment['currency']), 'paid_on' => $payment['paid_on'], 'mode' => $payment['mode']];
    }

    /** @param array<array-key, object> $rows */
    private static function sum(array $rows): int
    {
        return array_sum(array_map(static fn (object $row) => (int) $row->amount_minor, $rows));
    }

    /**
     * @param list<array-key> $paymentIds
     * @return array<array-key, ExternalReference> those aZoho sent, by Zoho payment id
     */
    private function bound(Connection $connection, array $paymentIds): array
    {
        $bound = [];

        foreach ($paymentIds === [] ? [] : $this->references->reverseMany(ZohoConnections::PROVIDER, PaymentExporter::ENTITY, array_map('strval', $paymentIds), $connection->id(), $connection->environment()) as $reference) {
            $bound[$reference->externalId] = $reference;
        }

        return $bound;
    }
}
