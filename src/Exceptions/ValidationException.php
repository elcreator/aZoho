<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Exceptions;

/** Zoho or aZoho refused the data; retrying the same request cannot help. */
final class ValidationException extends AZohoException
{
    /** A Zoho 4xx whose code is mapped as a validation error; the Zoho code is in the context. */
    public const ZOHO = 'azoho.zoho.validation';

    /** A mapping scope is larger than one kernel list (KR-4: no domain filter, no cursor). */
    public const TOO_MANY_MAPPINGS = 'azoho.mappings.too_many';

    /** A mappings file is not valid (format, version, connection, domain or value). */
    public const MAPPINGS_FILE = 'azoho.mappings.invalid';

    /** `tax.line_data_mode=verify`: the shop's line rate differs from the mapped Zoho tax (§13.4). */
    public const TAX_RATE_MISMATCH = 'azoho.tax.rate_mismatch';

    /** @param array<string, mixed> $context */
    public function __construct(string $errorCode, string $message, array $context = [])
    {
        parent::__construct($errorCode, $message, false, $context);
    }
}
