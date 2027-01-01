<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Invoices;

use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\Money;
use Elcreator\aZoho\Contacts\ContactResolver;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\ConfigurationException;
use Elcreator\aZoho\Exceptions\MappingException;
use Elcreator\aZoho\Exceptions\ValidationException;
use Elcreator\aZoho\Items\ItemResolver;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Mappings\Mappings;
use Elcreator\aZoho\Support\Decimal;
use Elcreator\aZoho\Support\Lang;
use Elcreator\aZoho\Support\Settings;
use Elcreator\aZoho\Tax\DocumentType;
use Elcreator\aZoho\Tax\LineKind;
use Elcreator\aZoho\Tax\OrderTaxes;
use Elcreator\aZoho\Tax\OrderTaxResult;
use Elcreator\aZoho\Tax\TaxDecision;
use Elcreator\aZoho\Vouchers\OrderVouchers;
use Elcreator\aZoho\Vouchers\VoucherLines;
use Elcreator\aZoho\Vouchers\VoucherUses;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * Builds the Zoho invoice of an order snapshot (§14.3–14.8). Everything that can be refused
 * without Zoho (taxes, prices, total, currency, rate, reference) is checked before the customer
 * and the items, which may be created in Zoho.
 *
 * Listeners of `aZoho.InvoicePayload` get `(array &$payload, OrderSnapshot, Connection)` and may
 * change anything but the customer, the currency and the reference.
 */
final class InvoiceBuilder
{
    public const PAYLOAD_EVENT = 'aZoho.InvoicePayload';

    /** In a {@see preview()}: the item of a line has to be looked up or created in Zoho first. */
    public const UNKNOWN_ITEM = '?';

    private const PROTECTED = ['customer_id', 'currency_id', 'reference_number'];

    /** Longest line name Zoho accepts (to verify for invoice lines). */
    private const MAX_NAME = 100;

    private ?VoucherUses $vouchers = null;

    /**
     * @param array<string, mixed> $package `cms.settings.aZoho`
     * @param (\Closure(): ?Dispatcher)|null $events resolved when a payload is built
     */
    public function __construct(
        private readonly OrderTaxes $taxes,
        private readonly ContactResolver $contacts,
        private readonly ItemResolver $items,
        private readonly Mappings $mappings,
        private readonly array $package,
        private readonly ?\Closure $events = null,
    ) {
    }

    /** The gift cards that paid orders, as this connection sees them. */
    public function vouchers(): VoucherUses
    {
        return $this->vouchers ??= new VoucherUses($this->mappings);
    }

    /**
     * @see ContactResolver::known()
     * @return list<string>
     */
    public function knownContacts(OrderSnapshot $order, Connection $connection): array
    {
        return $this->contacts->known($order, $connection);
    }

    /**
     * @param \DateTimeImmutable $at when the export was triggered
     * @param \DateTimeImmutable|null $paidAt when the payment that triggered it was captured
     * @param string|null $date the date of an invoice that exists already; it never moves
     * @param string|null $operationKey written to `dedupe.custom_field_api_name`
     * @param OrderVouchers $vouchers the gift cards that change its lines
     * @throws AZohoException
     */
    public function build(OrderSnapshot $order, Connection $connection, \DateTimeImmutable $at, ?\DateTimeImmutable $paidAt = null, ?string $date = null, ?string $operationKey = null, OrderVouchers $vouchers = new OrderVouchers()): InvoiceDraft
    {
        return $this->compose($order, $connection, $at, $paidAt, $date, $operationKey, null, $vouchers);
    }

    /**
     * The invoice as {@see build()} would make it, to compare one that exists with the order. It neither asks Zoho nor creates anything
     * there; the listeners of the payload run as they do for an export.
     *
     * @param string $customer the Zoho contact to name
     * @param string $date the date of the invoice, '' when it is not known
     * @param OrderVouchers $vouchers the gift cards it was made with
     * @throws AZohoException
     */
    public function preview(OrderSnapshot $order, Connection $connection, string $customer, string $date, OrderVouchers $vouchers = new OrderVouchers()): InvoiceDraft
    {
        return $this->compose($order, $connection, new \DateTimeImmutable($order->createdAt), null, $date === '' ? null : $date, null, $customer, $vouchers);
    }

