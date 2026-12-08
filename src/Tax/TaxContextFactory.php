<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Tax;

use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\Money;
use Elcreator\aZoho\Contacts\Countries;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\ConfigurationException;
use Elcreator\aZoho\Exceptions\MappingException;
use Elcreator\aZoho\Items\ItemResolver;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Mappings\Mappings;
use Elcreator\aZoho\Support\Settings;

/**
 * Builds the TaxContexts of one order from the kernel snapshot (aFina K40): customer facts once,
 * then the document, each line and the shipping. Line tax facts (rate, code, net, gross) are
 * copied from the snapshot as the shop stored them; aZoho computes none.
 *
 * - countries: billing through `Countries` (§11.4); ship-to from the snapshot's `shipping.country`
 *   (or `recipient_country`), null when nothing is delivered;
 * - tax class: `azoho.tax_class` `sku:{effective SKU}` → `product:{id}` → `default`, else none;
 * - line kind: SERVICE for a service item (not shipped, or a service product type), else PRODUCT;
 *   shipping is SHIPPING.
 */
final class TaxContextFactory
{
    public const LOCAL_ORDER = 'commerce.order';
    public const LOCAL_LINE = 'commerce.order_line';
    public const LOCAL_SHIPPING = 'commerce.order_shipping';

    private readonly CustomerKindClassifier $classifier;

    /** @param array<string, mixed> $package `cms.settings.aZoho` */
    public function __construct(private readonly Mappings $mappings, private readonly array $package, ?CustomerKindClassifier $classifier = null)
    {
        $this->classifier = $classifier ?? new CustomerKindClassifier($package);
    }

    /**
     * @param \DateTimeImmutable|null $taxPoint the document's tax point; the order date by default
     * @param (\Closure(TaxContext): bool)|null $inclusive decides `prices_include_tax` from the document context
     *        (OrderTaxes passes the resolved document decision); line and shipping amounts are then net or gross
     *        by that decision. Without it, by the shop's flag.
     * @return array{document: TaxContext, lines: array<string, TaxContext>, shipping: ?TaxContext}
     * @throws AZohoException ConfigurationException ORGANIZATION, MappingException COUNTRY, TaxMappingException UNMAPPED
     */
    public function forOrder(OrderSnapshot $order, Connection $connection, DocumentType $type = DocumentType::INVOICE, ?\DateTimeImmutable $taxPoint = null, ?\Closure $inclusive = null): array
    {
        $classes = [];

        foreach ($order->lines as $line) {
            $classes[$line->lineKey] = $this->taxClass($line, $connection);
        }

        $shipTo = $this->shipTo($order, $connection);

        if ($shipTo instanceof MappingException) {
            // The document and shipping have no class of their own: they take the `default` row's class.
            $default = $this->mappings->exact(MappingDomains::TAX_CLASS, 'default', $connection->id(), $connection->environment());

            if ($this->readsShipTo($connection, [is_string($default) ? trim($default) : null, ...array_values($classes)])) {
                throw $shipTo;
            }

            $shipTo = null;
        }

        $base = $this->base($order, $connection, $type, $taxPoint, $shipTo);
        $orderInclusive = $order->totals?->pricesIncludeTax;
        $default = (bool) $this->setting($connection, 'prices_include_tax', true);
        $document = new TaxContext(...$base + [
            'lineKind' => LineKind::PRODUCT,
            'taxClass' => null,
            'sku' => null,
            'productId' => null,
            'amount' => $order->total->toDecimalString(),
            'localType' => self::LOCAL_ORDER,
            'localId' => $order->localId,
            'lineTaxData' => $orderInclusive === null ? null : ['prices_include_tax' => $orderInclusive],
        ]);
        $decided = $inclusive === null ? null : (bool) $inclusive($document);
        $lines = [];

        foreach ($order->lines as $line) {
            $lines[$line->lineKey] = $this->line($order, $line, $classes[$line->lineKey], $connection, $base, $decided ?? $line->pricesIncludeTax ?? $orderInclusive ?? $default);
        }

        return ['document' => $document, 'lines' => $lines, 'shipping' => $this->shipping($order, $base, $decided ?? $orderInclusive ?? $default)];
    }

