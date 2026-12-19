<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Refunds;

use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\Money;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\ConfigurationException;
use Elcreator\aZoho\Exceptions\MappingException;
use Elcreator\aZoho\Exceptions\PolicyException;
use Elcreator\aZoho\Invoices\InvoiceBuilder;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Mappings\Mappings;
use Elcreator\aZoho\Support\Decimal;
use Elcreator\aZoho\Support\Lang;
use Elcreator\aZoho\Support\Settings;
use Elcreator\aZoho\Tax\OrderTaxes;

/**
 * The lines of a credit note (§17.2) from the invoice as Zoho has it, so its taxes are the ones of the invoice:
 * all of them for a refund of the whole invoice, the lines a partial refund names, or one mapped line.
 * What cannot be told for sure is refused, never estimated.
 */
final class CreditNoteBuilder
{
    /** What is taken over from an invoice line; everything else is computed by Zoho or belongs to the invoice. */
    private const LINE = ['item_id', 'name', 'description', 'quantity', 'unit', 'rate', 'discount', 'account_id', 'tax_id', 'tax_exemption_id', 'tax_treatment_code'];

    private const DOCUMENT = ['currency_id', 'is_inclusive_tax', 'discount_type', 'is_discount_before_tax', 'vat_treatment', 'tax_treatment', 'place_of_supply', 'tax_exemption_id'];

    /** Amounts of an invoice outside its lines. */
    private const OUTSIDE = ['shipping_charge', 'adjustment'];

    /** @param array<string, mixed> $package `cms.settings.aZoho` */
    public function __construct(private readonly OrderTaxes $taxes, private readonly Mappings $mappings, private readonly array $package)
    {
    }

    /**
     * @param array<string, mixed> $invoice Zoho's answer for the invoice
     * @param string $share what is credited of the invoice for this order
     * @param list<array<string, mixed>> $named the `lines` of the refund
     * @param bool $single whether the refund is for this order only
     * @param list<list<array<string, mixed>>>|null $credited the lines of the credit notes the invoice has, when all that is left of it is credited
     * @return array<string, mixed> the part of the request the invoice decides
     * @throws AZohoException when the lines are not certain
     */
    public function build(array $invoice, OrderSnapshot $order, Connection $connection, string $share, array $named, bool $single, ?array $credited = null): array
    {
        $document = array_intersect_key($invoice, array_flip(self::DOCUMENT));
        $inclusive = (bool) ($invoice['is_inclusive_tax'] ?? false);
        $notes = [Lang::get('credit_note_note', ['invoice' => (string) ($invoice['invoice_number'] ?? '')])];

        if (Decimal::cmp($share, Decimal::of($invoice['total'] ?? '0')) === 0) {
            $lines = $this->all($invoice);
        } elseif ($credited !== null && ($rest = $this->rest($invoice, $credited, $share, $inclusive, InvoiceBuilder::precision($connection, $order->currency))) !== null) {
            $lines = $rest;
        } elseif ($named !== [] && ($credited === null || Decimal::cmp(self::sum($named, $order->currency), $share) === 0)) {
            $precision = InvoiceBuilder::precision($connection, $order->currency);
            $lines = $this->named($invoice, $order, $share, $named, $single, $inclusive, $precision);
        } else {
            [$lines, $reason] = $this->single($invoice, $order, $connection, $share, $inclusive);
            $document = array_diff_key($document, ['discount_type' => true, 'is_discount_before_tax' => true]);
            $notes[] = $reason;
        }

        foreach ($lines as $i => $line) {
            $lines[$i]['item_order'] = $i + 1;
        }

        return array_filter($document, static fn ($value) => $value !== null && $value !== '')
            + ['notes' => implode("\n", array_filter($notes)), 'line_items' => $lines];
    }

    /**
     * @param array<string, mixed> $invoice
     * @return list<array<string, mixed>>
     */
    private function all(array $invoice): array
    {
        return array_map(self::copy(...), $this->copyable($invoice));
    }

    /** @param list<array<string, mixed>> $named */
    private static function sum(array $named, string $currency): string
    {
        return (new Money((int) array_sum(array_map(static fn (array $row) => (int) ($row['amount_minor'] ?? 0), $named)), $currency))->toDecimalString();
    }