    /** @param string|null $customer the contact of a preview; null finds or creates the contact and the items */
    private function compose(OrderSnapshot $order, Connection $connection, \DateTimeImmutable $at, ?\DateTimeImmutable $paidAt, ?string $date, ?string $operationKey, ?string $customer, OrderVouchers $vouchers): InvoiceDraft
    {
        $currencyId = $this->currency($order, $connection);
        $precision = self::precision($connection, $order->currency);
        $date ??= $this->date($order, $connection, $at, $paidAt);
        $taxes = $this->taxes->resolve($order, $connection, DocumentType::INVOICE, new \DateTimeImmutable($date, self::zone($connection)));
        $inclusive = $taxes->document->pricesIncludeTax;

        [$lines, $sum, $parts] = $this->lines($order, $connection, $taxes, $precision);
        $shipping = $this->shipping($order, $connection, $taxes, $precision);
        $document = $shipping['document'] ?? [];

        if (array_filter($lines, static fn (array $line) => isset($line['discount'])) !== []) {
            $document += ['discount_type' => 'item_level', 'is_discount_before_tax' => true];
        }

        if (isset($shipping['line'])) {
            $lines[] = $shipping['line'];
        }

        $total = Decimal::round($order->total->toDecimalString(), $precision);
        $tolerance = $this->tolerance($connection, count($lines));
        $adjustment = null;

        // Net prices: Zoho adds the tax, so the totals are compared after the create.
        if ($inclusive) {
            $gap = Decimal::round(Decimal::sub($total, Decimal::add($sum, $shipping['amount'] ?? '0')), $precision);

            if (Decimal::cmp($gap, '0') !== 0) {
                [$line, $fields, $adjustment] = $this->close($gap, $total, $tolerance, $order, $connection, $taxes);
                $line === null || $lines[] = $line;
                $document += $fields;
            }
        }

        if ($shipping !== []) {
            $parts[] = ['tax' => $taxes->shipping, 'amount' => $shipping['amount']];
        }

        // An adjustment line has a tax: it is part of what the order costs. A rounding adjustment has none.
        if ($adjustment !== null) {
            $parts[] = ['tax' => $adjustment, 'amount' => $gap];
        }

        // After the check of the total: the order is right, its gift cards change what the invoice shows of it.
        [$used, $untaxed, $adjusts] = (new VoucherLines($this->mappings, $this->taxes))->of($vouchers, $order, $connection, $parts, $inclusive, $precision, $tolerance);

        foreach ($used as $row) {
            $lines[] = $this->extraLine($row['purpose'], $row['name'], $row['amount'], $row['tax'], $connection);
        }

        // A card that covers the lines pays the rounding, too: as part of its line it would lower their tax below zero.
        if (Decimal::cmp($adjusts, '0') !== 0) {
            $left = Decimal::round(Decimal::add(Decimal::of($document['adjustment'] ?? 0), $adjusts), $precision);
            $document = Decimal::cmp($left, '0') === 0 ? array_diff_key($document, ['adjustment' => 1, 'adjustment_description' => 1]) : ['adjustment' => (float) $left] + $document;
        }

        $payload = array_filter([
            'currency_id' => $currencyId,
            'exchange_rate' => $this->rate($order, $connection),
            'reference_number' => $this->fill($order, (string) $this->setting($connection, 'invoice.reference_template', '{reference}')),
            'date' => $date,
            'due_date' => (new \DateTimeImmutable($date))->modify('+' . max(0, (int) $this->setting($connection, 'invoice.payment_terms_days', 14)) . ' days')->format('Y-m-d'),
            'is_inclusive_tax' => $inclusive,
            'vat_treatment' => $taxes->document->vatTreatment,
            'tax_treatment' => $taxes->document->taxTreatment,
            'place_of_supply' => $taxes->document->placeOfSupply,
            'tax_exemption_id' => $taxes->document->taxExemptionId,
            'notes' => $this->notes($order, $connection, $taxes, $adjustment, $untaxed),
            'terms' => $this->text($connection, 'invoice.terms', $order->lang),
            'template_id' => $this->template($order, $connection),
            'custom_fields' => $this->customFields($order, $connection, $operationKey),
        ], static fn ($value) => $value !== null && $value !== '' && $value !== []);

        if (!isset($payload['reference_number'])) {
            throw new ValidationException(ValidationException::REFERENCE_MISSING, 'The invoice reference of the order is empty.', ['order' => $order->localId]);
        }

        $query = [];

        if ($this->numbersByShop($connection)) {
            $number = $this->fill($order, (string) $this->setting($connection, 'invoice.number_template', '{reference}'));

            if ($number === '') {
                throw new ValidationException(ValidationException::REFERENCE_MISSING, 'The invoice number of the order is empty.', ['order' => $order->localId]);
            }

            $payload['invoice_number'] = $number;
            $query['ignore_auto_number_generation'] = 'true';
        }

        $payload = ['customer_id' => $customer ?? $this->contacts->resolve($order, $connection, $taxes->document->contactFields)] + $payload + $document;

        foreach ($order->lines as $i => $line) {
            $item = $customer === null ? $this->items->resolve($line, $connection, $taxes->taxClass($line->lineKey)) : $this->items->known($line, $connection);
            $id = $item === null ? self::UNKNOWN_ITEM : $item->itemId;
            $lines[$i] = ($id === null ? [] : ['item_id' => $id]) + $lines[$i];
        }

        foreach ($lines as $i => $line) {
            $lines[$i]['item_order'] = $i + 1;
        }

        $payload['line_items'] = $lines;

        return new InvoiceDraft($this->hook($payload, $order, $connection), $query, $vouchers->total($order, $precision), $tolerance, $vouchers->uses);
    }

