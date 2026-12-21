<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Refunds;

use Elcreator\aZoho\Invoices\InvoiceDocuments;
use Elcreator\aZoho\Support\Decimal;

/**
 * Compares a credit note made in Zoho with the refund of the shop it was made for. Only reads what it is given; a field Zoho does not
 * tell is `unchecked`, never taken as equal. The task closes itself only when nothing `differs`.
 */
final class CreditNoteReconciler
{
    public const OK = 'ok';
    public const DIFFERS = 'differs';
    public const UNCHECKED = 'unchecked';

    /** The fields of the report, in the order the accountant reads them. */
    public const FIELDS = ['invoice', 'customer', 'currency', 'amount', 'taxes', 'applied', 'refunded', 'balance', 'date', 'method', 'account', 'status'];

    /**
     * @param object $task a row of {@see AccountantRefunds::TABLE}
     * @param array<string, mixed> $creditNote `GET /creditnotes/{id}`
     * @param list<array<string, mixed>> $refunds `GET /creditnotes/{id}/refunds`
     * @param array<string, mixed>|null $invoice `GET /invoices/{id}` of the task; null when Zoho did not tell it
     * @return array{creditnote_id: string, number: string, checks: list<array{field: string, expected: string, actual: string, result: string}>, differences: list<string>, matched: bool}
     */
    public static function compare(object $task, array $creditNote, array $refunds, ?array $invoice): array
    {
        $currency = strtoupper((string) ($creditNote['currency_code'] ?? ''));
        $total = self::amount($creditNote['total'] ?? null);
        $balance = self::amount($creditNote['balance'] ?? null);
        $applied = self::applied($creditNote);
        $onInvoice = $applied[(string) $task->invoice_id] ?? '0';
        $refunded = '0';
        $dates = [];
        $modes = [];
        $accounts = [];

        foreach ($refunds as $refund) {
            $refunded = Decimal::add($refunded, self::amount($refund['amount'] ?? null) ?? '0');
            $dates[] = (string) ($refund['date'] ?? '');
            $modes[] = (string) ($refund['refund_mode'] ?? '');
            $accounts[] = (string) ($refund['from_account_id'] ?? '');
        }

        $amount = Decimal::of($task->amount);
        $returned = Decimal::of($task->returned);
        $from = (string) ($creditNote['invoice_id'] ?? '');
        // Made from another invoice: no reference makes it the credit note of this one.
        $linked = $from === '' ? isset($applied[(string) $task->invoice_id]) || (string) ($creditNote['reference_number'] ?? '') === (string) $task->reference
            : $from === (string) $task->invoice_id;
        $elsewhere = array_diff_key($applied, [(string) $task->invoice_id => true]);
        $status = (string) ($creditNote['status'] ?? '');
        $shown = implode(', ', array_keys($applied)) ?: (string) ($creditNote['invoice_number'] ?? $from);

        if ($applied !== [] && $from !== '' && !isset($applied[$from])) {
            $shown .= ', ' . (string) ($creditNote['invoice_number'] ?? $from);
        }

        $checks = [
            self::check('invoice', (string) ($task->invoice_number ?: $task->invoice_id), $shown, $linked && $elsewhere === [] ? self::OK : self::DIFFERS),
            self::equal('customer', (string) ($task->customer_id ?? ''), (string) ($creditNote['customer_id'] ?? '')),
            self::equal('currency', (string) $task->currency, $currency),
            self::money('amount', $amount, $total),
            self::taxes($creditNote, $invoice, $amount),
            self::money('applied', Decimal::sub($amount, $returned), $onInvoice),
            self::money('refunded', $returned, $refunds === [] ? '0' : $refunded),
            self::money('balance', '0', $balance),
            self::all('date', (string) ($task->refunded_on ?? ''), $dates),
            self::all('method', (string) ($task->payment_mode ?? ''), $modes),
            self::all('account', (string) ($task->account_id ?? ''), $accounts),
            self::check('status', 'open, closed', $status, in_array($status, ['open', 'closed'], true) ? self::OK : self::DIFFERS),
        ];
        $differences = array_values(array_map(static fn (array $c) => $c['field'], array_filter($checks, static fn (array $c) => $c['result'] === self::DIFFERS)));

        return ['creditnote_id' => (string) ($creditNote['creditnote_id'] ?? ''), 'number' => (string) ($creditNote['creditnote_number'] ?? ''),
            'checks' => $checks, 'differences' => $differences, 'matched' => $differences === []];
    }

    /**
     * What the credit note put on each invoice.
     *
     * @param array<string, mixed> $creditNote
     * @return array<string, string> by invoice id
     */
    public static function applied(array $creditNote): array
    {
        $applied = [];

        foreach ((array) ($creditNote['invoices_credited'] ?? []) as $row) {
            $id = is_array($row) && is_scalar($row['invoice_id'] ?? null) ? (string) $row['invoice_id'] : '';

            if ($id !== '') {
                $applied[$id] = Decimal::add($applied[$id] ?? '0', self::amount($row['amount_applied'] ?? null) ?? '0');
            }
        }

        return $applied;
    }

