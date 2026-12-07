<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Http;

/**
 * Zoho error `code` → error kind (§23). Only verified codes ship by default; everything else is
 * classified by HTTP status in ZohoHttpClient, and an unknown 4xx code is transient, not
 * permanent, so a misread code never buries a delivery.
 *
 * Codes observed on a trial organization (invalid token, organization not found, duplicate
 * invoice number, locked period, record not found) are added here once verified and recorded in
 * docs/zoho-api-notes.md.
 */
final class ZohoErrorMap
{
    public const RATE_MINUTE = 'rate_minute';
    public const RATE_DAY = 'rate_day';
    public const RATE_CONCURRENCY = 'rate_concurrency';
    public const AUTH = 'auth';
    public const VALIDATION = 'validation';
    public const POLICY = 'policy';

    /** Verified (Appendix A): HTTP 429 codes. */
    public const VERIFIED = [
        44 => self::RATE_MINUTE,
        45 => self::RATE_DAY,
        1070 => self::RATE_CONCURRENCY,
    ];

    private const KINDS = [self::RATE_MINUTE, self::RATE_DAY, self::RATE_CONCURRENCY, self::AUTH, self::VALIDATION, self::POLICY];

    /** @var array<int, string> */
    private array $map;

    /** @param array<int, string> $extra further codes, e.g. `[1001 => ZohoErrorMap::VALIDATION]` */
    public function __construct(array $extra = [])
    {
        foreach ($extra as $code => $kind) {
            if (!in_array($kind, self::KINDS, true)) {
                throw new \InvalidArgumentException("Unknown Zoho error kind {$kind}.");
            }
        }

        $this->map = $extra + self::VERIFIED;
    }

    public function kind(?int $code): ?string
    {
        return $code === null ? null : ($this->map[$code] ?? null);
    }
}