    /** Whether the shop gives the invoice numbers (`evo`) instead of Zoho. */
    public function numbersByShop(Connection $connection): bool
    {
        return in_array($this->setting($connection, 'invoice.numbering', 'zoho_auto'), ['evo', 'evo_reference'], true);
    }

    /** The largest accepted gap of a document with this many lines (§14.3). */
    public function tolerance(Connection $connection, int $lines): string
    {
        $perLine = Decimal::mul(Decimal::of($this->setting($connection, 'rounding.tolerance_per_line', 0.01)), (string) max(1, $lines));
        $max = Decimal::of($this->setting($connection, 'rounding.tolerance_max', 0.05));

        return Decimal::cmp($perLine, $max) > 0 ? $max : $perLine;
    }

    /** Decimal places of a currency in the organization snapshot; 2 when it names none. */
    public static function precision(Connection $connection, string $currency): int
    {
        foreach ((array) ($connection->config()['org_snapshot']['currencies'] ?? []) as $row) {
            if (is_array($row) && strcasecmp((string) ($row['currency_code'] ?? ''), $currency) === 0 && is_numeric($row['price_precision'] ?? null)) {
                return max(0, min(Decimal::SCALE - 1, (int) $row['price_precision']));
            }
        }

        return 2;
    }

    public static function zone(Connection $connection): \DateTimeZone
    {
        try {
            return new \DateTimeZone((string) ($connection->config()['organization']['time_zone'] ?? 'UTC'));
        } catch (\Exception) {
            return new \DateTimeZone('UTC');
        }
    }

    /**
     * The product lines without their items, their sum, and each one's tax and amount.
     *
     * @return array{0: list<array<string, mixed>>, 1: string, 2: list<array{tax: TaxDecision, amount: string}>}
     */
    private function lines(OrderSnapshot $order, Connection $connection, OrderTaxResult $taxes, int $precision): array
    {
        $inclusive = $taxes->document->pricesIncludeTax;
        $template = (string) $this->setting($connection, 'invoice.line_description_template', '');
        $lines = $parts = [];
        $sum = '0';

        foreach ($order->lines as $line) {
            $sourceInclusive = $line->pricesIncludeTax ?? $order->totals?->pricesIncludeTax;
            $price = self::unitPrice($order, $line, $inclusive);
            $discount = $line->discountAmount?->toDecimalString() ?? '0';

            if ($price === null || (Decimal::cmp($discount, '0') > 0 && $sourceInclusive === !$inclusive)) {
                throw self::priceMode($order, $line->lineKey, $inclusive);
            }

            $rate = Decimal::round($price->toDecimalString(), $precision);
            $amount = Decimal::round(Decimal::sub(Decimal::mul($rate, $line->quantity), $discount), $precision);
            $sum = Decimal::add($sum, $amount);
            $parts[] = ['tax' => $taxes->lines[$line->lineKey], 'amount' => $amount];
            $lines[] = array_filter([
                'name' => self::lineName($line),
                'description' => $template === '' ? null : self::describe($template, $line),
                'quantity' => (float) $line->quantity,
                'rate' => (float) $rate,
                'discount' => Decimal::cmp($discount, '0') > 0 ? (float) $discount : null,
            ] + self::tax($taxes->lines[$line->lineKey]), static fn ($value) => $value !== null && $value !== '');
        }

        return [$lines, $sum, $parts];
    }

