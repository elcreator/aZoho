<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Exceptions;

/** The policy matrix forbids the change; it needs a manual decision. */
final class PolicyException extends AZohoException
{
    /** A Zoho answer mapped as a refusal on policy grounds, such as a locked period. */
    public const ZOHO = 'azoho.zoho.policy';

    /** @param array<string, mixed> $context */
    public function __construct(string $errorCode, string $message, array $context = [])
    {
        parent::__construct($errorCode, $message, false, $context);
    }
}
