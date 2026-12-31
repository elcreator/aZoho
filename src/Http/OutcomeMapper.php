<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Http;

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\ConfigurationException;
use Elcreator\aZoho\Exceptions\ConflictException;
use Elcreator\aZoho\Exceptions\DeferredException;
use Elcreator\aZoho\Exceptions\InDoubtException;
use Elcreator\aZoho\Exceptions\MappingException;
use Elcreator\aZoho\Exceptions\NotOurOrder;
use Elcreator\aZoho\Exceptions\PolicyException;
use Elcreator\aZoho\Exceptions\RateLimitException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Exceptions\ValidationException;
use Elcreator\aZoho\Exceptions\ZohoAuthException;

/**
 * Turns an aZoho failure into the kernel's DeliveryOutcome (§22.3, KR-11):
 *
 * - another invoicing service's order, or nobody's yet: aFina's own outcome, skipped or parked;
 * - rate limits: a deferred wait until `retryAt` (no attempt spent);
 * - auth: an inactive wait of one hour (no attempt spent; the consumer pauses until reconnect);
 * - transient: a retry, after Retry-After when Zoho sent one, else
 *   min(2^attempt × 30 s, 6 h) ± 20 % when the attempt is known, else the kernel backoff;
 * - in doubt: a retry, timed like a transient one; the next attempt runs through OperationRunner,
 *   which looks the document up before any re-send (§21.3);
 * - no connection takes the order (§10): a deferred wait of 15 minutes, never a drop;
 * - what comes by itself later, such as the invoice of a payment: parked until it does, or looked at again at `retryAt`;
 * - what the owner corrects in the mappings, the settings, the order or Zoho (CORRECTABLE), when
 *   the caller names what wakes it: parked under its code, so the export runs again by itself;
 * - everything else (validation, policy, configuration): permanent.
 */
final class OutcomeMapper
{
    public const AUTH_WAIT_SECONDS = 3600;
    public const ROUTING_WAIT_SECONDS = 900;

    /** Codes besides every MappingException that a correction outside aZoho resolves. */
    public const CORRECTABLE = [
        ValidationException::COST_MISMATCH,
        ValidationException::PRICE_MODE,
        ValidationException::REFERENCE_MISSING,
        ValidationException::TAX_RATE_MISMATCH,
        ValidationException::PAYMENT_CURRENCY,
        PolicyException::PAYMENT_ON_DRAFT,
        PolicyException::PAYMENT_ON_VOID,
        PolicyException::INVOICE_CUSTOMER,
        PolicyException::PAYMENT_ALLOCATION,
        PolicyException::OVERPAYMENT,
        PolicyException::SPLIT_PAYMENT,
        PolicyException::PAYMENT_RATE,
        PolicyException::VOUCHER_TREATMENT,
        PolicyException::VOUCHER_CURRENCY,
        PolicyException::VOUCHER_INVOICED,
        PolicyException::VOUCHER_UNPLACED,
        ValidationException::REFUND_CURRENCY,
        PolicyException::REFUND_ON_DRAFT,
        PolicyException::REFUND_ON_VOID,
        PolicyException::REFUND_INVOICE_DELETED,
        PolicyException::REFUND_RATE,
        PolicyException::SPLIT_REFUND,
        PolicyException::REFUND_UNPAID,
        PolicyException::CREDIT_EXCEEDS_INVOICE,
        PolicyException::CREDITS_UNCLEAR,
        PolicyException::PARTIAL_REFUND,
        PolicyException::CREDIT_LINES,
        PolicyException::CREDIT_NET_PRICES,
        PolicyException::CREDIT_NOT_COPYABLE,
        PolicyException::CREDIT_MISMATCH,
        PolicyException::CREDIT_DRAFT,
        PolicyException::CREDIT_CHANGED,
        PolicyException::CREDIT_REFUSED,
        PolicyException::CREDIT_SIMILAR,
        PolicyException::CANCEL_WITH_PAYMENTS,
        PolicyException::CANCEL_MANUAL,
        PolicyException::CANCEL_CHANGED,
        PolicyException::CANCEL_STATUS,
        PolicyException::CANCEL_UNCONFIRMED,
        PolicyException::CANCEL_REFUSED,
        PolicyException::ORDER_REINSTATED,
        ConfigurationException::FX_RATE,
        ConfigurationException::REFUND_MODE,
        ConfigurationException::CANCEL_MODE,
        ConflictException::AMBIGUOUS,
    ];

    public function __construct(private readonly RetryTimes $times = new RetryTimes())
    {
    }

    /**
     * @param int|null $attempt the delivery's attempt number, when the caller knows it
     * @param list<array{source: string, entity_type: string, entity_id: string}> $wakeOn subjects that wake a parked delivery; none: it is not parked
     * @param \DateTimeImmutable|null $until when a DeferredException stops waiting; null: the kernel's own limit
     */
    public function map(\Throwable $error, ?int $attempt = null, array $wakeOn = [], ?\DateTimeImmutable $until = null): DeliveryOutcome
    {
        if (!$error instanceof AZohoException) {
            return DeliveryOutcome::retry(SecretMask::redact($error->getMessage()), $attempt !== null ? $this->times->transientDelay($attempt) : null);
        }

        if ($error instanceof NotOurOrder && ($outcome = $error->decision->outcome()) !== null) {
            return $outcome;
        }

        $reason = $error->deliveryReason();

        return match (true) {
            $error instanceof RateLimitException => DeliveryOutcome::wait(DeliveryOutcome::DEFERRED, $reason, $this->secondsUntil($error->retryAt)),
            $error instanceof ZohoAuthException => DeliveryOutcome::wait(DeliveryOutcome::INACTIVE, $reason, self::AUTH_WAIT_SECONDS),
            $error instanceof MappingException && $error->errorCode === MappingException::ROUTING => DeliveryOutcome::wait(DeliveryOutcome::DEFERRED, $reason, self::ROUTING_WAIT_SECONDS),
            $error instanceof TransientException, $error instanceof InDoubtException => DeliveryOutcome::retry($reason, $error->retryAt !== null
                ? $this->secondsUntil($error->retryAt)
                : ($attempt !== null ? $this->times->transientDelay($attempt) : null)),
            $wakeOn !== [] && $error instanceof DeferredException => DeliveryOutcome::park(strtoupper(str_replace('.', '_', $error->errorCode)), $error->getMessage(), $wakeOn,
                // A short wait must not leave its deadline to the delivery: aFina never moves one later.
                $error->retryAt === null ? $until : null, $error->messageKey(), $error->retryAt),
            $wakeOn !== [] && ($error instanceof MappingException || in_array($error->errorCode, self::CORRECTABLE, true)) => DeliveryOutcome::park(
                strtoupper(str_replace('.', '_', $error->errorCode)), $error->getMessage(), $wakeOn, remedy: $error->messageKey()),
            default => DeliveryOutcome::permanent($reason, $error->userMessage(), $error->errorCode),
        };
    }

    private function secondsUntil(\DateTimeImmutable $at): int
    {
        return max(1, $at->getTimestamp() - $this->times->now()->getTimestamp());
    }
}