    /** The `azoho.tax_class` of a line, or null when no row names one. */
    public function taxClass(OrderLine $line, Connection $connection): ?string
    {
        $sku = ItemResolver::sku($line);
        $keys = array_filter([$sku !== null ? 'sku:' . $sku : null, $line->productId > 0 ? 'product:' . $line->productId : null, 'default']);

        foreach ($keys as $key) {
            $class = $this->mappings->exact(MappingDomains::TAX_CLASS, $key, $connection->id(), $connection->environment());

            if (is_string($class) && trim($class) !== '') {
                return trim($class);
            }
        }

        return null;
    }

    /** @return array<string, mixed> TaxContext arguments shared by every context of the order */
    private function base(OrderSnapshot $order, Connection $connection, DocumentType $type, ?\DateTimeImmutable $taxPoint, ?string $shipTo): array
    {
        $orgCountry = $connection->config()['organization']['country_code'] ?? null;

        if (!is_string($orgCountry) || !Countries::isIso2(strtoupper($orgCountry))) {
            throw new ConfigurationException(ConfigurationException::ORGANIZATION, 'The connection has no organization country; select the organization and refresh its metadata.');
        }

        $orgCountry = strtoupper($orgCountry);
        $countries = $this->countries($connection);
        $address = $order->billingAddress;
        $customerCountry = $address === null ? null : $countries->resolve($address->country, $address->countryText, $connection, $order->domain, $order->lang);
        $taxId = CustomerKindClassifier::normalizeTaxId($order->customer?->vatId);
        $validated = $this->classifier->validated($order, $connection);

        return [
            'connectionKey' => $connection->accountKey(),
            'orgCountry' => $orgCountry,
            'documentType' => $type,
            'customerKind' => $this->classifier->classify($connection, $orgCountry, $customerCountry ?? '', $taxId, $validated),
            'customerCountry' => $customerCountry ?? '',
            'shipToCountry' => $shipTo,
            'customerTaxId' => $taxId,
            'customerTaxIdValidated' => $validated,
            'currency' => strtoupper($order->currency),
            'taxPointDate' => $taxPoint ?? new \DateTimeImmutable($order->createdAt),
            'extra' => ['connection_id' => $connection->id(), 'environment' => $connection->environment(), 'order_reference' => $order->reference],
        ];
    }

    /** @param array<string, mixed> $base */
    private function line(OrderSnapshot $order, OrderLine $line, ?string $class, Connection $connection, array $base, bool $inclusive): TaxContext
    {
        $data = array_filter([
            'tax_rate' => is_numeric($line->taxRate) ? (float) $line->taxRate : null,
            'tax_code' => $line->taxCode !== null && trim($line->taxCode) !== '' ? trim($line->taxCode) : null,
            'net' => $line->taxNet?->toDecimalString(),
            'gross' => $line->taxGross?->toDecimalString(),
            'tax_amount' => $line->taxAmount?->toDecimalString(),
            'prices_include_tax' => $line->pricesIncludeTax,
        ], static fn ($v) => $v !== null);

        return new TaxContext(...$base + [
            'lineKind' => $this->service($line, $class, $connection) ? LineKind::SERVICE : LineKind::PRODUCT,
            'taxClass' => $class,
            'sku' => ItemResolver::sku($line),
            'productId' => $line->productId > 0 ? (string) $line->productId : null,
            'amount' => (($inclusive ? $line->taxGross : $line->taxNet) ?? $line->lineTotal)->toDecimalString(),
            'localType' => self::LOCAL_LINE,
            'localId' => $order->localId . '/' . $line->lineKey,
            'lineTaxData' => $data === [] ? null : $data,
        ]);
    }