    /**
     * What earlier credit notes left of the invoice lines; null when their lines are not parts of the invoice lines.
     *
     * @param array<string, mixed> $invoice
     * @param list<list<array<string, mixed>>> $credited
     * @return list<array<string, mixed>>|null
     */
    private function rest(array $invoice, array $credited, string $amount, bool $inclusive, int $precision): ?array
    {
        $lines = $this->copyable($invoice);
        $left = array_map(static fn (array $line): string => Decimal::of($line['quantity'] ?? '0'), $lines);

        foreach (array_merge(...$credited) as $part) {
            $quantity = Decimal::of($part['quantity'] ?? '0');
            $from = null;

            foreach ($lines as $i => $line) {
                // Of equal lines the one with the least left, so the larger ones stay for larger parts.
                if (Decimal::cmp($left[$i], $quantity) >= 0 && self::partOf($line, $part) && ($from === null || Decimal::cmp($left[$i], $left[$from]) < 0)) {
                    $from = $i;
                }
            }

            if ($from === null || Decimal::cmp($quantity, '0') <= 0) {
                return null;
            }

            $left[$from] = Decimal::sub($left[$from], $quantity);
        }

        $rest = [];
        $sum = '0';

        foreach ($lines as $i => $line) {
            if (Decimal::cmp($left[$i], '0') === 0) {
                continue;
            }

            $whole = Decimal::cmp($left[$i], Decimal::of($line['quantity'] ?? '0')) === 0;
            $worth = $whole ? self::worth($line, $inclusive, $precision) : self::pieces($line, $left[$i], $inclusive, $precision);

            if ($worth === null) {
                return null;
            }

            $sum = Decimal::add($sum, $worth);
            $rest[] = ($whole ? [] : ['quantity' => (float) $left[$i]]) + self::copy($line);
        }

        return $rest !== [] && Decimal::cmp($sum, $amount) === 0 ? $rest : null;
    }

    /**
     * @param array<string, mixed> $line of the invoice
     * @param array<string, mixed> $part a line of one of its credit notes
     */
    private static function partOf(array $line, array $part): bool
    {
        foreach (['item_id', 'name', 'tax_id', 'tax_exemption_id'] as $field) {
            if (trim((string) ($line[$field] ?? '')) !== trim((string) ($part[$field] ?? ''))) {
                return false;
            }
        }

        return Decimal::cmp(Decimal::of($line['rate'] ?? '0'), Decimal::of($part['rate'] ?? '0')) === 0
            && is_numeric($line['discount'] ?? 0) && is_numeric($part['discount'] ?? 0) && (float) ($line['discount'] ?? 0) === (float) ($part['discount'] ?? 0);
    }

    /**
     * The lines of an invoice without amounts outside them.
     *
     * @param array<string, mixed> $invoice
     * @return list<array<string, mixed>>
     */
    private function copyable(array $invoice): array
    {
        $outside = array_filter(self::OUTSIDE, static fn (string $field) => Decimal::cmp(Decimal::of($invoice[$field] ?? '0'), '0') !== 0);

        if (self::discounted($invoice)) {
            $outside[] = 'discount';
        }

        $lines = self::lines($invoice);

        if ($outside !== [] || $lines === []) {
            throw new PolicyException(PolicyException::CREDIT_NOT_COPYABLE, $lines === [] ? 'Zoho returned no lines of the invoice.' : 'The Zoho invoice has amounts outside its lines: ' . implode(', ', $outside) . '.',
                ['invoice_id' => (string) ($invoice['invoice_id'] ?? ''), 'fields' => array_values($outside)]);
        }

        return $lines;
    }

    /**
     * Whether the whole document has a discount: a percentage or an amount Zoho spreads over the lines itself.
     *
     * @param array<string, mixed> $invoice
     */
    private static function discounted(array $invoice): bool
    {
        return ($invoice['discount_type'] ?? 'item_level') !== 'item_level' && !in_array($invoice['discount'] ?? 0, [0, 0.0, '0', '0.0', '0.00', '', '0%', '0.00%'], true);
    }

