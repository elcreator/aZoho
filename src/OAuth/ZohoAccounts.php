<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\OAuth;

use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\OAuthException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Exceptions\ZohoAuthException;
use Elcreator\aZoho\Http\ZohoClientConfig;
use Elcreator\aZoho\Support\Clock;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Zoho Accounts (§7, §6.5): exchanges grant codes, refreshes and revokes tokens. Only hosts of
 * the DataCentre enum are called, never a URL taken from a request. Secrets travel in form
 * bodies only, so no URL that may end up in a log carries one; log lines name the endpoint and
 * the status.
 *
 * Only an explicit OAuth `error` of invalid_grant, invalid_code or invalid_client means the
 * grant is gone. Anything else (the refresh rate limit, a 5xx, a network failure, a body that
 * is not JSON) is transient and changes no connection state. The exact error strings are to
 * verify (docs/zoho-api-notes.md).
 */
final class ZohoAccounts
{
    public const REAUTH_ERRORS = ['invalid_grant', 'invalid_code', 'invalid_client'];

    private readonly Clock $clock;

    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly Factory $http,
        ?Clock $clock = null,
        ?LoggerInterface $logger = null,
        private readonly float $timeout = 30.0,
    ) {
        $this->clock = $clock ?? new Clock();
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Grant code → tokens. `$redirectUri` is null for a self-client code.
     *
     * @throws OAuthException CODE_REJECTED when Zoho refuses the code or issues no refresh token
     * @throws AZohoException TransientException, or ConfigurationException for a foreign api_domain
     */
    public function exchange(DataCentre $dc, string $clientId, string $clientSecret, string $code, ?string $redirectUri): TokenGrant
    {
        $data = $this->post($dc, '/oauth/v2/token', array_filter([
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'code' => $code,
            'redirect_uri' => $redirectUri,
        ], static fn ($v) => $v !== null), [...self::REAUTH_ERRORS, 'invalid_redirect_uri'], static fn (string $error) => new OAuthException(OAuthException::CODE_REJECTED,
            "Zoho refused the grant code ({$error}).", ['oauth_error' => $error, 'data_centre' => $dc->value]));

        $grant = $this->grant($dc, $data);

        if ($grant->refreshToken === null) {
            throw new OAuthException(OAuthException::CODE_REJECTED, 'Zoho issued no refresh token for the grant code.', ['data_centre' => $dc->value]);
        }

        return $grant;
    }

    /**
     * @throws ZohoAuthException REAUTH when Zoho refuses the refresh token or the client
     * @throws AZohoException TransientException, or ConfigurationException for a foreign api_domain
     */
    public function refresh(DataCentre $dc, string $clientId, string $clientSecret, string $refreshToken): TokenGrant
    {
        $data = $this->post($dc, '/oauth/v2/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'refresh_token' => $refreshToken,
        ], self::REAUTH_ERRORS, static fn (string $error) => new ZohoAuthException(ZohoAuthException::REAUTH,
            "Zoho refused the refresh token ({$error}).", ['oauth_error' => $error, 'data_centre' => $dc->value]));

        $grant = $this->grant($dc, $data);

        // A refresh returns no refresh token (verified): the stored one stays.
        return new TokenGrant($grant->accessToken, $grant->expiresAt, $grant->apiDomain, null, $grant->scopes);
    }

    /** @throws AZohoException when Zoho did not confirm the revocation */
    public function revoke(DataCentre $dc, string $refreshToken): void
    {
        // Any 2xx without an OAuth error counts: the body of the answer is to verify.
        $this->post($dc, '/oauth/v2/token/revoke', ['token' => $refreshToken], needBody: false);
    }

    /**
     * @param array<string, string> $form
     * @param list<string> $refusedErrors OAuth errors that mean the code or grant is gone
     * @param (callable(string): AZohoException)|null $refused builds the exception for those
     * @param bool $needBody false accepts a 2xx whose body is empty or not JSON
     * @return array<string, mixed>
     */
    private function post(DataCentre $dc, string $path, array $form, array $refusedErrors = [], ?callable $refused = null, bool $needBody = true): array
    {
        $started = hrtime(true);
        $status = null;

        try {
            $response = $this->send($dc, $path, $form);
            $status = $response->status();
            $data = json_decode($response->body(), true);
            $error = is_array($data) && is_string($data['error'] ?? null) ? mb_substr($data['error'], 0, 60) : null;

            if ($error !== null) {
                throw $refused !== null && in_array($error, $refusedErrors, true)
                    ? $refused($error)
                    : new TransientException(TransientException::OAUTH, "Zoho Accounts issued nothing ({$error}).", $status, context: ['oauth_error' => $error, 'data_centre' => $dc->value]);
            }

            if ($status >= 500) {
                throw new TransientException(TransientException::SERVER, "Zoho Accounts failed (HTTP {$status}).", $status);
            }

            if ($status < 200 || $status >= 300 || (!is_array($data) && $needBody)) {
                throw new TransientException(is_array($data) ? TransientException::OAUTH : TransientException::INVALID_RESPONSE,
                    "Zoho Accounts answered HTTP {$status} without a usable body.", $status);
            }

            $this->log($dc, $path, $status, $started, null);

            return is_array($data) ? $data : [];
        } catch (AZohoException $e) {
            $this->log($dc, $path, $status, $started, $e);

            throw $e;
        }
    }

    /** @param array<string, string> $form */
    private function send(DataCentre $dc, string $path, array $form): Response
    {
        try {
            return $this->http->asForm()->acceptJson()->timeout($this->timeout)->withoutRedirecting()->post($dc->accountsUrl() . $path, $form);
        } catch (ConnectionException|TransferException $e) {
            // The transport message is not kept: it can echo the URL.
            $timeout = preg_match('~cURL error 28|timed out~i', $e->getMessage()) === 1;

            throw new TransientException($timeout ? TransientException::TIMEOUT : TransientException::NETWORK,
                $timeout ? 'Zoho Accounts did not answer in time.' : 'Zoho Accounts could not be reached.');
        }
    }

    /** @param array<string, mixed> $data */
    private function grant(DataCentre $dc, array $data): TokenGrant
    {
        $access = $data['access_token'] ?? null;

        if (!is_string($access) || $access === '') {
            throw new TransientException(TransientException::OAUTH, 'Zoho Accounts answered without an access token.');
        }

        $apiDomain = is_string($data['api_domain'] ?? null) && $data['api_domain'] !== '' ? $data['api_domain'] : null;
        $ttl = is_numeric($data['expires_in'] ?? null) ? max(60, (int) $data['expires_in']) : 3600;
        $refresh = is_string($data['refresh_token'] ?? null) && $data['refresh_token'] !== '' ? $data['refresh_token'] : null;

        return new TokenGrant(
            $access,
            $this->clock->now()->modify("+{$ttl} seconds"),
            ZohoClientConfig::checkApiDomain($apiDomain, $dc),
            $refresh,
            is_string($data['scope'] ?? null) ? Scopes::parse($data['scope']) : null,
        );
    }

    private function log(DataCentre $dc, string $path, ?int $status, int $started, ?AZohoException $error): void
    {
        $this->logger->log($error === null ? 'info' : 'warning', 'azoho.oauth', array_filter([
            'endpoint' => $path,
            'data_centre' => $dc->value,
            'status' => $status,
            'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
            'error_code' => $error?->errorCode,
            'error' => $error?->getMessage(),
        ], static fn ($v) => $v !== null));
    }
}
