<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Tax;

/** The tax of one document line (§13.2). */
final readonly class TaxDecision
{
    /**
     * @param string|null $taxId Zoho tax_id or tax group id; null only with an exemption
     * @param string|null $taxExemptionId Zoho tax_exemption_id where the edition supports it
     * @param string|null $exemptionReason human text printed on the document (e.g. a legal reference)
     * @param string|null $taxTreatmentCode line-level tax_treatment_code where the edition needs it
     * @param string $mappingKey the mapping that matched, for audit, e.g. `azoho.tax[SK|*|b2c|*]`
     * @param string $decidedBy resolver class or name
     */
    public function __construct(
        public ?string $taxId,
        public ?string $taxExemptionId,
        public ?string $exemptionReason,
        public ?string $taxTreatmentCode,
        public string $mappingKey,
        public string $decidedBy,
    ) {
    }
}