    /**
     * The lines the refund names. An invoice line is taken for an order line only when it has its place, name,
     * quantity and price: nothing else links the two.
     *
     * @param array<string, mixed> $invoice
     * @param list<array<string, mixed>> $named
     * @return list<array<string, mixed>>
     */
    private function named(array $invoice, OrderSnapshot $order, string $share, array $named, bool $single, bool $inclusive, int $precision): array
    {
        $refused = static fn (string $why, string $key = '') => new PolicyException(PolicyException::CREDIT_LINES, $why,
            ['order' => $order->localId, 'invoice_id' => (string) ($invoice['invoice_id'] ?? '')] + ($key === '' ? [] : ['line' => $key]));

        // A line key is unique within its order only.
        if (!$single) {
            throw $refused('The refund names lines and covers several orders.');
        }

        // The lines alone do not show what the buyer paid for them.
        if (self::discounted($invoice)) {
            throw new PolicyException(PolicyException::CREDIT_NOT_COPYABLE, 'The Zoho invoice has a discount outside its lines.',
                ['invoice_id' => (string) ($invoice['invoice_id'] ?? ''), 'fields' => ['discount']]);
        }

        $zoho = self::lines($invoice);
        $positions = [];

        foreach ($order->lines as $i => $line) {
            $positions[$line->lineKey] = $i;
        }

        $lines = [];
        $sum = '0';

        foreach ($named as $row) {
            $key = (string) ($row['line_key'] ?? '');
            $position = $positions[$key] ?? throw $refused("The order has no line {$key} the refund names.", $key);
            $original = $zoho[$position] ?? null;

            if ($original === null || isset($lines[$position]) || !self::same($original, $order, $order->lines[$position], $inclusive, $precision)) {
                throw $refused("The Zoho invoice no longer has the line {$key} as it was invoiced.", $key);
            }

            $amount = (new Money((int) ($row['amount_minor'] ?? 0), $order->currency))->toDecimalString();
            $sum = Decimal::add($sum, $amount);
            $lines[$position] = $this->part($original, $amount, isset($row['quantity']) ? Decimal::of($row['quantity']) : null, $inclusive, $precision)
                ?? throw $refused("The refund of the line {$key} does not fit the invoiced line.", $key);
        }

        if (Decimal::cmp($sum, $share) !== 0) {
            throw $refused("The lines of the refund add up to {$sum}, not to {$share}.");
        }

        ksort($lines);

        return array_values($lines);
    }

    /**
     * An invoice line as far as it is refunded; null when the refund cannot be a part of it.
     *
     * @param array<string, mixed> $original
     * @return array<string, mixed>|null
     */
    private function part(array $original, string $amount, ?string $quantity, bool $inclusive, int $precision): ?array
    {
        $whole = Decimal::of($original['quantity'] ?? '0');
        $total = self::worth($original, $inclusive, $precision);

        if ($total === null) {
            return null;
        }

        if (Decimal::cmp($amount, $total) === 0 && ($quantity === null || Decimal::cmp($quantity, $whole) === 0)) {
            return self::copy($original);
        }

        if ($quantity === null || Decimal::cmp($quantity, '0') <= 0 || Decimal::cmp($quantity, $whole) > 0 || Decimal::cmp($amount, $total) > 0) {
            return null;
        }

        if (!$inclusive) {
            throw new PolicyException(PolicyException::CREDIT_NET_PRICES, 'The Zoho invoice has net prices, and a part of one of its lines is refunded.');
        }

        $pieces = self::pieces($original, $quantity, $inclusive, $precision);

        return $pieces !== null && Decimal::cmp($amount, $pieces) === 0 ? ['quantity' => (float) $quantity] + self::copy($original) : null;
    }

    /** What a whole invoice line costs with tax; null when that is not known here: a discount like "10%" or a missing tax rate. */
    private static function worth(array $original, bool $inclusive, int $precision): ?string
    {
        $discount = $original['discount'] ?? 0;

        if (!is_numeric($discount) || (!$inclusive && ($original['tax_id'] ?? '') !== '' && !is_numeric($original['tax_percentage'] ?? null))) {
            return null;
        }

        $total = Decimal::round(Decimal::sub(Decimal::mul(Decimal::of($original['rate'] ?? '0'), Decimal::of($original['quantity'] ?? '0')), Decimal::of($discount)), $precision);

        if ($inclusive) {
            return $total;
        }

        $tax = bcdiv(Decimal::mul($total, Decimal::of($original['tax_percentage'] ?? '0')), '100', Decimal::SCALE);

        return Decimal::add($total, Decimal::round($tax, $precision));
    }

