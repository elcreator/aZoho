<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Exceptions;

/**
 * A tax decision aZoho needs is not configured or not usable (§13.2, §23). Like every mapping
 * error the delivery is parked until the mapping is fixed; the context names the mapping key.
 */
final class TaxMappingException extends MappingException
{
    /** No `azoho.tax` row (or tax setting) gives a decision for the facts. */
    public const UNMAPPED = 'azoho.tax.unmapped';

    /** The decision has neither a tax nor an exemption, or a 0 % tax lacks its reason. */
    public const INCOMPLETE = 'azoho.tax.incomplete_decision';

    /** The decision names a tax the fresh organization snapshot does not list. */
    public const UNKNOWN_TAX_ID = 'azoho.tax.unknown_tax_id';
}
