<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Exceptions;

/**
 * A Zoho limit, hit remotely (HTTP 429) or refused locally before sending. Nothing was
 * applied; the request may be sent again at `retryAt`.
 */
final class RateLimitException extends AZohoException
{
    public const SCOPE_MINUTE = 'minute';
    public const SCOPE_DAY = 'day';
    public const SCOPE_CONCURRENCY = 'concurrency';

    public const MINUTE = 'azoho.rate.minute';
    public const DAILY = 'azoho.rate.daily';
    public const CONCURRENCY = 'azoho.rate.concurrency';

    private const CODES = [
        self::SCOPE_MINUTE => self::MINUTE,
        self::SCOPE_DAY => self::DAILY,
        self::SCOPE_CONCURRENCY => self::CONCURRENCY,
    ];

    /**
     * @param string $source `zoho` for a 429, `local` for the client's own limiter or throttle
     * @param array<string, mixed> $context
     */
    public function __construct(
        public readonly string $scope,
        public readonly \DateTimeImmutable $retryAt,
        public readonly string $source,
        string $message,
        array $context = [],
    ) {
        if (!isset(self::CODES[$scope])) {
            throw new \InvalidArgumentException("Unknown rate limit scope {$scope}.");
        }

        parent::__construct(self::CODES[$scope], $message, true, $context + [
            'scope' => $scope,
            'source' => $source,
            'retry_at' => $retryAt->format(DATE_ATOM),
        ]);
    }
}
