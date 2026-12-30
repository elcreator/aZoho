<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Exceptions;

/** Idempotency or identity conflicts (§23) that need a manual decision. */
final class ConflictException extends AZohoException
{
    /** The kernel holds another request under the same idempotency key. */
    public const REQUEST_CHANGED = 'azoho.operation.request_changed';

    /** Another Zoho record is bound already. An aFina before 0.1.86 does not tell why it refused, so there it may be any reason. */
    public const REFERENCE = 'azoho.reference.conflict';

    /** The data subject was erased in aFina: nothing is linked again, so the export stops. */
    public const ERASED = 'azoho.reference.erased';

    /** aFina takes no such link, e.g. one without an id. */
    public const REFERENCE_INVALID = 'azoho.reference.invalid';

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
