<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Exceptions;

/** The policy matrix forbids the change; it needs a manual decision. */
final class PolicyException extends AZohoException
{
    /** A Zoho answer mapped as a refusal on policy grounds, such as a locked period. */
    public const ZOHO = 'azoho.zoho.policy';

    /** The invoice of a payment is still a draft, and aZoho may not mark it as sent. */
    public const PAYMENT_ON_DRAFT = 'azoho.policy.payment_on_draft';

    /** The invoice of a payment is void or deleted in Zoho. */
    public const PAYMENT_ON_VOID = 'azoho.policy.payment_on_void';

    /** The invoices of a payment are paid already, or the excess may not be recorded (`payments.on_overpayment=park`). */
    public const OVERPAYMENT = 'azoho.policy.overpayment';

    /** One payment covers orders of several customers or connections, or invoices at different exchange rates; splitting it is the accountant's decision. */
    public const SPLIT_PAYMENT = 'azoho.policy.split_payment';

    /** A payment in a foreign currency goes at the rate of its invoice, and Zoho did not tell that rate. */
    public const PAYMENT_RATE = 'azoho.policy.payment_rate';

    /** @param array<string, mixed> $context */
    public function __construct(string $errorCode, string $message, array $context = [])
    {
        parent::__construct($errorCode, $message, false, $context);
    }
}
