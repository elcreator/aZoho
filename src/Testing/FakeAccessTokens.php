<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Testing;

use Elcreator\aZoho\Exceptions\ZohoAuthException;
use Elcreator\aZoho\Http\AccessTokenProvider;
use Illuminate\Http\Client\Factory;

/**
 * AccessTokenProvider for tests: a fixed token, or tokens minted by FakeZohoBooks through its
 * OAuth grants. Stands in for the real TokenManager until OAuth lands.
 */
final class FakeAccessTokens implements AccessTokenProvider
{
    public int $refreshes = 0;

    /** @var \Closure(): string|null */
    private ?\Closure $refresh;

    /** @param (callable(): string)|null $refresh mints a new token; without it a refresh fails */
    public function __construct(private string $token, ?callable $refresh = null)
    {
        $this->refresh = $refresh !== null ? \Closure::fromCallable($refresh) : null;
    }

    /** Runs the self-client code flow against `$fake`; refreshes use its refresh-token grant. */
    public static function fromFake(Factory $http, FakeZohoBooks $fake, array $scopes = ['ZohoBooks.fullaccess.all'], string $dataCentre = 'eu'): self
    {
        $accounts = $fake->accountsUrl($dataCentre) . '/oauth/v2/token';
        $client = ['client_id' => FakeZohoBooks::CLIENT_ID, 'client_secret' => FakeZohoBooks::CLIENT_SECRET];
        $tokens = $http->asForm()->post($accounts, $client + [
            'grant_type' => 'authorization_code',
            'code' => $fake->issueSelfClientCode($scopes, $dataCentre),
        ])->json();
        $refreshToken = (string) ($tokens['refresh_token'] ?? '');

        return new self((string) ($tokens['access_token'] ?? ''), static function () use ($http, $accounts, $client, $refreshToken): string {
            return (string) $http->asForm()->post($accounts, $client + ['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken])->json('access_token');
        });
    }

    public function accessToken(bool $forceRefresh = false): string
    {
        if ($forceRefresh) {
            if ($this->refresh === null) {
                throw new ZohoAuthException(ZohoAuthException::TOKEN_REJECTED, 'FakeAccessTokens has no refresh callback.');
            }

            $this->refreshes++;
            $this->token = ($this->refresh)();
        }

        return $this->token;
    }
}