    /** What some pieces of an invoice line cost, at the invoiced price only; null when a net price or the share of a discount would be made up here. */
    private static function pieces(array $original, string $quantity, bool $inclusive, int $precision): ?string
    {
        $discount = $original['discount'] ?? 0;

        return $inclusive && is_numeric($discount) && (float) $discount === 0.0 ? Decimal::round(Decimal::mul(Decimal::of($original['rate'] ?? '0'), $quantity), $precision) : null;
    }

    /**
     * One line for a refund that names none (`refund.partial_mode=single_line`).
     *
     * @param array<string, mixed> $invoice
     * @return array{0: list<array<string, mixed>>, 1: string} the line and the reason of its tax
     */
    private function single(array $invoice, OrderSnapshot $order, Connection $connection, string $share, bool $inclusive): array
    {
        $mode = Settings::get($connection, $this->package, 'refund.partial_mode', 'manual');

        if ($mode === 'manual') {
            throw new PolicyException(PolicyException::PARTIAL_REFUND, 'The refund is for a part of the invoice and names no lines.',
                ['order' => $order->localId, 'amount' => $share, 'invoice_total' => Decimal::of($invoice['total'] ?? '0')]);
        }

        if ($mode !== 'single_line') {
            throw new ConfigurationException(ConfigurationException::REFUND_MODE, 'refund.partial_mode ' . (is_scalar($mode) ? (string) $mode : '?') . ' is not built; use manual or single_line.');
        }

        if (!$inclusive) {
            throw new PolicyException(PolicyException::CREDIT_NET_PRICES, 'The Zoho invoice has net prices, and the refund is an amount with tax.');
        }

        $item = $this->mappings->exact(MappingDomains::ACCOUNT, 'refund_line', $connection->id(), $connection->environment());

        if (!is_scalar($item) || trim((string) $item) === '') {
            throw new MappingException(MappingException::REFUND_LINE, 'No Zoho item is mapped for the line of a partial refund (azoho.account refund_line).', ['order' => $order->localId]);
        }

        $tax = $this->taxes->refund($order, $connection, new \DateTimeImmutable((string) ($invoice['date'] ?? $order->createdAt), InvoiceBuilder::zone($connection)), $share);

        return [[array_filter([
            'item_id' => trim((string) $item),
            'name' => Lang::get('credit_note_line_refund'),
            'quantity' => 1.0,
            'rate' => (float) $share,
            'tax_id' => $tax->taxId,
            'tax_exemption_id' => $tax->taxExemptionId,
            'tax_treatment_code' => $tax->taxTreatmentCode,
        ], static fn ($value) => $value !== null)], trim((string) $tax->exemptionReason)];
    }

    /** @param array<string, mixed> $original */
    private static function same(array $original, OrderSnapshot $order, OrderLine $line, bool $inclusive, int $precision): bool
    {
        $price = InvoiceBuilder::unitPrice($order, $line, $inclusive);

        return $price !== null
            && trim((string) ($original['name'] ?? '')) === InvoiceBuilder::lineName($line)
            && Decimal::cmp(Decimal::of($original['quantity'] ?? '0'), $line->quantity) === 0
            && Decimal::cmp(Decimal::of($original['rate'] ?? '0'), Decimal::round($price->toDecimalString(), $precision)) === 0;
    }

    /**
     * @param array<string, mixed> $invoice
     * @return list<array<string, mixed>> in the order of the document
     */
    private static function lines(array $invoice): array
    {
        $lines = array_values(array_filter((array) ($invoice['line_items'] ?? []), is_array(...)));
        usort($lines, static fn (array $a, array $b) => (int) ($a['item_order'] ?? 0) <=> (int) ($b['item_order'] ?? 0));

        return $lines;
    }

    /**
     * @param array<string, mixed> $line
     * @return array<string, mixed>
     */
    private static function copy(array $line): array
    {
        return array_filter(array_intersect_key($line, array_flip(self::LINE)), static fn ($value, string $field) => $value !== null && $value !== ''
            && !($field === 'discount' && is_numeric($value) && (float) $value === 0.0), ARRAY_FILTER_USE_BOTH);
    }
}