    /** The unit price an order line has on an invoice with such prices; null when the shop stored only the other one. */
    public static function unitPrice(OrderSnapshot $order, OrderLine $line, bool $inclusive): ?Money
    {
        $sourceInclusive = $line->pricesIncludeTax ?? $order->totals?->pricesIncludeTax;

        return ($inclusive ? $line->unitPriceGross : $line->unitPriceNet) ?? ($sourceInclusive === !$inclusive ? null : $line->unitPrice);
    }

    /** The name an order line has on the invoice. */
    public static function lineName(OrderLine $line): string
    {
        return self::name($line->name !== '' ? $line->name : (ItemResolver::sku($line) ?? $line->lineKey));
    }

    /** @return array{amount?: string, line?: array<string, mixed>, document?: array<string, mixed>} */
    private function shipping(OrderSnapshot $order, Connection $connection, OrderTaxResult $taxes, int $precision): array
    {
        if ($taxes->shippingContext === null || $taxes->shipping === null) {
            return [];
        }

        $inclusive = $taxes->document->pricesIncludeTax;
        $totals = $order->totals;

        [$wanted, $other] = $inclusive ? [$totals?->shippingGross, $totals?->shippingNet] : [$totals?->shippingNet, $totals?->shippingGross];

        // The context falls back to the other amount when the shop stored one only.
        if ($wanted === null && ($other !== null || $totals?->pricesIncludeTax === !$inclusive)) {
            throw self::priceMode($order, 'shipping', $inclusive);
        }

        $amount = Decimal::round($taxes->shippingContext->amount, $precision);

        // Zoho's charge field takes a tax id only: an exemption or treatment needs a line to be on the invoice.
        $plain = $taxes->shipping->taxExemptionId === null && $taxes->shipping->taxTreatmentCode === null;

        if ($plain && $this->setting($connection, 'shipping.mode', 'line') === 'shipping_charge') {
            return ['amount' => $amount, 'document' => array_filter(['shipping_charge' => (float) $amount, 'shipping_charge_tax_id' => $taxes->shipping->taxId],
                static fn ($value) => $value !== null)];
        }

        $item = $this->mappings->exact(MappingDomains::ACCOUNT, 'shipping', $connection->id(), $connection->environment());

        if (!is_scalar($item) || trim((string) $item) === '') {
            throw new MappingException(MappingException::SHIPPING, 'No Zoho item is mapped for the shipping line (azoho.account shipping).', ['order' => $order->localId]);
        }

        $name = $this->text($connection, 'shipping.line_name', $order->lang) ?? $order->shippingMethod?->name ?? Lang::get('invoice_line_shipping');

        return ['amount' => $amount, 'line' => $this->extraLine('shipping', $name, $amount, $taxes->shipping, $connection)];
    }

