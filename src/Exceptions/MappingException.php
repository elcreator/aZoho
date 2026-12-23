<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Exceptions;

/**
 * A mapping or a decision aZoho needs is missing or ambiguous (§23): the delivery is parked
 * until an operator adds the mapping, then it runs again. No request was sent to Zoho.
 */
class MappingException extends AZohoException
{
    public const PAYMENT_MODE = 'azoho.payment_mode.unmapped';
    public const DEPOSIT_ACCOUNT = 'azoho.deposit_account.unmapped';
    public const CURRENCY = 'azoho.currency.unmapped';
    public const COUNTRY = 'azoho.country.unmapped';
    public const ITEM = 'azoho.item.unmapped';

    /** `refund.partial_mode=single_line` without the `refund_line` row of `azoho.account`. */
    public const REFUND_LINE = 'azoho.refund_line.unmapped';

    /** An invoice needs a shipping line and `azoho.account` has no `shipping` row. */
    public const SHIPPING = 'azoho.shipping.unmapped';

    /** The use of a gift card adds an invoice line and `azoho.account` has no `promotional_use` or `single_purpose_use` row. */
    public const VOUCHER_ITEM = 'azoho.voucher_item.unmapped';

    /** `azoho.tax_code` has no `voucher:single_purpose` row. */
    public const VOUCHER_TAX = 'azoho.voucher_tax.unmapped';

    /** No account is mapped for the money of a gift card (`azoho.voucher_account`). */
    public const VOUCHER_ACCOUNT = 'azoho.voucher_account.unmapped';

    /** Zoho holds more than one active item with the SKU. */
    public const ITEM_AMBIGUOUS = 'azoho.item.ambiguous';

    public const CONTACT_AMBIGUOUS = 'azoho.contact.ambiguous';

    /** A guest order without an email: there is no local identity to key the contact by. */
    public const CONTACT_IDENTITY = 'azoho.contact.identity_missing';

    /** No connection takes the order; the delivery waits instead of failing (§10). */
    public const ROUTING = 'azoho.routing.no_connection';

    /** @param array<string, mixed> $context */
    public function __construct(string $errorCode, string $message, array $context = [])
    {
        parent::__construct($errorCode, $message, false, $context);
    }
}
