<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Exceptions;

/** Connecting a Zoho account was refused (§7). Nothing is retried: the manager starts again. */
final class OAuthException extends AZohoException
{
    /** The callback's state is malformed or unknown. */
    public const STATE_INVALID = 'azoho.oauth.state_invalid';

    /** The state was used already, e.g. a reload of the callback page. */
    public const STATE_CONSUMED = 'azoho.oauth.state_consumed';

    public const STATE_EXPIRED = 'azoho.oauth.state_expired';

    /** A manager other than the one who started the flow came back with it. */
    public const USER_MISMATCH = 'azoho.oauth.user_mismatch';

    /** The `accounts-server` of the callback is not a Zoho accounts host. */
    public const ACCOUNTS_HOST = 'azoho.oauth.accounts_host';

    /** The Zoho user declined, or Zoho answered the consent with an error. */
    public const ACCESS_DENIED = 'azoho.oauth.access_denied';

    /** Zoho refused the grant code (wrong, expired, used, or another client or data centre). */
    public const CODE_REJECTED = 'azoho.oauth.code_rejected';

    /** Neither the connection nor the environment holds an OAuth client id and secret. */
    public const CLIENT_MISSING = 'azoho.oauth.client_missing';

    /** Zoho granted fewer scopes than aZoho needs; the connection waits for a new consent. */
    public const SCOPE_MISSING = 'azoho.oauth.scope_missing';

    /** @param array<string, mixed> $context */
    public function __construct(string $errorCode, string $message, array $context = [])
    {
        parent::__construct($errorCode, $message, false, $context);
    }
}