    /**
     * Closes the gap between the lines and the order total: a rounding adjustment within the
     * tolerance, else by `cost_mismatch.policy`.
     *
     * @return array{0: ?array<string, mixed>, 1: array<string, mixed>, 2: ?TaxDecision} a line, document fields, the line's tax
     */
    private function close(string $gap, string $total, string $tolerance, OrderSnapshot $order, Connection $connection, OrderTaxResult $taxes): array
    {
        if (Decimal::cmp(Decimal::abs($gap), $tolerance) <= 0) {
            return [null, array_filter(['adjustment' => (float) $gap, 'adjustment_description' => $this->text($connection, 'rounding.label', $order->lang)],
                static fn ($value) => $value !== null), null];
        }

        if ($this->setting($connection, 'cost_mismatch.policy', 'fail') !== 'adjustment_line') {
            $lines = Decimal::round(Decimal::sub($total, $gap), 2);

            throw new ValidationException(ValidationException::COST_MISMATCH, "The order costs {$total} {$order->currency}, its lines and shipping add up to {$lines}.", [
                'order' => $order->localId,
                'order_total' => $total,
                'lines_total' => $lines,
                'difference' => $gap,
            ]);
        }

        $tax = $this->taxes->adjustment($taxes, $gap, $connection);

        return [$this->extraLine('adjustment', Lang::get('invoice_line_adjustment'), $gap, $tax, $connection), [], $tax];
    }

    /** @return array<string, mixed> a line of a service item (`azoho.account`, §14.4), or by name without one */
    private function extraLine(string $purpose, string $name, string $amount, TaxDecision $tax, Connection $connection): array
    {
        $item = $this->mappings->exact(MappingDomains::ACCOUNT, $purpose, $connection->id(), $connection->environment());

        return array_filter([
            'item_id' => is_scalar($item) && (string) $item !== '' ? (string) $item : null,
            'name' => self::name($name),
            'quantity' => 1.0,
            'rate' => (float) $amount,
        ] + self::tax($tax), static fn ($value) => $value !== null);
    }

    /** @return array<string, ?string> */
    private static function tax(TaxDecision $tax): array
    {
        return ['tax_id' => $tax->taxId, 'tax_exemption_id' => $tax->taxExemptionId, 'tax_treatment_code' => $tax->taxTreatmentCode];
    }

    private function currency(OrderSnapshot $order, Connection $connection): string
    {
        $currency = strtoupper($order->currency);
        $id = $this->mappings->resolve(MappingDomains::CURRENCY, $currency, $connection);

        if (!is_scalar($id) || (string) $id === '') {
            throw new MappingException(MappingException::CURRENCY, "No azoho.currency mapping for {$currency}.", ['currency' => $currency]);
        }

        return (string) $id;
    }

    /** The fixed rate of a foreign currency; null lets Zoho choose (§14.7). */
    private function rate(OrderSnapshot $order, Connection $connection): ?float
    {
        $currency = strtoupper($order->currency);

        if ($this->setting($connection, 'fx.source', 'zoho') !== 'fixed' || $currency === strtoupper((string) ($connection->config()['organization']['currency_code'] ?? ''))) {
            return null;
        }

        $rates = $this->setting($connection, 'fx.fixed_rates', []);
        $rate = is_array($rates) ? ($rates[$currency] ?? null) : null;

        if (!is_numeric($rate) || (float) $rate <= 0) {
            throw new ConfigurationException(ConfigurationException::FX_RATE, "fx.fixed_rates has no rate of {$currency}.", ['currency' => $currency]);
        }

        return (float) $rate;
    }

    private function date(OrderSnapshot $order, Connection $connection, \DateTimeImmutable $at, ?\DateTimeImmutable $paidAt): string
    {
        $date = match ($this->setting($connection, 'invoice.date_source', 'order_date')) {
            'trigger_date' => $at,
            'payment_date' => $paidAt ?? $at,
            default => new \DateTimeImmutable($order->createdAt),
        };

        return $date->setTimezone(self::zone($connection))->format('Y-m-d');
    }

    private function notes(OrderSnapshot $order, Connection $connection, OrderTaxResult $taxes, ?TaxDecision ...$extra): string
    {
        $decisions = array_filter([...array_values($taxes->lines), $taxes->shipping, ...$extra]);
        $reasons = array_map(static fn (TaxDecision $tax) => trim((string) $tax->exemptionReason), $decisions);

        return implode("\n", array_unique(array_filter([
            $this->text($connection, 'invoice.notes', $order->lang),
            trim((string) $taxes->document->notesAppend),
            ...$reasons,
        ], static fn ($text) => $text !== null && $text !== '')));
    }

