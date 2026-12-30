<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Exceptions;

/** Something that is expected to come by itself is not there yet (§23): the delivery is parked until then. */
final class DeferredException extends AZohoException
{
    /** A payment came before the invoice of its order (§16.5). */
    public const INVOICE_MISSING = 'azoho.payment.invoice_missing';

    /** aFina was updated, but its migrations did not run: it cannot note where a payment sent to Zoho came from. */
    public const AFINA_NOT_MIGRATED = 'azoho.payment.afina_not_migrated';

    /** A refund came before the invoice of its order. */
    public const REFUND_INVOICE_MISSING = 'azoho.refund.invoice_missing';

    /** A refund came while the invoice of its order is being voided. */
    public const REFUND_INVOICE_VOIDING = 'azoho.refund.invoice_voiding';

    /** aFina was updated, but its migrations did not run: it cannot tell yet whether the refund needs a credit note. */
    public const REFUND_AFINA_NOT_MIGRATED = 'azoho.refund.afina_not_migrated';

    /** Another credit note of the invoice is on its way and takes the room this one needs, or may give it back. */
    public const REFUND_CREDIT_NOTE_RUNNING = 'azoho.refund.credit_note_running';

    /** aFina's correction ledger does not take the credit note now. */
    public const REFUND_LEDGER_REFUSED = 'azoho.refund.ledger_refused';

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
