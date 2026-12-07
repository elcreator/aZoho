<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Exceptions;

/** Idempotency or identity conflicts (§23) that need a manual decision. */
final class ConflictException extends AZohoException
{
    /** The kernel holds another request under the same idempotency key. */
    public const REQUEST_CHANGED = 'azoho.operation.request_changed';

    /** The kernel refused the external reference: another Zoho record is bound, or the subject was erased. */
    public const REFERENCE = 'azoho.reference.conflict';

    /** @param array<string, mixed> $context */
    public function __construct(string $errorCode, string $message, array $context = [])
    {
        parent::__construct($errorCode, $message, false, $context);
    }
}
