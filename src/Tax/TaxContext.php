<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Tax;

/**
 * The facts of one tax question (§13.2): aZoho collects them, the bound TaxResolverInterface
 * decides. Built by TaxContextFactory from the kernel order snapshot.
 *
 * `connectionKey` is the aZoho connection key; keys repeat across environments, so `extra`
 * carries `connection_id` and `environment` of the kernel connection. A document-level call
 * has `taxClass` null and `lineKind` PRODUCT, which `resolveDocument()` does not read.
 */
final readonly class TaxContext
{
    /**
     * @param string $orgCountry ISO2 from the organization
     * @param string $customerCountry ISO2 of the billing address, '' when the order has none
     * @param string|null $shipToCountry ISO2, or null (services, no shipping)
     * @param string|null $customerTaxId VAT id as entered, normalized (no spaces, uppercase)
     * @param bool $customerTaxIdValidated from the configured flag (§13.6), never computed by aZoho
     * @param string|null $taxClass from `azoho.tax_class`, null for document-level calls and shipping
     * @param string $currency ISO3
     * @param string $amount decimal string, line gross or net per prices_include_tax
     * @param array{tax_rate?: float, tax_code?: string, net?: string, gross?: string, tax_amount?: string, prices_include_tax?: bool}|null $lineTaxData
     *        line tax facts from the commerce snapshot when present; data only, never computed by aZoho
     * @param array<string, mixed> $extra provider/project-specific facts, passed through
     */
    public function __construct(
        public string $connectionKey,
        public string $orgCountry,
        public DocumentType $documentType,
        public CustomerKind $customerKind,
        public string $customerCountry,
        public ?string $shipToCountry,
        public ?string $customerTaxId,
        public bool $customerTaxIdValidated,
        public LineKind $lineKind,
        public ?string $taxClass,
        public ?string $sku,
        public ?string $productId,
        public string $currency,
        public string $amount,
        public \DateTimeImmutable $taxPointDate,
        public string $localType,
        public string $localId,
        public ?array $lineTaxData = null,
        public array $extra = [],
    ) {
    }
}
