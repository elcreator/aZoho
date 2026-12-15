<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\OAuth;

/**
 * A token response of Zoho Accounts, already checked: the `api_domain` is a Zoho host of the
 * allowlist. A refresh carries no refresh token (verified). `scopes` is null when Zoho did not
 * list them (whether it does is to verify).
 */
final readonly class TokenGrant
{
    /** @param list<string>|null $scopes */
    public function __construct(
        public string $accessToken,
        public \DateTimeImmutable $expiresAt,
        public string $apiDomain,
        public ?string $refreshToken = null,
        public ?array $scopes = null,
    ) {
    }
}
