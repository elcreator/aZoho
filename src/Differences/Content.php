<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Differences;

use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Events\Money;
use Elcreator\aZoho\Support\Decimal;

/**
 * What of an order and of its Zoho invoice a person accepts as different: amounts, lines, taxes, currency, buyer and billing
 * address. Payments, statuses, sending, dates, texts and delivery details are left out. Only listed fields count, so a new
 * field of aFina or Zoho changes no hash; a change of this list needs a new VERSION.
 */
final class Content
{
    public const VERSION = 1;

    public static function order(OrderSnapshot $order): string
    {
        $totals = $order->totals;
        $customer = $order->customer;
        $address = $order->billingAddress;

        return self::hash([
            'reference' => self::text($order->reference),
            'currency' => strtoupper($order->currency),
            'total' => self::money($order->total),
            'totals' => $totals === null ? null : [
                self::money($totals->subtotalNet), self::money($totals->subtotalGross), self::money($totals->shippingNet), self::money($totals->shippingGross),
                self::number($totals->shippingTaxRate), self::money($totals->discountGross), self::money($totals->discountNet ?? null), self::money($totals->taxTotal),
                self::money($totals->grandTotal), $totals->pricesIncludeTax,
            ],
            'shipping' => self::number($order->shipping['cost'] ?? null),
            'ship_to' => self::shipTo($order),
            'lines' => self::sorted(array_map(static fn (OrderLine $line) => [
                $line->productId, $line->optionId, self::text($line->sku), self::text($line->variantSku), self::text($line->name), self::number($line->quantity),
                self::money($line->unitPrice), self::money($line->unitPriceNet), self::money($line->unitPriceGross), self::money($line->lineTotal), self::money($line->discountAmount),
                self::number($line->taxRate), self::text($line->taxCode), self::money($line->taxAmount), self::money($line->taxNet), self::money($line->taxGross),
                $line->pricesIncludeTax, $line->requiresShipping,
            ], $order->lines)),
            'customer' => [
                self::text($order->customerId), self::text($order->guestIdentity), $customer?->type, self::text($customer?->name), self::text($customer?->company),
                self::text($customer?->vatId), $customer?->vatValidated, self::text($customer?->companyId), self::text($customer?->taxId),
                mb_strtolower((string) self::text($customer?->email ?? $order->contact['email'] ?? null)),
                ...array_map(static fn (string $key) => self::text($order->contact[$key] ?? null), ['first_name', 'middle_name', 'last_name']),
            ],
            'address' => $address === null ? null : array_map(self::text(...), [$address->name, $address->company, $address->line1, $address->line2, $address->city,
                $address->postcode, $address->region, $address->country, $address->countryText]),
        ]);
    }

    /**
     * @param array<string, mixed> $invoice the single invoice as Zoho gives it by id, not a row of the list
     * @return string|null null when the answer does not hold the invoice
     */
    public static function invoice(array $invoice): ?string
    {
        if (!is_numeric($invoice['total'] ?? null) || !is_array($invoice['line_items'] ?? null) || $invoice['line_items'] === []) {
            return null;
        }

        $address = is_array($invoice['billing_address'] ?? null) ? $invoice['billing_address'] : [];

        return self::hash([
            'currency' => strtoupper((string) self::text($invoice['currency_code'] ?? null)),
            'customer' => self::texts($invoice, ['customer_id', 'customer_name', 'vat_reg_no']),
            'amounts' => array_map(static fn (string $key) => self::number($invoice[$key] ?? null),
                ['total', 'sub_total', 'tax_total', 'discount', 'shipping_charge', 'adjustment']),
            'taxes' => [(bool) ($invoice['is_inclusive_tax'] ?? false),
                ...self::texts($invoice, ['vat_treatment', 'tax_treatment', 'place_of_supply', 'tax_exemption_id', 'shipping_charge_tax_id']),
                // Without the names: one renamed in the settings of Zoho is the same tax.
                self::sorted(array_map(static fn (array $tax) => self::number($tax['tax_amount'] ?? null), array_values(array_filter((array) ($invoice['taxes'] ?? []), is_array(...)))))],
            'lines' => self::sorted(array_map(static fn (array $line) => [
                ...self::texts($line, ['item_id', 'name', 'description', 'tax_id', 'tax_exemption_id', 'tax_treatment_code']),
                ...array_map(static fn (string $key) => self::number($line[$key] ?? null), ['quantity', 'rate', 'discount', 'tax_percentage', 'item_total']),
            ], array_values(array_filter($invoice['line_items'], is_array(...))))),
            'address' => self::texts($address, ['attention', 'address', 'street2', 'city', 'state', 'zip', 'country']),
        ]);
    }

    /** The delivery country can decide the tax. Null when it is the billing one, so that a pickup instead of a courier at home is no change. */
    private static function shipTo(OrderSnapshot $order): ?string
    {
        $country = $order->deliveryRequired === false ? null : self::text($order->shipping['country'] ?? $order->shipping['recipient_country'] ?? null);
        $same = static fn (?string $other): bool => $other !== null && mb_strtolower(trim($other)) === mb_strtolower((string) $country);

        return $country === null || $same($order->billingAddress?->country) || $same($order->billingAddress?->countryText) ? null : mb_strtoupper($country);
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string> $keys
     * @return list<?string>
     */
    private static function texts(array $values, array $keys): array
    {
        return array_map(static fn (string $key) => self::text($values[$key] ?? null), $keys);
    }

    private static function text(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }

    private static function money(?Money $money): ?string
    {
        return self::number($money?->toDecimalString());
    }

    /** "1", "1.00" and 1.0 are the same, and so are none and zero. What is no number, such as a discount of "10%", stays as it is. */
    private static function number(mixed $value): ?string
    {
        if (!is_numeric($value)) {
            return self::text($value);
        }

        $value = Decimal::of(is_string($value) && preg_match('/^\s*-?\d+(\.\d+)?\s*$/D', $value) !== 1 ? (float) $value : $value);
        $value = str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;

        return in_array($value, ['0', '-0'], true) ? null : $value;
    }

    /**
     * The order of the lines says nothing.
     *
     * @param list<mixed> $rows
     * @return list<string>
     */
    private static function sorted(array $rows): array
    {
        $rows = array_map(self::json(...), $rows);
        sort($rows, SORT_STRING);

        return $rows;
    }

    /** @param array<string, mixed> $content */
    private static function hash(array $content): string
    {
        return hash('sha256', self::json($content));
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
