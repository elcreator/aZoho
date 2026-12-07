<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Exceptions;

/** Zoho refused the credentials. Deliveries wait for a reconnect instead of spending attempts. */
final class ZohoAuthException extends AZohoException
{
    /** Zoho answered 401 again after one token refresh. */
    public const TOKEN_REJECTED = 'azoho.auth.token_rejected';

    /** Zoho refused the refresh token (revoked, expired or another client): the account must be reconnected. */
    public const REAUTH = 'azoho.auth.reauth_required';

    /** The connection is not connected now (pending, needs reauth, paused or disabled), or holds no tokens. */
    public const NOT_CONNECTED = 'azoho.auth.not_connected';

    /** @param array<string, mixed> $context */
    public function __construct(string $errorCode, string $message, array $context = [])
    {
        parent::__construct($errorCode, $message, false, $context);
    }
}
