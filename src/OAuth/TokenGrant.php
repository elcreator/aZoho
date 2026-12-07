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

    /**
     * The credential keys this grant sets (§6.2). `granted_scopes` is stored as a comma list:
     * the kernel keeps credentials as strings.
     *
     * @return array<string, string>
     */
    public function credentials(): array
    {
        return array_filter([
            'access_token' => $this->accessToken,
            'access_token_expires_at' => $this->expiresAt->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM),
            'api_domain' => $this->apiDomain,
            'refresh_token' => $this->refreshToken,
        ], static fn ($v) => $v !== null);
    }
}
