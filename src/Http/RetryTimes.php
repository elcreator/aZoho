<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Http;

use Elcreator\aZoho\Support\Clock;

/** When a request refused by a Zoho limit, or failed transiently, may go again (§22.3). */
final class RetryTimes
{
    public const TRANSIENT_BASE_SECONDS = 30;
    public const TRANSIENT_MAX_SECONDS = 21600;

    /** A Retry-After further away than this is not believed. */
    public const RETRY_AFTER_MAX_SECONDS = 86400;

    /** @var \Closure(int, int): int */
    private \Closure $random;

    /** @param (callable(int, int): int)|null $random inclusive range; random_int by default */
    public function __construct(private readonly Clock $clock = new Clock(), ?callable $random = null)
    {
        $this->random = \Closure::fromCallable($random ?? 'random_int');
    }

    /** Code 44 or the local minute window: the next minute plus 0–10 s of jitter. */
    public function nextMinute(): \DateTimeImmutable
    {
        $now = $this->clock->now();
        $start = $now->setTime((int) $now->format('H'), (int) $now->format('i'))->modify('+1 minute');

        return $start->modify('+' . ($this->random)(0, 10) . ' seconds');
    }

    /** Code 1070: 5–15 s from now. */
    public function concurrency(): \DateTimeImmutable
    {
        return $this->clock->now()->modify('+' . ($this->random)(5, 15) . ' seconds');
    }

    /** The next midnight in `$zone`, in UTC. Which zone Zoho resets the daily limit in is to verify. */
    public function nextMidnight(\DateTimeZone $zone): \DateTimeImmutable
    {
        return $this->clock->now()->setTimezone($zone)->setTime(0, 0)->modify('+1 day')->setTimezone(new \DateTimeZone('UTC'));
    }

    /** The start of today in `$zone`, in UTC: the daily budget window. */
    public function dayStart(\DateTimeZone $zone): \DateTimeImmutable
    {
        return $this->clock->now()->setTimezone($zone)->setTime(0, 0)->setTimezone(new \DateTimeZone('UTC'));
    }

    /** 5xx or network: min(2^attempt × 30 s, 6 h) ± 20 %, in seconds. */
    public function transientDelay(int $attempt): int
    {
        $base = (int) min(self::TRANSIENT_MAX_SECONDS, self::TRANSIENT_BASE_SECONDS * 2 ** min(max($attempt, 1), 20));

        return ($this->random)((int) round($base * 0.8), (int) round($base * 1.2));
    }

    /** A Retry-After header (seconds or an HTTP date) as a time; null when absent or unusable. */
    public function retryAfter(?string $header): ?\DateTimeImmutable
    {
        $header = trim((string) $header);
        $now = $this->clock->now();

        if ($header === '') {
            return null;
        }

        if (ctype_digit($header)) {
            $seconds = (int) $header;
        } else {
            $at = \DateTimeImmutable::createFromFormat(DATE_RFC7231, $header, new \DateTimeZone('UTC'))
                ?: (strtotime($header) !== false ? new \DateTimeImmutable('@' . strtotime($header)) : null);

            if ($at === null) {
                return null;
            }

            $seconds = $at->getTimestamp() - $now->getTimestamp();
        }

        return $now->modify('+' . max(0, min(self::RETRY_AFTER_MAX_SECONDS, $seconds)) . ' seconds');
    }

    public function now(): \DateTimeImmutable
    {
        return $this->clock->now();
    }
}
