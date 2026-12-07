<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Http;

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\InDoubtException;
use Elcreator\aZoho\Exceptions\MappingException;
use Elcreator\aZoho\Exceptions\RateLimitException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Exceptions\ZohoAuthException;

/**
 * Turns an aZoho failure into the kernel's DeliveryOutcome (§22.3, KR-11):
 *
 * - rate limits: a deferred wait until `retryAt` (no attempt spent);
 * - auth: an inactive wait of one hour (no attempt spent; the consumer pauses until reconnect);
 * - transient: a retry, after Retry-After when Zoho sent one, else
 *   min(2^attempt × 30 s, 6 h) ± 20 % when the attempt is known, else the kernel backoff;
 * - in doubt: a retry, timed like a transient one; the next attempt runs through OperationRunner,
 *   which looks the document up before any re-send (§21.3);
 * - no connection takes the order (§10): a deferred wait of 15 minutes, never a drop;
 * - everything else (validation, policy, configuration): permanent.
 */
final class OutcomeMapper
{
    public const AUTH_WAIT_SECONDS = 3600;
    public const ROUTING_WAIT_SECONDS = 900;

    public function __construct(private readonly RetryTimes $times = new RetryTimes())
    {
    }

    /** @param int|null $attempt the delivery's attempt number, when the caller knows it */
    public function map(\Throwable $error, ?int $attempt = null): DeliveryOutcome
    {
        if (!$error instanceof AZohoException) {
            return DeliveryOutcome::retry(SecretMask::redact($error->getMessage()), $attempt !== null ? $this->times->transientDelay($attempt) : null);
        }

        $reason = $error->deliveryReason();

        return match (true) {
            $error instanceof RateLimitException => DeliveryOutcome::wait(DeliveryOutcome::DEFERRED, $reason, $this->secondsUntil($error->retryAt)),
            $error instanceof ZohoAuthException => DeliveryOutcome::wait(DeliveryOutcome::INACTIVE, $reason, self::AUTH_WAIT_SECONDS),
            $error instanceof MappingException && $error->errorCode === MappingException::ROUTING => DeliveryOutcome::wait(DeliveryOutcome::DEFERRED, $reason, self::ROUTING_WAIT_SECONDS),
            $error instanceof TransientException, $error instanceof InDoubtException => DeliveryOutcome::retry($reason, $error->retryAt !== null
                ? $this->secondsUntil($error->retryAt)
                : ($attempt !== null ? $this->times->transientDelay($attempt) : null)),
            default => DeliveryOutcome::permanent($reason, $error->userMessage(), $error->errorCode),
        };
    }

    private function secondsUntil(\DateTimeImmutable $at): int
    {
        return max(1, $at->getTimestamp() - $this->times->now()->getTimestamp());
    }
}
