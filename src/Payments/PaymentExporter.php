<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Payments;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Timestamp;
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
use Elcreator\aZoho\Exceptions\MappingException;
use Elcreator\aZoho\Exceptions\PolicyException;
use Elcreator\aZoho\Exceptions\ValidationException;
use Elcreator\aZoho\Http\ZohoClientFactory;
use Elcreator\aZoho\Http\ZohoHttpClient;
use Elcreator\aZoho\Invoices\InvoiceBuilder;
use Elcreator\aZoho\Invoices\InvoiceDocuments;
use Elcreator\aZoho\Invoices\InvoiceExporter;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Mappings\Mappings;
use Elcreator\aZoho\Operations\ZohoOperations;
use Elcreator\aZoho\Support\Decimal;
use Elcreator\aZoho\Support\Minor;
use Elcreator\aZoho\Support\References;
use Elcreator\aZoho\Support\Settings;
use Elcreator\aZoho\Vouchers\VoucherUses;

/**
 * One captured payment becomes one Zoho customer payment applied to the invoices of its orders
 * (§16), so a paid order's invoice closes by itself. Keyed by the payment's `fact_id`: a repeated
 * event records nothing more, and after a lost answer Zoho is asked before anything is sent again.
 */
final class PaymentExporter
{
    public const ENTITY = 'zoho.books.payment';

    /** What the last create sent, so a lost answer is looked up by that and not by what the payment would send now. */
    private const ATTEMPT = 'azoho.payment_attempt';

    private const LOCAL_TYPE = 'payment_fact';
    private const MAX_REFERENCE = 50;

    /** Payments one search reads by their id, as Zoho takes 100 requests a minute for the whole organization. */
    private const MAX_READS = 10;

    /** How soon a payment that waits for aFina's migrations is tried again; no event tells of them. */
    private const MIGRATION_RETRY_SECONDS = 300;

    /** @param array<string, mixed> $package `cms.settings.aZoho` */
    public function __construct(
        private readonly InvoiceExporter $invoices,
        private readonly ZohoClientFactory $clients,
        private readonly ExternalReferenceRepository $references,
        private readonly ZohoOperations $operations,
        private readonly Mappings $mappings,
        private readonly array $package,
        private readonly PaymentRows $rows,
    ) {
    }

    /** The key of the write that sends the payment of a capture. */
    public static function operation(Connection $connection, string $fact): string
    {
        return ZohoOperations::key($connection->id(), 'payment.create', 'capture-' . $fact);
    }

    public function enabled(Connection $connection): bool
    {
        return (bool) Settings::get($connection, $this->package, 'payments.export', true);
    }

    /** @return string|null how the gift card a payment or refund is about is treated ({@see VoucherUses}); null for any other money */
    public function voucher(Connection $connection, IntegrationEvent $event): ?string
    {
        return $this->invoices->vouchers()->ofEvent($connection, $event);
    }

    /**
     * @param list<OrderSnapshot> $orders what the event is about
     * @throws PolicyException VOUCHER_TREATMENT, or VOUCHER_CURRENCY when no decision would help
     */
    public function assertVoucher(IntegrationEvent $event, string $voucher, array $orders): void
    {
        if ($voucher === VoucherUses::UNKNOWN && VoucherUses::foreign($event, $orders)) {
            throw new PolicyException(PolicyException::VOUCHER_CURRENCY, "Payment {$event->source_entity_id} was made with a gift card in another currency than its order.", ['payment_id' => $event->source_entity_id]);
        }

        if ($voucher === VoucherUses::UNKNOWN) {
            throw new PolicyException(PolicyException::VOUCHER_TREATMENT, "Payment {$event->source_entity_id} was made with a gift card whose treatment is not known.", ['payment_id' => $event->source_entity_id]);
        }
    }

    /** When a payment or refund stops waiting for its invoice (§16.5). */
    public function deadline(Connection $connection): \DateTimeImmutable
    {
        return $this->clients->clock()->now()->modify('+' . max(1, (int) Settings::get($connection, $this->package, 'payments.defer_max_days', 60)) . ' days');
    }

    /** Whether Zoho has the payment already; then {@see record()} does not check again whose the invoices are. */
    public function recorded(Connection $connection, IntegrationEvent $event): bool
    {
        return $this->references->find($this->query(self::fact($event), $connection)) !== null;
    }

