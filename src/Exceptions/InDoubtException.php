<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Exceptions;

/**
 * A write was sent and its answer was lost (a timeout, a dropped connection, an unreadable
 * success). Zoho may have applied it, so the client never sends it again: the next attempt goes
 * through the kernel OperationRunner, which looks the document up first (§21.3).
 *
 * Deliberately not a TransientException, so no generic transient retry re-sends the write.
 */
final class InDoubtException extends AZohoException
{
    public const CODE = 'azoho.http.in_doubt';

    /** @param array<string, mixed> $context */
    public function __construct(string $message, public readonly ?int $httpStatus = null, array $context = [])
    {
        parent::__construct(self::CODE, $message, true, $context + array_filter(['http_status' => $httpStatus], static fn ($v) => $v !== null));
    }
}
