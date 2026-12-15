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

    /** Zoho already has a document with the number the shop gave (`invoice.numbering=evo`). */
    public const DUPLICATE_NUMBER = 'azoho.zoho.duplicate_number';

    /** After a lost answer Zoho holds several documents that could be the one sent (§21.3). */
    public const AMBIGUOUS = 'azoho.operation.in_doubt_ambiguous';

    /** @param array<string, mixed> $context */
    public function __construct(string $errorCode, string $message, array $context = [])
    {
        parent::__construct($errorCode, $message, false, $context);
    }
}