    /**
     * Checks whose the invoices of a payment are before its orders are exported, while that may change something in Zoho:
     * send or rewrite a draft, or create the invoice an order still lacks. Otherwise nothing is asked, as the payment
     * checks all of them before it is sent.
     *
     * @param list<OrderSnapshot> $orders
     * @return bool whether they were checked
     * @throws AZohoException PolicyException INVOICE_CUSTOMER, or Zoho did not answer
     */
    public function assertCustomers(Connection $connection, IntegrationEvent $event, array $orders): bool
    {
        if ($this->recorded($connection, $event)
            || array_filter($orders, fn (OrderSnapshot $order) => $this->invoices->isOpen($order, $connection)) === []) {
            return false;
        }

        $this->assertInvoices($connection, $orders);

        return true;
    }

    /** @param list<OrderSnapshot> $orders those without an invoice, or with a void or deleted one, have nothing to check */
    private function assertInvoices(Connection $connection, array $orders): void
    {
        foreach ($orders as $order) {
            $reference = $this->invoices->reference($order, $connection);
            $current = $reference === null ? null : $this->invoices->current($connection, $reference->externalId);

            if ($current !== null && $current['status'] !== InvoiceDocuments::VOID) {
                $this->invoices->assertCustomer($order, $connection, $current);
            }
        }
    }

    /**
     * @param list<OrderSnapshot> $orders the orders of the payment that have or get an invoice
     * @param list<OrderSnapshot> $left the others, e.g. cancelled before they were invoiced; their share is not recorded
     * @param list<OrderSnapshot> $foreign orders other services invoice; their share is left out, too, until one of them is given to Zoho
     * @return array<string, mixed> what was recorded, for the delivery receipt; no personal data
     * @throws AZohoException
     */
    public function record(Connection $connection, IntegrationEvent $event, array $orders, array $left = [], array $foreign = []): array
    {
        $voucher = $this->voucher($connection, $event);
        $voucher === null || $this->assertVoucher($event, $voucher, $orders);

        if (in_array($voucher, [VoucherUses::PROMOTIONAL, VoucherUses::SINGLE_PURPOSE], true)) {
            foreach ($orders as $order) {
                $this->invoices->placeVoucher($order, $connection, $event->source_entity_id, $event);
            }
        }

        // A promotional card is a discount on the invoice and no payment; the lines are right also when payments are not exported.
        if ($voucher === VoucherUses::PROMOTIONAL || !$this->enabled($connection)) {
            return ['skipped' => $voucher === VoucherUses::PROMOTIONAL ? 'voucher_discount' : 'payment_export_off', 'voucher' => $voucher, 'amount' => self::amount($event)->toDecimalString()];
        }

        $fact = self::fact($event);
        $payment = $this->references->find($this->query($fact, $connection));

        if ($payment !== null) {
            // The run that recorded it may have ended before this.
            $this->rows->linked($connection, $payment);
            ExternalMoney::exported($connection, self::origin($event, $fact), $payment->externalId);
            $this->refresh($connection, array_map(fn (OrderSnapshot $order) => $this->invoices->reference($order, $connection), $orders));
        } else {
            $captured = self::amount($event);
            $shares = self::shares($event, $captured);
            $payment = $this->create($connection, $event, $fact, $captured, self::without($captured, [...$left, ...$foreign], $shares), $orders, $shares,
                array_map(static fn (OrderSnapshot $order) => self::key($order->source, $order->localId), $foreign));
        }

        $receipt = self::receipt($payment);

        // As it was sent, which a lost answer may have kept from an earlier run.
        foreach ($orders as $order) {
            if (in_array(self::key($order->source, $order->localId), (array) ($payment->metadata['foreign'] ?? []), true)) {
                $receipt['added'][] = $this->recordLate($connection, $event, $fact, $order);
            }
        }

        return $receipt;
    }

    /** When to look again whether aFina's migrations have run. */
    public function migrationRetryAt(): \DateTimeImmutable
    {
        return $this->clients->clock()->now()->modify('+' . self::MIGRATION_RETRY_SECONDS . ' seconds');
    }

    /**
     * Records the share of an order that was another service's when the payment was recorded. Zoho has that payment without it, so the share
     * becomes a payment of its own.
     *
     * @return array<string, mixed> its receipt
     */
    private function recordLate(Connection $connection, IntegrationEvent $event, string $of, OrderSnapshot $order): array
    {
        $key = self::key($order->source, $order->localId);
        $fact = hash('sha256', $of . "\n" . $key);
        $payment = $this->references->find($this->query($fact, $connection));

        if ($payment !== null) {
            $this->rows->linked($connection, $payment);

            return self::receipt($payment);
        }

        $captured = self::amount($event);
        $shares = self::shares($event, $captured);
        $share = new Money($shares[$key], $captured->currency);

        return self::receipt($this->create($connection, $event, $fact, $share, $share, [$order], $shares));
    }

