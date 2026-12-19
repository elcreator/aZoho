<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Exceptions;

/** Something that is expected to come by itself is not there yet (§23): the delivery is parked until then. */
final class DeferredException extends AZohoException
{
    /** A payment came before the invoice of its order (§16.5). */
    public const INVOICE_MISSING = 'azoho.payment.invoice_missing';

    /** A refund came before the invoice of its order. */
    public const REFUND_INVOICE_MISSING = 'azoho.refund.invoice_missing';

    /** A refund came while the invoice of its order is being voided. */
    public const REFUND_INVOICE_VOIDING = 'azoho.refund.invoice_voiding';

    /** An order was taken back from its cancellation while its invoice is being voided. */
    public const ORDER_INVOICE_VOIDING = 'azoho.order.invoice_voiding';

    /**
     * @param array<string, mixed> $context
     * @param array{source: string, entity_type: string, entity_id: string}|null $subject what it waits for; the context is masked, so not to be read from there
     * @param \DateTimeImmutable|null $retryAt when to look again, for what no event tells of
     */
    public function __construct(string $errorCode, string $message, array $context = [], public readonly ?array $subject = null,
        public readonly ?\DateTimeImmutable $retryAt = null)
    {
        parent::__construct($errorCode, $message, true, $context);
    }
}
