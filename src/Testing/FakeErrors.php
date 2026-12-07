<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Testing;

/**
 * Error codes and wording the fake answers with. Only the 429 codes are verified (Appendix A);
 * everything else is a stand-in "to verify" against a trial organization, listed in
 * docs/zoho-api-notes.md. Production code must not branch on the unverified codes.
 */
final class FakeErrors
{
    /** Verified: HTTP 429 per-minute, per-day and concurrency limits. */
    public const RATE_PER_MINUTE = 44;
    public const RATE_PER_DAY = 45;
    public const RATE_CONCURRENCY = 1070;

    public const RATE_MESSAGES = [
        self::RATE_PER_MINUTE => 'You have made too many requests per minute. Please try again after some time.',
        self::RATE_PER_DAY => 'You have reached the maximum number of API calls allowed for the day.',
        self::RATE_CONCURRENCY => 'You have exceeded the maximum number of concurrent requests.',
    ];

    // To verify.
    public const UNAUTHORIZED = 57;
    public const INVALID_URL = 5;
    public const VALIDATION = 4;
    public const NOT_FOUND = 1002;
    public const DUPLICATE_NUMBER = 1001;
    public const DUPLICATE_NAME = 3062;
    public const INVALID_STATE = 1015;
    public const ORGANIZATION = 6041;
    public const EDITION = 1004;
}
