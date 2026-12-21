<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Differences;

use Elcreator\aFina\Reconciliation\EntitySchema;
use Elcreator\aFina\Reconciliation\FieldSpec;
use Elcreator\aFina\Reconciliation\Observation;
use Elcreator\aFina\Reconciliation\Unavailable;
use Elcreator\aZoho\Invoices\InvoiceBuilder;
use Elcreator\aZoho\Invoices\InvoiceDocuments;
use Elcreator\aZoho\Support\Decimal;

/**
 * The fields aFina compares an invoice by. The shop's side is the invoice aZoho would send for the order now, told in the ids of
 * Zoho, so both sides use the same words. A field Zoho leaves out is unavailable and never becomes empty or zero.
 *
 * What aZoho does not send, such as an account, is unavailable on the shop's side: only a change against what was agreed shows there.
 * Such columns are in `line_details` and `accounts`, as equal `lines` would hide a change in a column only one side knows. Their rows
 * tell the whole line too, so a value moved to another line is a change.
 */
final class InvoiceFields
{
    /** aFina takes no dots here, so not the `zoho.books.invoice` of the references. */
    public const ENTITY = InvoiceDocuments::EVENT_ENTITY;

    /** The customer of the order has no contact in Zoho yet, so it is none an invoice there can have. */
    public const NEW_CUSTOMER = 'new';

    private const MAX_LINES = 2000;

    /** What has to be told by an answer to be agreed on. */
    private const NEEDED = ['customer', 'currency', 'date', 'tax_inclusive', 'lines'];
    private const NEEDED_IN_LINES = ['quantity', 'rate', 'tax'];

    /** What decides the money and the tax. */
    private const AMOUNTS = [...self::NEEDED, 'discount', 'shipping', 'shipping_tax', 'adjustment', 'vat_treatment', 'tax_treatment', 'tax_exemption'];
    private const AMOUNTS_IN_LINES = [...self::NEEDED_IN_LINES, 'discount', 'exemption'];

    /** What a lost create is recognised by: all of the content aZoho sends. */
    private const DIGEST = ['customer', 'currency', 'reference', 'date', 'due_date', 'exchange_rate', 'tax_inclusive', 'vat_treatment', 'tax_treatment',
        'place_of_supply', 'tax_exemption', 'discount', 'shipping', 'shipping_tax', 'adjustment'];
    private const DIGEST_IN_LINES = [...self::AMOUNTS_IN_LINES, 'item', 'name', 'description'];

    public static function schema(): EntitySchema
    {
        $code = static fn (string $key, bool $required = false): FieldSpec => FieldSpec::text($key, required: $required, clear: true);
        // In the other rows of a line it only tells which line they are of, and something unknown there leaves the rest to compare.
        $line = static fn (bool $required): array => [
            $code('item'),
            FieldSpec::text('name', required: false),
            FieldSpec::text('description', required: false),
            FieldSpec::decimal('quantity', required: $required),
            FieldSpec::decimal('rate', required: $required),
            $code('discount'),
            $code('tax', $required),
            $code('exemption'),
        ];

        return new EntitySchema([
            $code('customer', true),
            $code('currency', true),
            $code('reference'),
            FieldSpec::date('date'),
            FieldSpec::date('due_date', required: false),
            FieldSpec::decimal('exchange_rate', required: false),
            FieldSpec::bool('tax_inclusive'),
            $code('vat_treatment'),
            $code('tax_treatment'),
            $code('place_of_supply'),
            $code('tax_exemption'),
            FieldSpec::text('vat_number', required: false),
            $code('discount'),
            FieldSpec::decimal('shipping', required: false),
            $code('shipping_tax'),
            FieldSpec::decimal('adjustment', required: false),
            FieldSpec::decimal('total'),
            FieldSpec::rows('lines', $line(true)),
            FieldSpec::rows('line_details', $details = [...$line(false), FieldSpec::decimal('tax_rate', required: false), $code('treatment')], required: false),
            // Apart from the others, as an acceptance on the Orders tab says nothing about them.
            FieldSpec::rows('accounts', [...$details, $code('account')], required: false),
            FieldSpec::text('status', FieldSpec::STATUS, FieldSpec::EXTERNAL, false, true),
            FieldSpec::text('number', FieldSpec::STATUS, FieldSpec::EXTERNAL, false, true),
            // A void asks unless the order is cancelled.
            FieldSpec::bool('voided', FieldSpec::STATUS, FieldSpec::LOCAL),
            FieldSpec::decimal('balance', FieldSpec::BALANCE, FieldSpec::EXTERNAL, false),
        ]);
    }