    private function template(OrderSnapshot $order, Connection $connection): ?string
    {
        $keys = [];

        foreach ($this->languages($order->lang, $connection) as $lang) {
            array_push($keys, $lang . '|invoice', $lang);
        }

        $template = $this->mappings->first(MappingDomains::TEMPLATE, [...$keys, '*'], $connection)['value'] ?? null;

        return is_scalar($template) && (string) $template !== '' ? (string) $template : null;
    }

    /** @return list<array{api_name: string, value: string}> */
    private function customFields(OrderSnapshot $order, Connection $connection, ?string $operationKey): array
    {
        $fields = [];

        foreach ((array) $this->setting($connection, 'invoice.custom_fields', []) as $name => $template) {
            if (is_string($name) && is_string($template) && ($value = $this->fill($order, $template)) !== '') {
                $fields[$name] = $value;
            }
        }

        $dedupe = $this->setting($connection, 'dedupe.custom_field_api_name');

        if (is_string($dedupe) && $dedupe !== '' && $operationKey !== null) {
            $fields[$dedupe] = $operationKey;
        }

        return array_map(static fn (string $name, string $value) => ['api_name' => $name, 'value' => $value], array_keys($fields), $fields);
    }

    /** `{reference}` of an order the shop gave no business number is its id, so the reference is never empty. */
    private function fill(OrderSnapshot $order, string $template): string
    {
        return trim(strtr($template, [
            '{reference}' => trim((string) $order->reference) !== '' ? trim((string) $order->reference) : $order->localId,
            '{order_id}' => $order->localId,
            '{domain}' => (string) $order->domain,
            '{payment_method}' => (string) $order->paymentMethod?->code,
        ]));
    }

    private static function describe(string $template, OrderLine $line): string
    {
        // The kernel order line carries no option texts yet.
        return trim(strtr($template, ['{sku}' => (string) ItemResolver::sku($line), '{title}' => $line->name, '{options}' => '']));
    }

    /** A text setting by the order's language, then `invoice.default_lang`. */
    private function text(Connection $connection, string $key, ?string $lang): ?string
    {
        $texts = $this->setting($connection, $key, []);

        foreach (is_array($texts) ? $this->languages($lang, $connection) : [] as $candidate) {
            if (is_string($texts[$candidate] ?? null) && trim($texts[$candidate]) !== '') {
                return trim($texts[$candidate]);
            }
        }

        return null;
    }

    /** @return list<string> */
    private function languages(?string $lang, Connection $connection): array
    {
        $lang = trim((string) $lang);

        return array_values(array_unique(array_filter([$lang, strtolower(substr($lang, 0, 2)), (string) $this->setting($connection, 'invoice.default_lang', 'en')],
            static fn (string $l) => $l !== '')));
    }

    /** @param array<string, mixed> $payload */
    private function hook(array $payload, OrderSnapshot $order, Connection $connection): array
    {
        $events = $this->events === null ? null : ($this->events)();

        if ($events === null) {
            return $payload;
        }

        $changed = $payload;

        try {
            $events->dispatch(self::PAYLOAD_EVENT, [&$changed, $order, $connection]);
        } catch (\Throwable $e) {
            // Only the class: the message of a listener may carry personal data.
            throw new ValidationException(ValidationException::PAYLOAD_HOOK, 'A listener of ' . self::PAYLOAD_EVENT . ' failed (' . $e::class . ').');
        }

        foreach (self::PROTECTED as $field) {
            if (!is_array($changed) || ($changed[$field] ?? null) !== $payload[$field]) {
                throw new ValidationException(ValidationException::PAYLOAD_HOOK, 'A listener of ' . self::PAYLOAD_EVENT . " changed {$field}.", ['field' => $field]);
            }
        }

        return $changed;
    }

    private static function name(string $name): string
    {
        return mb_substr(trim($name), 0, self::MAX_NAME);
    }

    private static function priceMode(OrderSnapshot $order, string $line, bool $inclusive): ValidationException
    {
        return new ValidationException(ValidationException::PRICE_MODE, 'The invoice needs prices ' . ($inclusive ? 'with' : 'without') . ' tax and the shop stored only the other ones.', [
            'order' => $order->localId,
            'line' => $line,
        ]);
    }

    private function setting(Connection $connection, string $key, mixed $default = null): mixed
    {
        return Settings::get($connection, $this->package, $key, $default);
    }
}
