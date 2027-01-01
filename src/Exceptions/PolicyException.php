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

    /**
     * Zoho has the invoice under another customer than the order, or does not tell whose it is. Nothing is sent or paid
     * on it: the context has the `reason`, the `invoice_id` and the Zoho contacts `customer_id` and `expected`.
     */
    public const INVOICE_CUSTOMER = 'azoho.policy.invoice_customer';

    /** Zoho has the payment of a lost answer, but for another customer, amount or day or applied to the invoices in another way than it was sent. */
    public const PAYMENT_ALLOCATION = 'azoho.policy.payment_allocation';

    /** The invoices of a payment are paid already, or the excess may not be recorded (`payments.on_overpayment=park`). */
    public const OVERPAYMENT = 'azoho.policy.overpayment';

    /** One payment covers orders of several customers or connections, or invoices at different exchange rates; splitting it is the accountant's decision. */
    public const SPLIT_PAYMENT = 'azoho.policy.split_payment';

    /** A payment in a foreign currency goes at the rate of its invoice, and Zoho did not tell that rate. */
    public const PAYMENT_RATE = 'azoho.policy.payment_rate';

    /** A gift card paid and its treatment is not known: a person decides, and nothing of it goes to Zoho before. */
    public const VOUCHER_TREATMENT = 'azoho.policy.voucher_treatment';

    /** A gift card paid in another currency than the order has. aZoho converts nothing, so no decision about its treatment helps. */
    public const VOUCHER_CURRENCY = 'azoho.policy.voucher_currency';

    /** A promotional or single-purpose gift card was used after the invoice was issued, which aZoho never rewrites. */
    public const VOUCHER_INVOICED = 'azoho.policy.voucher_invoiced';

    /** The lines of a gift card cannot be told: it paid more than they cost, several taxes fit, or a tax rate is not known. */
    public const VOUCHER_UNPLACED = 'azoho.policy.voucher_unplaced';

    /** The invoice of a refunded order is still a draft: nothing was invoiced that a credit note could correct. */
    public const REFUND_ON_DRAFT = 'azoho.policy.refund_on_draft';

    /** The invoice of a refunded order is void in Zoho. */
    public const REFUND_ON_VOID = 'azoho.policy.refund_on_void';

    /** The invoice of a refunded order was deleted in Zoho. */
    public const REFUND_INVOICE_DELETED = 'azoho.policy.refund_invoice_deleted';

    /** A refund in a foreign currency goes at the rate of its invoice, and Zoho did not tell that rate. */
    public const REFUND_RATE = 'azoho.policy.refund_rate';

    /** Zoho shows less paid on the invoice than the shop returned or received, so paying it out would be made up. */
    public const REFUND_UNPAID = 'azoho.policy.refund_unpaid';

    /** One refund covers several orders and does not say how much of it is for each. */
    public const SPLIT_REFUND = 'azoho.policy.split_refund';

    /** The credit notes of an invoice together would be larger than the invoice. */
    public const CREDIT_EXCEEDS_INVOICE = 'azoho.policy.credit_exceeds_invoice';

    /** What Zoho shows as credited on the invoice does not fit the credit notes aZoho applied, so what is left cannot be told. */
    public const CREDITS_UNCLEAR = 'azoho.policy.credits_unclear';

    /** A part of the invoice is refunded without naming lines, and `refund.partial_mode` leaves that to the accountant (§17.2). */
    public const PARTIAL_REFUND = 'azoho.creditnote.partial_needs_decision';

    /** The lines a refund names are not told apart in the Zoho invoice, or do not add up to the refund. */
    public const CREDIT_LINES = 'azoho.creditnote.lines_mismatch';

    /** The invoice has net prices: the net amount of a partial refund would have to be computed. */
    public const CREDIT_NET_PRICES = 'azoho.creditnote.net_prices';

    /** The invoice holds an amount outside its lines, which a credit note is not known to take. */
    public const CREDIT_NOT_COPYABLE = 'azoho.creditnote.not_copyable';

    /** Zoho made the credit note with another total, currency or customer than the refund needs; it is not settled. */
    public const CREDIT_MISMATCH = 'azoho.creditnote.mismatch';

    /** Zoho keeps the credit note as a draft. */
    public const CREDIT_DRAFT = 'azoho.creditnote.draft';

    /** The credit note was voided, deleted or used in Zoho by someone else before it was settled. */
    public const CREDIT_CHANGED = 'azoho.creditnote.changed';

    /** Zoho has the credit note and refused to apply or refund it. */
    public const CREDIT_REFUSED = 'azoho.creditnote.settlement_refused';

    /** A credit note made in Zoho, not by aZoho, may be the one of this refund already. */
    public const CREDIT_SIMILAR = 'azoho.creditnote.similar';

    /** The invoice of a cancelled order has payments or credits, or the shop received money for it (§18). */
    public const CANCEL_WITH_PAYMENTS = 'azoho.policy.cancel_with_payments';

    /** `cancel.draft` or `cancel.unpaid` leaves the invoice of a cancelled order to the accountant. */
    public const CANCEL_MANUAL = 'azoho.policy.cancel_manual';

    /** The invoice of a cancelled order is not the one aZoho exported any more, or was opened again after its void. */
    public const CANCEL_CHANGED = 'azoho.policy.cancel_invoice_changed';

    /** The invoice of a cancelled order has a status in Zoho aZoho does not know as unpaid. */
    public const CANCEL_STATUS = 'azoho.policy.cancel_invoice_status';

    /** A person accepted the difference between the order and its invoice: it is not accepted twice, and its draft is not rewritten. */
    public const DIFFERENCE_ACCEPTED = 'azoho.difference.accepted';

    /** The order is cancelled, but nothing tells that this event cancelled it. */
    public const CANCEL_UNCONFIRMED = 'azoho.policy.cancel_unconfirmed';

    /** Zoho refused to void the invoice of a cancelled order. */
    public const CANCEL_REFUSED = 'azoho.policy.cancel_refused';

    /** The order was taken back from its cancellation, and its invoice is void or deleted. */
    public const ORDER_REINSTATED = 'azoho.policy.order_reinstated';

    /** @param array<string, mixed> $context */
    public function __construct(string $errorCode, string $message, array $context = [])
    {
        parent::__construct($errorCode, $message, false, $context);
    }
}
