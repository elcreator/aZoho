<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Tax;

/** The customer kind of the `azoho.tax` key (§13.2), set by `CustomerKindClassifier` from configuration. */
enum CustomerKind: string
{
    case B2C = 'b2c';
    // Customer country == org country, VAT id present (and validated if required).
    case B2B_DOMESTIC = 'b2b_domestic';
    // Another EU member state, VAT id present (and validated if required).
    case B2B_EU = 'b2b_eu';
    case B2B_NON_EU = 'b2b_non_eu';
}