    /** A rate as `20%` or `7.5%`: zeros are trimmed from the fraction only, never from the integer part. */
    private static function percent(string $rate): string
    {
        return (str_contains($rate, '.') ? rtrim(rtrim($rate, '0'), '.') : $rate) . '%';
    }

    /**
     * Tax by rate, as `23%` => amount. A tax row whose rate the lines do not tell is keyed by its name.
     *
     * @param array<string, mixed> $document
     * @return array<string, string>
     */
    public static function rates(array $document): array
    {
        $percent = [];

        foreach ((array) ($document['line_items'] ?? []) as $line) {
            if (is_array($line) && is_numeric($line['tax_percentage'] ?? null)) {
                $key = (string) ($line['tax_id'] ?? '') !== '' ? (string) $line['tax_id'] : (string) ($line['tax_name'] ?? '');
                $percent[$key] = self::percent(Decimal::of($line['tax_percentage']));
            }
        }

        $rates = [];

        foreach ((array) ($document['taxes'] ?? []) as $tax) {
            if (!is_array($tax)) {
                continue;
            }

            $key = (string) ($tax['tax_id'] ?? '') !== '' ? (string) $tax['tax_id'] : (string) ($tax['tax_name'] ?? '');
            $rate = $percent[$key] ?? $percent[(string) ($tax['tax_name'] ?? '')] ?? (string) ($tax['tax_name'] ?? '?');
            $rates[$rate] = Decimal::add($rates[$rate] ?? '0', self::amount($tax['tax_amount'] ?? null) ?? '0');
        }

        ksort($rates);

        return $rates;
    }

    /**
     * The whole invoice credited: its tax by rate. A part: only rates of the invoice, none larger than there, as which lines a part
     * stands for is the accountant's choice.
     *
     * @param array<string, mixed> $creditNote
     * @param array<string, mixed>|null $invoice
     * @return array{field: string, expected: string, actual: string, result: string}
     */
    private static function taxes(array $creditNote, ?array $invoice, string $amount): array
    {
        $actual = self::rates($creditNote);

        if ($invoice === null) {
            return self::check('taxes', '', self::text($actual), self::UNCHECKED);
        }

        $expected = self::rates($invoice);

        if (Decimal::cmp(Decimal::of($invoice['total'] ?? '0'), $amount) === 0) {
            return self::check('taxes', self::text($expected), self::text($actual), self::text($expected) === self::text($actual) ? self::OK : self::DIFFERS);
        }

        $fits = array_filter($actual, static fn (string $tax, string $rate) => isset($expected[$rate]) && Decimal::cmp($tax, $expected[$rate]) <= 0, ARRAY_FILTER_USE_BOTH);
        // No tax credited from a taxed invoice fits only a part at a rate the invoice has untaxed.
        $zeroRated = array_filter($fits, static fn (string $tax, string $rate) => Decimal::cmp($expected[$rate], '0') === 0, ARRAY_FILTER_USE_BOTH);
        $untaxed = Decimal::cmp(self::sum($actual), '0') === 0 && Decimal::cmp(self::sum($expected), '0') > 0 && $zeroRated === [];

        return self::check('taxes', '≤ ' . self::text($expected), self::text($actual), count($fits) === count($actual) && !$untaxed ? self::OK : self::DIFFERS);
    }

    /** @param array<string, string> $rates */
    private static function sum(array $rates): string
    {
        return array_reduce($rates, static fn (string $sum, string $tax) => Decimal::add($sum, $tax), '0');
    }

    /** @param array<string, string> $rates */
    private static function text(array $rates): string
    {
        return implode(', ', array_map(static fn (string $rate, string $tax) => "{$rate}: {$tax}", array_keys($rates), $rates));
    }

    /** @param list<string> $actual every refund must have the value; nothing known to compare with is unchecked */
    private static function all(string $field, string $expected, array $actual): array
    {
        $values = array_values(array_unique($actual));

        if ($expected === '' || $values === [] || in_array('', $values, true)) {
            return self::check($field, $expected, implode(', ', $values), self::UNCHECKED);
        }

        return self::check($field, $expected, implode(', ', $values), $values === [$expected] ? self::OK : self::DIFFERS);
    }

    private static function equal(string $field, string $expected, string $actual): array
    {
        return self::check($field, $expected, $actual, $expected === '' ? self::UNCHECKED : ($expected === $actual ? self::OK : self::DIFFERS));
    }

    private static function money(string $field, string $expected, ?string $actual): array
    {
        return self::check($field, Decimal::round($expected, 2), $actual === null ? '' : Decimal::round($actual, 2),
            $actual === null ? self::DIFFERS : (Decimal::cmp($expected, $actual) === 0 ? self::OK : self::DIFFERS));
    }

    /** @return array{field: string, expected: string, actual: string, result: string} */
    private static function check(string $field, string $expected, string $actual, string $result): array
    {
        return ['field' => $field, 'expected' => $expected, 'actual' => $actual, 'result' => $result];
    }

    private static function amount(mixed $value): ?string
    {
        return is_numeric($value) ? Decimal::of($value) : null;
    }

    /** Whether Zoho has the credit note as one that counts. */
    public static function stands(string $status): bool
    {
        return !in_array($status, [InvoiceDocuments::VOID, InvoiceDocuments::DELETED, InvoiceDocuments::DRAFT], true);
    }
}
