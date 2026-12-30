<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Exceptions;

/** Zoho or aZoho refused the data; retrying the same request cannot help. */
final class ValidationException extends AZohoException
{
    /** A Zoho 4xx whose code is mapped as a validation error; the Zoho code is in the context. */
    public const ZOHO = 'azoho.zoho.validation';

    /** A mapping scope is larger than one kernel list (KR-4: no domain filter, no cursor). */
    public const TOO_MANY_MAPPINGS = 'azoho.mappings.too_many';

    /** A mappings file is not valid (format, version, connection, domain or value). */
    public const MAPPINGS_FILE = 'azoho.mappings.invalid';

    /** `tax.line_data_mode=verify`: the shop's line rate differs from the mapped Zoho tax (§13.4). */
    public const TAX_RATE_MISMATCH = 'azoho.tax.rate_mismatch';

    /** The lines and shipping do not add up to the order total (§14.3); the context holds both. */
    public const COST_MISMATCH = 'azoho.invoice.cost_mismatch';

    /** The document is net and the line price gross, or the other way round, and the shop gave only one. */
    public const PRICE_MODE = 'azoho.invoice.price_mode';

    /** `invoice.reference_template` or `invoice.number_template` gives an empty text for the order. */
    public const REFERENCE_MISSING = 'azoho.invoice.reference_missing';

    /** The captured money is in another currency than the invoice; aZoho never converts it (§16.2). */
    public const PAYMENT_CURRENCY = 'azoho.payment.currency_mismatch';

    /** The refunded money is in another currency than the invoice. */
    public const REFUND_CURRENCY = 'azoho.refund.currency_mismatch';

    /** The shop has no such order, or it comes from another source. */
    public const ORDER_NOT_FOUND = 'azoho.order.not_found';

    /** No cancellation of the order waits that could void its invoice, or the order is not cancelled. */
    public const VOID_NOT_WAITING = 'azoho.order.void_not_waiting';

    /** The order has no open invoice that differs from it, so there is nothing to accept. */
    public const DIFFERENCE_NONE = 'azoho.difference.none';

    /** The invoice has another currency in Zoho than the order, so their amounts say nothing beside each other. */
    public const DIFFERENCE_CURRENCY = 'azoho.difference.currency';

    /** The order or its invoice is not the one whose difference a person was shown. */
    public const DIFFERENCE_CHANGED = 'azoho.difference.changed';

    /** An action a person has to give a reason for came without one. */
    public const REASON_MISSING = 'azoho.order.reason_missing';

    /** A refund task without a credit note found in Zoho, or one approved before, cannot be approved. */
    public const TASK_NOT_APPROVABLE = 'azoho.refund.task_not_approvable';

    /** Only a refund task that waits for its credit note, or whose credit note differs, can be dismissed. */
    public const TASK_NOT_DISMISSIBLE = 'azoho.refund.task_not_dismissible';

    /** An agent or a command tried to dismiss a refund task; only a signed-in person may. */
    public const TASK_PEOPLE_ONLY = 'azoho.refund.task_people_only';

    /** Refunds can be queued for the accountant only while `refund.export` is `accountant`. */
    public const NOT_ACCOUNTANT = 'azoho.refund.not_accountant';

    /** A listener of `aZoho.InvoicePayload` failed or changed a field it must not. */
    public const PAYLOAD_HOOK = 'azoho.invoice.payload_hook';

    /** @param array<string, mixed> $context */
    public function __construct(string $errorCode, string $message, array $context = [])
    {
        parent::__construct($errorCode, $message, false, $context);
    }
}