    /**
     * @param Money $captured what the fact stands for, which tells one request from another
     * @param Money $amount what of it goes to Zoho
     * @param list<OrderSnapshot> $orders
     * @param array<string, int> $shares
     * @param list<string> $foreign {@see key()} of the orders whose share is left out for another service
     */
    private function create(Connection $connection, IntegrationEvent $event, string $fact, Money $captured, Money $amount, array $orders, array $shares, array $foreign = []): ExternalReference
    {
        // Asked before the write: refused inside it, a payment that was never sent would look like one without an answer.
        if (ExternalMoney::refuses()) {
            throw new DeferredException(DeferredException::AFINA_NOT_MIGRATED, "aFina's migrations have not run, so the payment was not sent to Zoho.", ['fact_id' => $fact],
                retryAt: $this->migrationRetryAt());
        }

        $invoices = $this->invoices($connection, $event, $fact, $orders, $amount, $shares);
        $client = $this->clients->forConnection($connection);
        $ambiguous = $changed = [];
        $asked = false;
        $refused = null;

        try {
            // The balances are read inside: once the payment is recorded they no longer show what it was applied to.
            $result = $this->operations->write($connection, 'payment.create', self::operation($connection, $fact),
                ['fact' => $fact, 'amount_minor' => $captured->amount_minor, 'currency' => $captured->currency],
                function () use ($client, $connection, $event, $fact, $amount, $invoices, $foreign, &$asked, &$refused): array {
                    try {
                        return $this->send($client, $connection, $event, $fact, $amount, $invoices, $foreign);
                    } catch (AZohoException $e) {
                        $status = $e->context['http_status'] ?? null;

                        // Zoho answered that it made nothing, and no earlier request of this payment can still land.
                        if (!$asked && !$e instanceof InDoubtException && is_int($status) && $status >= 400 && $status < 500) {
                            ExternalMoney::failed($connection, self::origin($event, $fact));
                        }

                        if (!$asked || $e instanceof InDoubtException) {
                            throw $e;
                        }

                        // The request whose answer was lost may still arrive while this waits, so Zoho is asked again before the next one.
                        $refused = $e;

                        throw new InDoubtException('An earlier request of this payment got no answer.');
                    }
                },
                function () use ($client, $connection, $fact, &$ambiguous, &$changed, &$asked): Recovery {
                    $asked = true;
                    $sent = $this->attempt($fact, $connection);

                    if ($sent === null) {
                        return Recovery::absent();
                    }

                    $found = $this->search($client, $connection, $fact, $sent);

                    if ($found === null) {
                        return Recovery::inconclusive('Zoho returned more payments than one page for the reference.');
                    }

                    [$found, $unknown, $changed] = $found;

                    if ($changed !== []) {
                        return Recovery::inconclusive('Zoho holds the payment, but not as it was sent.');
                    }

                    $ambiguous = count($found) > 1 || ($found === [] && $unknown !== []) ? array_column([...$found, ...$unknown], 'zoho_id') : [];

                    return match (true) {
                        $ambiguous === [] && $found === [] => Recovery::absent(),
                        $ambiguous === [] => Recovery::found($found[0] + ['adopted' => true]),
                        default => Recovery::inconclusive('Zoho holds payments with the reference that may be this one.'),
                    };
                }, OperationClass::FINANCIAL_WRITE);
        } catch (InDoubtException $e) {
            if ($changed !== []) {
                throw new PolicyException(PolicyException::PAYMENT_ALLOCATION, 'Zoho payment ' . implode(', ', $changed) . ' has another customer, amount or day, or is applied to other invoices or by other amounts than it was sent.',
                    ['fact_id' => $fact, 'payment_ids' => $changed]);
            }

            if ($ambiguous === []) {
                throw $refused ?? $e;
            }

            throw new ConflictException(ConflictException::AMBIGUOUS, 'Zoho holds payments that may be this one.', ['fact_id' => $fact, 'candidates' => $ambiguous]);
        }

        $sent = $this->attempt($fact, $connection) ?? [];
        ExternalMoney::exported($connection, self::origin($event, $fact), (string) $result['zoho_id']);
        $reference = $this->attach($this->query($fact, $connection), (string) $result['zoho_id'],
            array_diff_key($sent, ['customer_id' => true]) + ['number' => (string) ($result['number'] ?? ''), 'adopted' => (bool) ($result['adopted'] ?? false)]);
        $this->rows->linked($connection, $reference);

        $this->refresh($connection, array_column($invoices, 'reference'));

        return $reference;
    }

    /** @param list<ExternalReference|null> $invoices */
    private function refresh(Connection $connection, array $invoices): void
    {
        foreach (array_filter($invoices) as $invoice) {
            $this->invoices->refresh($connection, $invoice->externalId);
        }
    }

