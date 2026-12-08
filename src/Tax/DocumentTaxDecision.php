<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Tax;

/** The document-level tax fields of one Zoho document (§13.2). */
final readonly class DocumentTaxDecision
{
    /**
     * @param bool $pricesIncludeTax becomes `is_inclusive_tax`
     * @param string|null $vatTreatment document-level vat_treatment (edition-specific)
     * @param string|null $placeOfSupply ISO2 or an edition-specific code
     * @param string|null $taxExemptionId document-level exemption, if any
     * @param string|null $notesAppend e.g. "Reverse charge" wording, appended to the notes
     * @param array<string, string> $contactFields e.g. ['vat_reg_no' => 'SK…', 'country_code' => 'SK']
     */
    public function __construct(
        public bool $pricesIncludeTax,
        public ?string $vatTreatment,
        public ?string $taxTreatment,
        public ?string $placeOfSupply,
        public ?string $taxExemptionId,
        public ?string $notesAppend,
        public array $contactFields,
        public string $mappingKey,
        public string $decidedBy,
    ) {
    }
}
