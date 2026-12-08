<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Tax;

/** The checked tax decisions of one order document, with the contexts they were made from. */
final readonly class OrderTaxResult
{
    /**
     * @param array<string, TaxDecision> $lines by order line key
     * @param array<string, TaxContext> $lineContexts by order line key
     */
    public function __construct(
        public DocumentTaxDecision $document,
        public TaxContext $documentContext,
        public array $lines,
        public array $lineContexts,
        public ?TaxDecision $shipping = null,
        public ?TaxContext $shippingContext = null,
    ) {
    }

    public function customerKind(): CustomerKind
    {
        return $this->documentContext->customerKind;
    }

    /** The line's `azoho.tax_class`, for `ItemResolver` (`items.product_type_by_tax_class`). */
    public function taxClass(string $lineKey): ?string
    {
        return ($this->lineContexts[$lineKey] ?? null)?->taxClass;
    }
}