    /**
     * The invoice of every order with the part of the payment meant for it; a draft is marked as sent first.
     *
     * @param list<OrderSnapshot> $orders
     * @param array<string, int> $shares
     * @return list<array{order: OrderSnapshot, reference: ExternalReference, share: string}>
     */
    private function invoices(Connection $connection, IntegrationEvent $event, string $fact, array $orders, Money $amount, array $shares): array
    {
        $rows = [];

        foreach ($orders as $order) {
            $reference = $this->invoices->reference($order, $connection)
                ?? throw new DeferredException(DeferredException::INVOICE_MISSING, "Order {$order->localId} has no Zoho invoice yet.", ['order' => $order->localId],
                    Consumers::invoiceSubject($order->source, $order->localId));
            $rows[] = ['order' => $order, 'reference' => $reference, 'share' => (new Money($shares[self::key($order->source, $order->localId)], $amount->currency))->toDecimalString()];
        }

        $drafts = !(bool) Settings::get($connection, $this->package, 'payments.finalize_draft_on_payment', true) ? []
            : array_values(array_filter($rows, fn (array $row) => $this->invoices->opensForPayment($row['order'], $connection, $event)));

        if ($drafts !== []) {
            // A sent invoice cannot become a draft again, so a payment Zoho would not get must fail before.
            $this->plan($connection, $event, $fact, $amount, $rows, array_map(static fn (array $row) => $row['reference']->externalId, $drafts));

            foreach ($drafts as $row) {
                $this->invoices->openForPayment($row['order'], $connection);
            }
        }

        return $rows;
    }

    /**
     * The payment as it goes to Zoho, from the invoices as they are there now.
     *
     * @param list<array{order: OrderSnapshot, reference: ExternalReference, share: string}> $invoices
     * @param list<string> $drafts ids of drafts about to be marked as sent
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} what is kept to find it again, and the request
     * @throws AZohoException when the payment cannot be recorded
     */
    private function plan(Connection $connection, IntegrationEvent $event, string $fact, Money $amount, array $invoices, array $drafts = []): array
    {
        $total = $amount->toDecimalString();
        $left = $total;
        $applied = [];
        $customers = [];
        $rates = [];

        foreach ($invoices as $row) {
            $id = $row['reference']->externalId;
            $invoice = $this->invoices->current($connection, $id);
            $label = "Zoho invoice " . ($invoice['number'] ?? $id) . " of order {$row['order']->localId}";

            if ($invoice === null || $invoice['status'] === InvoiceDocuments::VOID) {
                throw new PolicyException(PolicyException::PAYMENT_ON_VOID, "{$label} is void or deleted.", ['invoice_id' => $id]);
            }

            $customers[$this->invoices->assertCustomer($row['order'], $connection, $invoice)] = true;
            $draft = $invoice['status'] === InvoiceDocuments::DRAFT;

            if ($draft && !in_array($id, $drafts, true)) {
                throw new PolicyException(PolicyException::PAYMENT_ON_DRAFT, "{$label} is a draft.", ['invoice_id' => $id]);
            }

            if (strcasecmp($invoice['currency'], $amount->currency) !== 0) {
                throw new ValidationException(ValidationException::PAYMENT_CURRENCY, "The payment is in {$amount->currency}, {$label} in {$invoice['currency']}.", ['invoice_id' => $id]);
            }

            $part = self::least($row['share'], $draft ? $invoice['total'] : $invoice['balance'], $left);

            if (Decimal::cmp($part, '0') > 0) {
                $applied[] = ['invoice_id' => $id, 'amount_applied' => self::plain($part, $amount->currency)];
                $left = Decimal::sub($left, $part);
                $rates[] = $invoice['exchange_rate'];
            }
        }

        if (count($customers) > 1) {
            throw new PolicyException(PolicyException::SPLIT_PAYMENT, 'The invoices of the payment belong to different Zoho customers.', ['customers' => array_map('strval', array_keys($customers))]);
        }

        if ($applied === [] || (Decimal::cmp($left, '0') > 0 && Settings::get($connection, $this->package, 'payments.on_overpayment', 'record_excess') === 'park')) {
            throw new PolicyException(PolicyException::OVERPAYMENT, $applied === [] ? 'Nothing is left to pay on the invoices of the payment.'
                : 'The payment is larger than what is left to pay on its invoices.', ['excess' => self::plain($left, $amount->currency), 'currency' => $amount->currency]);
        }

        $base = strtoupper((string) ($connection->config()['organization']['currency_code'] ?? ''));
        // The rate of the invoice, so the payment leaves no exchange difference of its own.
        $rate = null;

        if ($amount->currency !== $base && Settings::get($connection, $this->package, 'fx.payment_rate_source', 'invoice') === 'invoice') {
            if (in_array(null, $rates, true)) {
                throw new PolicyException(PolicyException::PAYMENT_RATE, 'Zoho does not tell the exchange rate of an invoice of the payment.', ['rates' => $rates]);
            }

            $rate = $rates[0];

            if (array_filter($rates, static fn (string $other) => Decimal::cmp($other, $rate) !== 0) !== []) {
                throw new PolicyException(PolicyException::SPLIT_PAYMENT, 'The invoices of the payment have different exchange rates.', ['rates' => $rates]);
            }
        }

        $method = trim((string) ($event->payload['method_code'] ?? ''));
        $mode = $this->mode($method, $connection);
        $sent = [
            'customer_id' => (string) array_key_first($customers),
            'reference' => self::reference($event, $fact),
            'date' => $this->date($event, $connection, 'captured_at'),
            'amount' => self::plain($total, $amount->currency),
            'currency' => $amount->currency,
            'mode' => $mode,
            'account_id' => $this->account($method, $connection, $this->voucher($connection, $event)),
            'invoices' => $applied,
            'excess' => self::plain($left, $amount->currency),
        ];
        $payload = [
            'customer_id' => $sent['customer_id'],
            'payment_mode' => $mode,
            'amount' => (float) $sent['amount'],
            'date' => $sent['date'],
            'reference_number' => $sent['reference'],
            'description' => trim($this->description($event, $connection, array_column($invoices, 'order')) . ' ' . self::mark($fact)),
            'invoices' => array_map(static fn (array $row) => ['amount_applied' => (float) $row['amount_applied']] + $row, $applied),
        ] + array_filter([
            'account_id' => $sent['account_id'],
            'exchange_rate' => $rate === null ? null : (float) $rate,
        ], static fn ($value) => $value !== null);

        return [$sent, $payload];
    }

