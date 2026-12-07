<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Exceptions;

use Elcreator\aZoho\Support\Lang;
use Elcreator\aZoho\Support\Redactor;

/**
 * Base of every aZoho error. `errorCode` is stable (`azoho.*`); the message and the context
 * are redacted on construction, so both are safe for logs, the delivery error and the UI.
 * The operator-facing text comes from `aZoho::global.error_{code with dots as underscores}`.
 *
 * No exception keeps the transport exception as `previous`: it carries the request, with its
 * Authorization header and query string.
 */
abstract class AZohoException extends \RuntimeException
{
    /** @var array<string, mixed> */
    public readonly array $context;

    /** @param array<string, mixed> $context */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly bool $retryable,
        array $context = [],
    ) {
        parent::__construct(Redactor::text($message));
        $this->context = Redactor::tree($context);
    }

    public function messageKey(): string
    {
        return Lang::PREFIX . 'error_' . str_replace('.', '_', $this->errorCode);
    }

    public function userMessage(): string
    {
        return Lang::get($this->messageKey());
    }

    /** `AZOHO_RATE_MINUTE: message`, the form the kernel reads its `error_code` column from. */
    public function deliveryReason(): string
    {
        return strtoupper(str_replace('.', '_', $this->errorCode)) . ': ' . $this->getMessage();
    }
}