    /**
     * @param array<string, mixed> $payload as {@see InvoiceBuilder} makes it; empty when it cannot be made now
     * @param array<string, mixed> $known what the order tells without it
     * @return array<string, mixed>
     */
    public static function local(array $payload, array $known): array
    {
        if ($payload === []) {
            return $known + array_fill_keys(['date', 'tax_inclusive', 'lines'], new Unavailable(Unavailable::ERROR));
        }

        $sent = static fn (array $from, string $key): string|Unavailable|null => array_key_exists($key, $from) ? self::text($from, $key) : new Unavailable(Unavailable::NOT_EXPOSED);
        $lines = array_values((array) ($payload['line_items'] ?? []));
        $discounted = array_filter($lines, static fn (array $line) => isset($line['discount'])) !== [];

        return $known + [
            'reference' => self::text($payload, 'reference_number'),
            'date' => self::date($payload, 'date'),
            'due_date' => self::date($payload, 'due_date'),
            'exchange_rate' => isset($payload['exchange_rate']) ? self::number($payload, 'exchange_rate') : new Unavailable(Unavailable::NOT_EXPOSED),
            'tax_inclusive' => (bool) ($payload['is_inclusive_tax'] ?? false),
            'vat_treatment' => $sent($payload, 'vat_treatment'),
            'tax_treatment' => $sent($payload, 'tax_treatment'),
            'place_of_supply' => $sent($payload, 'place_of_supply'),
            'tax_exemption' => $sent($payload, 'tax_exemption_id'),
            // Zoho may sum the discounts of the lines up here.
            'discount' => $discounted && !isset($payload['discount']) ? new Unavailable(Unavailable::NOT_EXPOSED) : self::discount($payload + ['discount' => null]),
            'shipping' => self::number($payload + ['shipping_charge' => 0], 'shipping_charge'),
            'shipping_tax' => $sent($payload, 'shipping_charge_tax_id'),
            'adjustment' => self::number($payload + ['adjustment' => 0], 'adjustment'),
            'lines' => array_map(static fn (array $line): array => [
                'item' => ($line['item_id'] ?? null) === InvoiceBuilder::UNKNOWN_ITEM ? new Unavailable() : self::text($line + ['item_id' => null], 'item_id'),
                'name' => self::text($line, 'name'),
                'description' => $sent($line, 'description'),
                'quantity' => self::number($line + ['quantity' => 1], 'quantity'),
                'rate' => self::number($line, 'rate'),
                'discount' => self::discount($line + ['discount' => null]),
                'tax' => self::text($line + ['tax_id' => null], 'tax_id'),
                'exemption' => $sent($line, 'tax_exemption_id'),
            ], $lines),
        ];
    }

    /** @param array<string, mixed> $invoice the single invoice as Zoho gives it by id or after a write, not a row of the list */
    public static function external(array $invoice): Observation
    {
        if (!is_scalar($invoice['invoice_id'] ?? null) || (string) $invoice['invoice_id'] === '') {
            return Observation::unavailable(Unavailable::INVALID_ANSWER);
        }

        $lines = self::lines($invoice);
        $rows = static fn (\Closure $row): array|Unavailable => $lines instanceof Unavailable ? $lines : array_map($row, $lines);
        $currency = self::text($invoice, 'currency_code');
        $inclusive = $invoice['is_inclusive_tax'] ?? null;
        $status = self::text($invoice, 'status');

        return Observation::present([
            // No invoice is without a customer, a currency, a date or a status.
            'customer' => self::text($invoice, 'customer_id') ?? new Unavailable(),
            'currency' => is_string($currency) ? strtoupper($currency) : new Unavailable(),
            'reference' => self::text($invoice, 'reference_number'),
            'date' => self::date($invoice, 'date') ?? new Unavailable(),
            'due_date' => self::date($invoice, 'due_date'),
            'exchange_rate' => self::number($invoice, 'exchange_rate'),
            'tax_inclusive' => is_bool($inclusive) ? $inclusive : new Unavailable(),
            'vat_treatment' => self::text($invoice, 'vat_treatment'),
            'tax_treatment' => self::text($invoice, 'tax_treatment'),
            'place_of_supply' => self::text($invoice, 'place_of_supply'),
            'tax_exemption' => self::text($invoice, 'tax_exemption_id'),
            'vat_number' => self::text($invoice, 'vat_reg_no'),
            'discount' => self::discount($invoice),
            'shipping' => self::number($invoice, 'shipping_charge'),
            'shipping_tax' => self::text($invoice, 'shipping_charge_tax_id'),
            'adjustment' => self::number($invoice, 'adjustment'),
            'total' => self::number($invoice, 'total'),
            'lines' => $rows(self::line(...)),
            'line_details' => $rows(self::details(...)),
            'accounts' => $rows(static fn (array $line): array => self::details($line) + ['account' => self::text($line, 'account_id')]),
            'status' => $status ?? new Unavailable(),
            'number' => self::text($invoice, 'invoice_number'),
            'voided' => is_string($status) ? $status === InvoiceDocuments::VOID : new Unavailable(),
            'balance' => self::number($invoice, 'balance'),
        ]);
    }

