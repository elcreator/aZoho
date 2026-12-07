<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Exceptions;

/**
 * A write was sent and its answer was lost (a timeout, a dropped connection, an unreadable
 * success) or was a 5xx, which a gateway may give after Zoho applied it. Zoho may have applied it, so the client never sends it again: the next attempt goes
 * through the kernel OperationRunner, which looks the document up first (§21.3).
 *
 * Deliberately not a TransientException, so no generic transient retry re-sends the write.
 */
final class InDoubtException extends AZohoException
{
    public const CODE = 'azoho.http.in_doubt';

    /**
     * @param array<string, mixed> $context
     * @param \DateTimeImmutable|null $retryAt Zoho's Retry-After, when the answer carried one
     */
    public function __construct(string $message, public readonly ?int $httpStatus = null, array $context = [], public readonly ?\DateTimeImmutable $retryAt = null)
    {
        parent::__construct(self::CODE, $message, true, $context + array_filter([
            'http_status' => $httpStatus,
            'retry_at' => $retryAt?->format(DATE_ATOM),
        ], static fn ($v) => $v !== null));
    }
}