    /**
     * @param list<array{order: OrderSnapshot, reference: ExternalReference, share: string}> $invoices
     * @param list<string> $foreign
     * @return array<string, mixed>
     */
    private function send(ZohoHttpClient $client, Connection $connection, IntegrationEvent $event, string $fact, Money $amount, array $invoices, array $foreign): array
    {
        [$sent, $payload] = $this->plan($connection, $event, $fact, $amount, $invoices);
        $sent += $foreign === [] ? [] : ['foreign' => $foreign];
        $this->attach($this->query($fact, $connection, self::ATTEMPT), 'attempt-' . hash('sha256', $connection->id() . "\n" . $fact), $sent);
        $this->rows->sending($connection, $fact, $sent);
        $orders = array_column(array_map(static fn (array $row) => [$row['reference']->externalId, $row['order']], $invoices), 1, 0);
        // aFina holds a payment of the same amount seen in Zoho for each order until it knows whether this one was made.
        ExternalMoney::exporting($connection, self::origin($event, $fact), array_map(static fn (array $applied) => [$orders[$applied['invoice_id']],
            new Money((int) Minor::of($applied['amount_applied'], $amount->currency), $amount->currency)], $sent['invoices']));

        try {
            $payment = self::state($client->post('/customerpayments', $payload)->json('payment', []));
        } catch (AZohoException $e) {
            // Zoho refuses the invoice of another customer; one moved since it was read waits for a person like one seen before.
            if (in_array($e->context['http_status'] ?? null, [400, 404, 409, 422], true)) {
                $this->assertInvoices($connection, array_column($invoices, 'order'));
            }

            throw $e;
        }

        if ($payment['zoho_id'] === '') {
            throw new InDoubtException('Zoho accepted the payment without returning its id.');
        }

        return $payment;
    }

