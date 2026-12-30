<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Exceptions;

/**
 * A failure a later attempt may not repeat: a 5xx, a network failure before the request was
 * sent, a read that timed out, an unreadable answer, a Zoho error code aZoho does not
 * know, or a link in aFina that other workers are changing.
 * Never thrown for a write that may have reached Zoho: that is InDoubtException.
 */
final class TransientException extends AZohoException
{
    public const TIMEOUT = 'azoho.http.timeout';
    public const SERVER = 'azoho.http.5xx';
    public const NETWORK = 'azoho.http.network';
    public const INVALID_RESPONSE = 'azoho.http.invalid_response';
    public const UNKNOWN = 'azoho.zoho.unknown';

    /** Zoho Accounts issued no token now (its rate limit or an error it does not explain). */
    public const OAUTH = 'azoho.oauth.unavailable';

    /** Other workers kept changing the link between a shop record and its Zoho record in aFina. */
    public const REFERENCE_BUSY = 'azoho.reference.busy';

    /** @param array<string, mixed> $context */
    public function __construct(
        string $errorCode,
        string $message,
        public readonly ?int $httpStatus = null,
        public readonly ?\DateTimeImmutable $retryAt = null,
        array $context = [],
    ) {
        parent::__construct($errorCode, $message, true, $context + array_filter([
            'http_status' => $httpStatus,
            'retry_at' => $retryAt?->format(DATE_ATOM),
        ], static fn ($v) => $v !== null));
    }
}