    /**
     * The line's item is a service (§14.3): the line is not shipped, or its product type, chosen as
     * ItemResolver chooses it for a new item, is `service` or `digital_service`.
     */
    private function service(OrderLine $line, ?string $class, Connection $connection): bool
    {
        if (!$line->requiresShipping) {
            return true;
        }

        $byClass = $this->setting($connection, 'items.product_type_by_tax_class', []);
        $type = is_array($byClass) && $class !== null && is_string($byClass[$class] ?? null)
            ? $byClass[$class]
            : $this->setting($connection, 'items.product_type_default', 'goods');

        return in_array($type, ['service', 'digital_service'], true);
    }

    /**
     * The shipping context when something is delivered at a cost: the snapshot totals' shipping
     * amounts and rate, else the flat `shipping.cost`.
     *
     * @param array<string, mixed> $base
     */
    private function shipping(OrderSnapshot $order, array $base, bool $inclusive): ?TaxContext
    {
        $totals = $order->totals;
        $money = $inclusive ? ($totals?->shippingGross ?? $totals?->shippingNet) : ($totals?->shippingNet ?? $totals?->shippingGross);
        $cost = $order->shipping['cost'] ?? null;
        $amount = $money instanceof Money ? ($money->amount_minor > 0 ? $money->toDecimalString() : null)
            : (is_numeric($cost) && (float) $cost > 0 ? (string) $cost : null);

        if ($order->deliveryRequired === false || $amount === null) {
            return null;
        }

        $data = array_filter([
            'tax_rate' => is_numeric($totals?->shippingTaxRate) ? (float) $totals->shippingTaxRate : null,
            'net' => $totals?->shippingNet?->toDecimalString(),
            'gross' => $totals?->shippingGross?->toDecimalString(),
            'prices_include_tax' => $totals?->pricesIncludeTax,
        ], static fn ($v) => $v !== null);

        return new TaxContext(...$base + [
            'lineKind' => LineKind::SHIPPING,
            'taxClass' => null,
            'sku' => null,
            'productId' => null,
            'amount' => $amount,
            'localType' => self::LOCAL_SHIPPING,
            'localId' => $order->localId,
            'lineTaxData' => $data === [] ? null : $data,
        ]);
    }

    /**
     * The delivery country, null when there is none, or the error of an unmappable one: that stops
     * the order only when a context of the order reads it (see readsShipTo()).
     */
    private function shipTo(OrderSnapshot $order, Connection $connection): string|MappingException|null
    {
        $text = $order->shipping['country'] ?? $order->shipping['recipient_country'] ?? null;

        if ($order->deliveryRequired === false || !is_scalar($text) || trim((string) $text) === '') {
            return null;
        }

        try {
            return $this->countries($connection)->resolve(null, (string) $text, $connection, $order->domain, $order->lang);
        } catch (MappingException $e) {
            return $e;
        }
    }

    /**
     * Whether `tax.country_strategy` takes the delivery country for any of these tax classes, the way
     * MappedTaxResolver::taxCountry() picks the strategy (a class missing from the map: its `default`).
     *
     * @param list<string|null> $classes
     */
    private function readsShipTo(Connection $connection, array $classes): bool
    {
        $strategy = $this->setting($connection, 'tax.country_strategy', 'org_country');

        if ($strategy !== 'per_tax_class') {
            return $strategy === 'ship_to_then_billing';
        }

        $byClass = $this->setting($connection, 'tax.country_strategy_by_class', []);
        $byClass = is_array($byClass) ? $byClass : [];

        foreach ($classes as $class) {
            if (($byClass[$class === null || $class === '' ? 'default' : $class] ?? $byClass['default'] ?? null) === 'ship_to_then_billing') {
                return true;
            }
        }

        return false;
    }

    private function countries(Connection $connection): Countries
    {
        $strategy = (string) $this->setting($connection, 'country.fallback_strategy', 'fail');

        return new Countries($this->mappings, in_array($strategy, Countries::STRATEGIES, true) ? $strategy : 'fail');
    }

    private function setting(Connection $connection, string $key, mixed $default = null): mixed
    {
        return Settings::get($connection, $this->package, $key, $default);
    }
}