    /**
     * The payments that can be the one a lost answer left behind (§21.3). Zoho may ignore a filter it
     * does not take, so everything is compared here too. Two captures may share all of that, so the mark in the
     * description decides; one without a mark, or that was not read, is unknown, unless another payment is bound to it.
     *
     * @param array<string, mixed> $sent
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: list<string>}|null this payment, the
     *         unknown ones, and the ids of this payment when it is not in Zoho as it was sent; null when the list is longer than one page
     */
    private function search(ZohoHttpClient $client, Connection $connection, string $fact, array $sent): ?array
    {
        $response = $client->get('/customerpayments', ['reference_number' => $sent['reference'], 'customer_id' => $sent['customer_id']]);

        if ((bool) $response->json('page_context.has_more_page', false)) {
            return null;
        }

        $rows = array_values(array_filter((array) $response->json('customerpayments', []), is_array(...)));
        $same = array_values(array_filter($rows, static fn (array $row) => (string) ($row['reference_number'] ?? '') === $sent['reference']
            && (string) ($row['customer_id'] ?? '') === $sent['customer_id']
            && (string) ($row['date'] ?? '') === $sent['date']
            && Decimal::cmp(Decimal::of($row['amount'] ?? '0'), (string) $sent['amount']) === 0));
        $found = $unknown = $changed = [];
        $reads = 0;

        foreach ($this->candidates($same, $fact, $connection) as $row) {
            $payment = self::state($row);
            $detail = $this->detail($client, $payment['zoho_id'], $reads);
            $description = self::described($detail ?? []);

            if (str_ends_with($description, self::mark($fact))) {
                $found[] = $payment;
                self::appliedAsSent($detail, $sent) || $changed[] = $payment['zoho_id'];
            } elseif (!self::marked($description)) {
                $unknown[] = $payment;
            }
        }

        if ($found === [] && $unknown === []) {
            // Moved to another customer, day or amount in Zoho since: sending it again would double the money.
            $response = $client->get('/customerpayments', ['reference_number' => $sent['reference']]);
            $seen = array_column($same, 'payment_id');
            $others = $this->candidates(array_values(array_filter((array) $response->json('customerpayments', []), static fn ($row) => is_array($row)
                && in_array((string) ($row['reference_number'] ?? ''), ['', $sent['reference']], true) && !in_array($row['payment_id'] ?? null, $seen, true))), $fact, $connection);
            $mine = static fn (array $row) => str_ends_with(self::described($row), self::mark($fact));
            $changed = array_column(array_map(self::state(...), array_filter($others, $mine)), 'zoho_id');

            if ($changed === [] && (bool) $response->json('page_context.has_more_page', false)) {
                return null;
            }

            // The list need not tell the description, so without a mark there the payment itself is asked.
            foreach ($changed === [] ? $others : [] as $row) {
                $payment = self::state($row);
                $detail = $this->detail($client, $payment['zoho_id'], $reads);

                if (!isset($detail['description'])) {
                    $unknown[] = $payment;
                } elseif ($mine($detail)) {
                    $changed[] = $payment['zoho_id'];

                    break;
                }
            }
        }

        return [$found, $unknown, $changed];
    }

    /**
     * The listed payments that can be the one of the capture: not those with the mark of another one or bound to it.
     * The ones the list already shows as this payment come first, so the bounded reads reach them.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function candidates(array $rows, string $fact, Connection $connection): array
    {
        $mine = static fn (array $row) => str_ends_with(self::described($row), self::mark($fact));
        $bound = array_map(static fn (ExternalReference $reference) => $reference->externalId,
            $this->references->reverseMany(ZohoConnections::PROVIDER, self::ENTITY, array_column(array_map(self::state(...), $rows), 'zoho_id'), $connection->id(), $connection->environment()));
        $rows = array_filter($rows, static fn (array $row) => $mine($row)
            || (!self::marked(self::described($row)) && !in_array(self::state($row)['zoho_id'], $bound, true)));

        return [...array_filter($rows, $mine), ...array_filter($rows, static fn (array $row) => !$mine($row))];
    }

    /** @return array<string, mixed>|null the payment as Zoho has it; null when the reads of this search are used up, so it stays unknown */
    private function detail(ZohoHttpClient $client, string $id, int &$reads): ?array
    {
        return $id === '' || $reads++ >= self::MAX_READS ? null : (array) $client->get('/customerpayments/' . rawurlencode($id))->json('payment', []);
    }

    /** @param array<string, mixed> $payment */
    private static function described(array $payment): string
    {
        return is_scalar($payment['description'] ?? null) ? trim((string) $payment['description']) : '';
    }

    /** Whether a description ends with the mark of a capture. */
    public static function marked(string $description): bool
    {
        return preg_match('/#[0-9a-f]{12}\z/', $description) === 1;
    }

    /**
     * Whether Zoho has the payment on the invoices and by the amounts it was sent with. Allocations Zoho does not tell are no agreement.
     *
     * @param array<string, mixed> $payment
     * @param array<string, mixed> $sent
     */
    private static function appliedAsSent(array $payment, array $sent): bool
    {
        $left = [];

        foreach ((array) ($sent['invoices'] ?? []) as $row) {
            $left[(string) $row['invoice_id']] = (string) $row['amount_applied'];
        }

        foreach (is_array($payment['invoices'] ?? null) ? $payment['invoices'] : [] as $row) {
            $id = is_array($row) ? (string) ($row['invoice_id'] ?? '') : '';
            $left[$id] = Decimal::sub($left[$id] ?? '0', Decimal::of($row['amount_applied'] ?? '0'));
        }

        return array_filter($left, static fn (string $amount) => Decimal::cmp($amount, '0') !== 0) === [];
    }

