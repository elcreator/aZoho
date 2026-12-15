<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Exceptions;

/** Something that is expected to come by itself is not there yet (§23): the delivery is parked until then. */
final class DeferredException extends AZohoException
{
    /** A payment came before the invoice of its order (§16.5). */
    public const INVOICE_MISSING = 'azoho.payment.invoice_missing';

    /** @param array<string, mixed> $context */
    public function __construct(string $errorCode, string $message, array $context = [])
    {
        parent::__construct($errorCode, $message, true, $context);
    }
}
