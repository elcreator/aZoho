<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Exceptions;

/** A manager action that the connection's current state or input does not allow (§6, §8, §27). */
final class ConnectionStateException extends AZohoException
{
    public const NOT_FOUND = 'azoho.connection.not_found';

    /** The input of a create or update is not valid; `context.field` names the field. */
    public const INVALID = 'azoho.connection.invalid';

    public const DUPLICATE_KEY = 'azoho.connection.duplicate_key';

    /** Another connection already uses this organization in this data centre (§6.6). */
    public const DUPLICATE_ORG = 'azoho.connection.duplicate_org';

    /** The connection has Zoho documents of its organization; another one needs a new connection (§7.5). */
    public const ORG_CHANGE_FORBIDDEN = 'azoho.connection.org_change_forbidden';

    /** A reconnect whose Zoho login cannot reach the organization the connection has documents in. */
    public const ORG_UNREACHABLE = 'azoho.connection.org_unreachable';

    /** The organization is not among those of the connected Zoho login. */
    public const ORG_UNKNOWN = 'azoho.org.unknown';

    /** Someone else changed the connection's settings meanwhile; reload and try again. */
    public const CONFLICT = 'azoho.connection.conflict';

    /** The manager lacks the aZoho permission for the action. */
    public const FORBIDDEN = 'azoho.access.forbidden';

    /** @param array<string, mixed> $context */
    public function __construct(string $errorCode, string $message, array $context = [])
    {
        parent::__construct($errorCode, $message, false, $context);
    }
}
