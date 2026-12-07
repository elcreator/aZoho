<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Exceptions;

/** Zoho refused the credentials. Deliveries wait for a reconnect instead of spending attempts. */
final class ZohoAuthException extends AZohoException
{
    /** Zoho answered 401 again after one token refresh. */
    public const TOKEN_REJECTED = 'azoho.auth.token_rejected';

    /** @param array<string, mixed> $context */
    public function __construct(string $errorCode, string $message, array $context = [])
    {
        parent::__construct($errorCode, $message, false, $context);
    }
}