    /** Ends the description of a Zoho payment, so it is told from another capture with the same reference, day and amount. */
    public static function mark(string $fact): string
    {
        return '#' . substr(hash('sha256', $fact), 0, 12);
    }

    /** @return array{zoho_id: string, number: string} */
    private static function state(mixed $payment): array
    {
        $payment = is_array($payment) ? $payment : [];

        return ['zoho_id' => (string) ($payment['payment_id'] ?? ''), 'number' => (string) ($payment['payment_number'] ?? '')];
    }

    /** @throws MappingException */
    public function mode(string $method, Connection $connection): string
    {
        return $this->mapped(MappingDomains::PAYMENT_MODE, $method, $connection)
            ?? throw new MappingException(MappingException::PAYMENT_MODE, 'No Zoho payment mode is mapped for the payment method ' . ($method === '' ? '*' : $method) . '.', ['method_code' => $method]);
    }

    /**
     * Where the money was received or returned from; null leaves the choice to Zoho, which the owner has to allow.
     *
     * @param string|null $voucher the treatment of the gift card, when it is one: its money never came to the account of the other methods
     */
    public function account(string $method, Connection $connection, ?string $voucher = null): ?string
    {
        if ($voucher !== null) {
            $own = $this->mapped(MappingDomains::VOUCHER_ACCOUNT, $voucher, $connection)
                ?? ($method === '' ? null : $this->mappings->exact(MappingDomains::DEPOSIT_ACCOUNT, $method, $connection->id(), $connection->environment()));

            return is_scalar($own) && trim((string) $own) !== '' ? trim((string) $own)
                : throw new MappingException(MappingException::VOUCHER_ACCOUNT, "No Zoho account is mapped for money of a gift card (azoho.voucher_account {$voucher}).", ['voucher' => $voucher, 'method_code' => $method]);
        }

        $account = $this->mapped(MappingDomains::DEPOSIT_ACCOUNT, $method, $connection);

        if ($account !== null) {
            return $account;
        }

        if (!(bool) Settings::get($connection, $this->package, 'payments.allow_default_account', false)) {
            throw new MappingException(MappingException::DEPOSIT_ACCOUNT, 'No Zoho account is mapped for money of the payment method ' . ($method === '' ? '*' : $method) . '.', ['method_code' => $method]);
        }

        $default = Settings::get($connection, $this->package, 'payments.default_account_id');

        return is_scalar($default) && (string) $default !== '' ? (string) $default : null;
    }

    private function mapped(string $domain, string $method, Connection $connection): ?string
    {
        $value = $this->mappings->resolve($domain, $method === '' ? '*' : $method, $connection);

        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }

    /** @param list<OrderSnapshot> $orders */
    private function description(IntegrationEvent $event, Connection $connection, array $orders): string
    {
        return trim(strtr((string) Settings::get($connection, $this->package, 'payments.description_template', ''), [
            '{provider}' => (string) ($event->payload['provider'] ?? ''),
            '{provider_ref}' => (string) ($event->payload['provider_ref'] ?? ''),
            '{payment_method}' => (string) ($event->payload['method_code'] ?? ''),
            '{reference}' => implode(', ', array_map(static fn (OrderSnapshot $o) => trim((string) $o->reference) !== '' ? trim((string) $o->reference) : $o->localId, $orders)),
            '{order_id}' => implode(', ', array_map(static fn (OrderSnapshot $o) => $o->localId, $orders)),
        ]));
    }

    /** The day of a payload time in the zone of the organization. */
    public function date(IntegrationEvent $event, Connection $connection, string $member): string
    {
        $at = Timestamp::parse((string) ($event->payload[$member] ?? '')) ?? Timestamp::parse($event->occurred_at) ?? $this->clients->clock()->now();

        return \DateTimeImmutable::createFromInterface($at)->setTimezone(InvoiceBuilder::zone($connection))->format('Y-m-d');
    }

    /** The provider's own reference, which the accountant finds in its reports, or the payment's identity when it is too long for Zoho. */
    private static function reference(IntegrationEvent $event, string $fact): string
    {
        $reference = trim((string) ($event->payload['provider_ref'] ?? ''));

        return $reference !== '' && strlen($reference) <= self::MAX_REFERENCE ? $reference : substr($fact, 0, self::MAX_REFERENCE);
    }