    /**
     * Whether Zoho took the amounts and taxes as they were sent. What else it wrote in another way, such as a name, is then no
     * difference anybody has to look at. The total is not asked here: `drift_flag` tells when it is another one.
     *
     * @param array<string, mixed> $sent {@see local()}
     */
    public static function taken(array $sent, Observation $answer): bool
    {
        $got = $answer->fields;

        if (!self::same($sent, $got, self::AMOUNTS, self::NEEDED) || count($sent['lines']) !== count($got['lines'])) {
            return false;
        }

        // Zoho may tell the lines in another order.
        foreach ($sent['lines'] as $line) {
            $found = array_filter($got['lines'], static fn (array $other) => self::same($line, $other, self::AMOUNTS_IN_LINES, self::NEEDED_IN_LINES));

            if ($found === []) {
                return false;
            }

            unset($got['lines'][array_key_first($found)]);
        }

        return true;
    }

    /**
     * A digest of the content of the invoice that was sent, to recognise the invoice of a request that got no answer, so that an
     * edit of that content made in Zoho meanwhile is not taken for agreed. What aZoho did not send is left out and named in front of
     * the hash, so that Zoho's side leaves it out too: an edit of it cannot be told from what Zoho itself filled in. Null when
     * something needed is not told.
     *
     * @param array<string, mixed> $fields of either side
     * @param string|null $sent the digest made of what was sent, for Zoho's side; null for the shop's
     */
    public static function digest(array $fields, ?string $sent = null): ?string
    {
        $lines = is_array($fields['lines'] ?? null) ? array_values($fields['lines']) : null;

        if ($lines === null) {
            return null;
        }

        $optional = [...array_diff(self::DIGEST, self::NEEDED), ...array_map(static fn (string $key) => 'lines.' . $key, array_diff(self::DIGEST_IN_LINES, self::NEEDED_IN_LINES))];

        if ($sent === null) {
            $missing = static fn (array $from, array $keys): array => array_values(array_filter($keys, static fn (string $key) => ($from[$key] ?? null) instanceof Unavailable));
            $left = $missing($fields, self::DIGEST);

            // A column only when no line has it, so a line without it does not hide it in the others.
            $inNone = array_reduce($lines, static fn (array $keys, mixed $line) => array_intersect($keys, $missing((array) $line, self::DIGEST_IN_LINES)), self::DIGEST_IN_LINES);
            $left = [...$left, ...array_map(static fn (string $key) => 'lines.' . $key, array_values($inNone))];
            sort($left);
        } else {
            $named = strstr($sent, ':', true);

            if ($named === false) {
                return null;
            }

            $left = $named === '' ? [] : explode(',', $named);
        }

        if (array_diff($left, $optional) !== []) {
            return null;
        }

        $plain = static fn (mixed $value): mixed => is_string($value) && is_numeric($value) ? Decimal::round($value, Decimal::SCALE) : $value;
        // What one side leaves out is none, unless it has to be told: as in taken() for Zoho, and for a line that sent none of it.
        $of = static function (array $from, array $keys, array $needed) use ($plain): ?array {
            $values = array_map(static fn (string $key) => !in_array($key, $needed, true) && ($from[$key] ?? null) instanceof Unavailable ? null : $plain($from[$key] ?? null), $keys);

            return array_filter($values, static fn (mixed $value) => $value instanceof Unavailable) === [] ? $values : null;
        };
        $inLines = array_values(array_diff(self::DIGEST_IN_LINES, array_map(static fn (string $key) => substr($key, 6), array_filter($left, static fn (string $key) => str_starts_with($key, 'lines.')))));
        $head = $of($fields, array_values(array_diff(self::DIGEST, $left)), self::NEEDED);
        $rows = array_map(static fn (mixed $line) => is_array($line) ? $of($line, $inLines, self::NEEDED_IN_LINES) : null, $lines);

        if ($head === null || in_array(null, $rows, true)) {
            return null;
        }

        sort($rows);

        return implode(',', $left) . ':' . hash('sha256', json_encode([$left, $head, $rows], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param array<string, mixed> $sent
     * @param array<string, mixed> $got
     * @param list<string> $keys
     * @param list<string> $needed those both sides have to tell
     */
    private static function same(array $sent, array $got, array $keys, array $needed): bool
    {
        foreach ($keys as $key) {
            [$a, $b] = [$sent[$key], $got[$key]];

            if ($a instanceof Unavailable || $b instanceof Unavailable) {
                if (in_array($key, $needed, true)) {
                    return false;
                }
            } elseif (!is_array($a) && !(is_string($a) && is_string($b) && is_numeric($a) && is_numeric($b) ? Decimal::cmp($a, $b) === 0 : $a === $b)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $line of Zoho
     * @return array<string, mixed>
     */
    private static function line(array $line): array
    {
        return [
            'item' => self::text($line, 'item_id'),
            'name' => self::text($line, 'name'),
            'description' => self::text($line, 'description'),
            'quantity' => self::number($line, 'quantity'),
            'rate' => self::number($line, 'rate'),
            'discount' => self::discount($line),
            'tax' => self::text($line, 'tax_id'),
            'exemption' => self::text($line, 'tax_exemption_id'),
        ];
    }

    /**
     * @param array<string, mixed> $line of Zoho
     * @return array<string, mixed>
     */
    private static function details(array $line): array
    {
        return self::line($line) + ['tax_rate' => self::number($line, 'tax_percentage'), 'treatment' => self::text($line, 'tax_treatment_code')];
    }

    /**
     * @param array<string, mixed> $invoice
     * @return list<array<string, mixed>>|Unavailable
     */
    private static function lines(array $invoice): array|Unavailable
    {
        $lines = $invoice['line_items'] ?? null;

        return match (true) {
            !is_array($lines) => new Unavailable(),
            $lines === [] || count($lines) > self::MAX_LINES || count(array_filter($lines, is_array(...))) !== count($lines) => new Unavailable(Unavailable::INCOMPLETE),
            default => array_values($lines),
        };
    }

    /** @param array<string, mixed> $from */
    private static function text(array $from, string $key): string|Unavailable|null
    {
        if (!array_key_exists($key, $from)) {
            return new Unavailable();
        }

        if ($from[$key] !== null && !is_scalar($from[$key])) {
            return new Unavailable(Unavailable::INVALID_ANSWER);
        }

        $value = trim((string) $from[$key]);

        return $value === '' ? null : $value;
    }

    /** @param array<string, mixed> $from */
    private static function number(array $from, string $key): string|Unavailable
    {
        if (!array_key_exists($key, $from)) {
            return new Unavailable();
        }

        $value = is_string($from[$key]) ? trim($from[$key]) : $from[$key];

        return match (true) {
            is_int($value) || is_float($value) => Decimal::of($value),
            // As it is: a float would lose digits.
            is_string($value) && preg_match('/^-?\d{1,30}(\.\d{1,30})?$/D', $value) === 1 => $value,
            default => new Unavailable(Unavailable::INVALID_ANSWER),
        };
    }

    /**
     * An amount or a percentage; null for none, which Zoho also tells as zero.
     *
     * @param array<string, mixed> $from
     */
    private static function discount(array $from): string|Unavailable|null
    {
        $value = is_float($from['discount'] ?? null) ? Decimal::of($from['discount']) : self::text($from, 'discount');

        if (!is_string($value) || preg_match('/^(-?\d+(?:\.\d+)?)\s*(%?)$/D', $value, $m) !== 1) {
            return $value;
        }

        $number = str_contains($m[1], '.') ? rtrim(rtrim($m[1], '0'), '.') : $m[1];

        return preg_match('/^-?0+$/D', $number) === 1 ? null : $number . $m[2];
    }

    /** @param array<string, mixed> $from */
    private static function date(array $from, string $key): string|Unavailable|null
    {
        $value = self::text($from, $key);

        return !is_string($value) || (preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) ? $value
            : new Unavailable(Unavailable::INVALID_ANSWER);
    }
}
