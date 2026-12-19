<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Exceptions;

/** The connection cannot be used as configured; raised before any request is sent. */
final class ConfigurationException extends AZohoException
{
    public const DATA_CENTRE = 'azoho.config.data_centre';
    public const API_DOMAIN = 'azoho.config.api_domain';
    public const ORGANIZATION = 'azoho.org.not_selected';

    /** No aFina order source is bound, so there are no orders to read. */
    public const ORDER_SOURCE = 'azoho.config.order_source';

    /** `fx.source=fixed` without a usable `fx.fixed_rates` entry of the currency (§14.7). */
    public const FX_RATE = 'azoho.fx.rate_missing';

    /** `refund.partial_mode` is not `manual` or `single_line`. */
    public const REFUND_MODE = 'azoho.config.refund_partial_mode';

    /** `cancel.draft` or `cancel.unpaid` is not `void` or `manual`. */
    public const CANCEL_MODE = 'azoho.config.cancel_mode';

    /** @param array<string, mixed> $context */
    public function __construct(string $errorCode, string $message, array $context = [])
    {
        parent::__construct($errorCode, $message, false, $context);
    }
}