    /**
     * The identity of the payment (§16.1), at most 64 characters as the reference table takes. Without a fact the
     * event stands for it: a redelivery keeps its id, and two captures may share the provider's reference.
     */
    /** The Finance payment a Zoho payment is made for, as aFina's origins name it; a share sent later is a payment of its own. */
    private static function origin(IntegrationEvent $event, string $fact): string
    {
        $payment = $event->source_entity_id !== '' ? $event->source_entity_id : 'event-' . $event->event_id;

        return $fact === self::fact($event) ? $payment : $payment . ':' . $fact;
    }

    public static function fact(IntegrationEvent $event): string
    {
        $fact = trim((string) ($event->payload['fact_id'] ?? ''));

        if ($fact === '') {
            return hash('sha256', "event\n" . $event->event_id);
        }

        return strlen($fact) <= 64 ? $fact : hash('sha256', $fact);
    }

    public static function amount(IntegrationEvent $event): Money
    {
        return new Money((int) ($event->payload['amount_minor'] ?? 0), strtoupper((string) ($event->payload['currency'] ?? '')));
    }

    /**
     * The payment less the shares of orders that get no invoice.
     *
     * @param list<OrderSnapshot> $left
     * @param array<string, int> $shares
     */
    private static function without(Money $amount, array $left, array $shares): Money
    {
        foreach ($left as $order) {
            $share = $shares[self::key($order->source, $order->localId)];

            if ($share >= $amount->amount_minor) {
                throw new PolicyException(PolicyException::SPLIT_PAYMENT, "All of the payment is for order {$order->localId}, which gets no invoice.");
            }

            $amount = new Money($amount->amount_minor - $share, $amount->currency);
        }

        return $amount;
    }

    /**
     * What the payment has for each of its orders. An allocation may leave its amount out: the only order gets
     * all of the payment, but for one of several it cannot be known, as a part may be for no order.
     *
     * @param string $splitCode the PolicyException code of an unknown share
     * @return array<string, int> minor units by self::key()
     */
    public static function shares(IntegrationEvent $event, Money $amount, string $splitCode = PolicyException::SPLIT_PAYMENT): array
    {
        $shares = [];
        $unknown = [];

        foreach (array_filter((array) ($event->payload['allocations'] ?? []), is_array(...)) as $allocation) {
            $id = (string) ($allocation['order_local_id'] ?? '');
            $key = self::key((string) ($allocation['commerce_source'] ?? ''), $id);
            $shares[$key] = ($shares[$key] ?? 0) + (int) ($allocation['amount_minor'] ?? 0);

            if (!isset($allocation['amount_minor'])) {
                $unknown[$key] = $id;
            }
        }

        if ($unknown !== [] && count($shares) > 1) {
            throw new PolicyException($splitCode, 'The payment or refund does not say how much of it is for order ' . implode(', ', $unknown) . '.');
        }

        return $unknown === [] ? $shares : array_fill_keys(array_keys($shares), $amount->amount_minor);
    }

    public static function key(string $source, string $localId): string
    {
        return $source . "\n" . $localId;
    }

    public static function least(string ...$values): string
    {
        return array_reduce($values, static fn (?string $least, string $value) => $least === null || Decimal::cmp($value, $least) < 0 ? $value : $least);
    }

    public static function plain(string $amount, string $currency): string
    {
        return Decimal::round($amount, CurrencyTable::exponent($currency) ?? 2);
    }

    /** @return array<string, mixed>|null */
    private function attempt(string $fact, Connection $connection): ?array
    {
        return $this->references->find($this->query($fact, $connection, self::ATTEMPT))?->metadata;
    }

    /** @param array<string, mixed> $metadata */
    private function attach(ReferenceQuery $query, string $externalId, array $metadata): ExternalReference
    {
        return References::attach($this->references, new ReferenceBinding($query, $externalId, $metadata), ['payment_id' => $externalId]);
    }

    private function query(string $fact, Connection $connection, string $entity = self::ENTITY): ReferenceQuery
    {
        return new ReferenceQuery(ZohoConnections::PROVIDER, $entity, self::LOCAL_TYPE, $fact, $connection->id(), $connection->environment());
    }

    /** @return array<string, mixed> */
    private static function receipt(ExternalReference $reference): array
    {
        $metadata = $reference->metadata ?? [];

        return [
            'payment_id' => $reference->externalId,
            'number' => (string) ($metadata['number'] ?? ''),
            'amount' => (string) ($metadata['amount'] ?? ''),
            'currency' => (string) ($metadata['currency'] ?? ''),
            'mode' => (string) ($metadata['mode'] ?? ''),
            'excess' => Decimal::cmp((string) ($metadata['excess'] ?? '0'), '0') > 0 ? $metadata['excess'] : null,
            'adopted' => (bool) ($metadata['adopted'] ?? false),
        ];
    }
}
