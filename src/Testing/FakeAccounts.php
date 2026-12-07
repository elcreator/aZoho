<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Testing;

/**
 * Zoho Accounts: authorize, token (authorization_code and refresh_token grants), revoke and
 * serverinfo. Codes and tokens belong to the data centre that issued them.
 *
 * Verified (Appendix A): endpoints and parameters, token response fields, 3600 s tokens, no
 * new refresh token on refresh, 2-minute codes. To verify: the error strings, that errors come
 * with HTTP 200, the refresh rate limit and its answer, the revoke and serverinfo bodies.
 */
final class FakeAccounts
{
    public function __construct(private readonly FakeZohoBooks $fake)
    {
    }

    /** @param array<string, mixed> $query @param array<string, mixed> $params */
    public function handle(string $method, string $dc, string $path, array $query, array $params): FakeResponse
    {
        $in = $params + $query;

        return match (true) {
            $method === 'GET' && $path === '/oauth/v2/auth' => $this->authorize($dc, $in),
            $method === 'POST' && $path === '/oauth/v2/token' => $this->token($dc, $in),
            $method === 'POST' && $path === '/oauth/v2/token/revoke' => $this->revoke($in),
            $method === 'GET' && $path === '/oauth/serverinfo' => $this->serverInfo(),
            default => FakeResponse::json(404, ['error' => 'invalid_url']),
        };
    }

    /** The consent screen, approved at once: redirects back with the multi-DC parameters. */
    private function authorize(string $dc, array $in): FakeResponse
    {
        $clientId = (string) ($in['client_id'] ?? '');
        $redirectUri = (string) ($in['redirect_uri'] ?? '');
        $scopes = self::scopes((string) ($in['scope'] ?? ''));

        if (($in['response_type'] ?? '') !== 'code' || !isset($this->fake->state()->clients[$clientId]) || $redirectUri === '' || $scopes === []) {
            return FakeResponse::json(400, ['error' => 'invalid_request']);
        }

        $code = $this->issueCode($clientId, $dc, $scopes, $redirectUri);
        $query = http_build_query([
            'state' => (string) ($in['state'] ?? ''),
            'code' => $code,
            'location' => $dc,
            'accounts-server' => $this->fake->accountsUrl($dc),
        ], '', '&', PHP_QUERY_RFC3986);

        return new FakeResponse(302, '', ['Location' => $redirectUri . (str_contains($redirectUri, '?') ? '&' : '?') . $query]);
    }

    /** @param list<string> $scopes @param ?string $redirectUri null for a self-client code */
    public function issueCode(string $clientId, string $dc, array $scopes, ?string $redirectUri): string
    {
        $code = $this->fake->nextSecret('code');
        $this->fake->state()->codes[$code] = [
            'client_id' => $clientId,
            'dc' => $dc,
            'scopes' => array_values($scopes),
            'redirect_uri' => $redirectUri,
            'expires_at' => $this->fake->now()->getTimestamp() + FakeZohoBooks::CODE_TTL,
            'used' => false,
        ];

        return $code;
    }

    private function token(string $dc, array $in): FakeResponse
    {
        $state = $this->fake->state();
        $clientId = (string) ($in['client_id'] ?? '');

        if (!isset($state->clients[$clientId]) || !hash_equals($state->clients[$clientId]['secret'], (string) ($in['client_secret'] ?? ''))) {
            return self::error('invalid_client');
        }

        return match ($in['grant_type'] ?? '') {
            'authorization_code' => $this->exchange($dc, $clientId, $in),
            'refresh_token' => $this->refresh($dc, $clientId, $in),
            default => self::error('unsupported_grant_type'),
        };
    }

    private function exchange(string $dc, string $clientId, array $in): FakeResponse
    {
        $state = $this->fake->state();
        $code = (string) ($in['code'] ?? '');
        $row = $state->codes[$code] ?? null;

        if ($row === null || $row['used'] || $row['dc'] !== $dc || $row['client_id'] !== $clientId
            || $row['expires_at'] < $this->fake->now()->getTimestamp()) {
            return self::error('invalid_code');
        }

        if ($row['redirect_uri'] !== null && $row['redirect_uri'] !== (string) ($in['redirect_uri'] ?? '')) {
            return self::error('invalid_redirect_uri');
        }

        $state->codes[$code]['used'] = true;
        $refresh = $this->fake->nextSecret('refresh');
        $state->refreshTokens[$refresh] = ['client_id' => $clientId, 'dc' => $dc, 'scopes' => $row['scopes'], 'revoked' => false, 'mints' => []];

        return FakeResponse::json(200, $this->mint($refresh) + ['refresh_token' => $refresh]);
    }

    private function refresh(string $dc, string $clientId, array $in): FakeResponse
    {
        $state = $this->fake->state();
        $refresh = (string) ($in['refresh_token'] ?? '');
        $row = $state->refreshTokens[$refresh] ?? null;

        if ($row === null || $row['revoked'] || $row['dc'] !== $dc || $row['client_id'] !== $clientId) {
            return self::error($this->fake->refusedRefreshError);
        }

        $now = $this->fake->now()->getTimestamp();
        $recent = array_values(array_filter($row['mints'], static fn (int $at) => $at > $now - 600));

        if (count($recent) >= $this->fake->refreshLimit) {
            return FakeResponse::json(400, [
                'error' => 'Access Denied',
                'error_description' => 'You have made too many requests continuously. Please try again after some time.',
            ]);
        }

        $recent[] = $now;
        $state->refreshTokens[$refresh]['mints'] = $recent;

        return FakeResponse::json(200, $this->mint($refresh));
    }

    /** @return array<string, mixed> the token response without `refresh_token` */
    private function mint(string $refresh): array
    {
        $state = $this->fake->state();
        $row = $state->refreshTokens[$refresh];
        $access = $this->fake->nextSecret('access');
        $state->accessTokens[$access] = [
            'refresh_token' => $refresh,
            'dc' => $row['dc'],
            'scopes' => $row['scopes'],
            'expires_at' => $this->fake->now()->getTimestamp() + FakeZohoBooks::TOKEN_TTL,
        ];

        return [
            'access_token' => $access,
            'api_domain' => $this->fake->apiDomain($row['dc']),
            'token_type' => 'Bearer',
            'expires_in' => FakeZohoBooks::TOKEN_TTL,
        ] + ($this->fake->echoScope ? ['scope' => implode(',', $row['scopes'])] : []);
    }

    /** Revoking a refresh token kills it and every access token minted from it. */
    private function revoke(array $in): FakeResponse
    {
        $state = $this->fake->state();
        $token = (string) ($in['token'] ?? '');

        if (isset($state->refreshTokens[$token])) {
            $state->refreshTokens[$token]['revoked'] = true;

            foreach ($state->accessTokens as $access => $row) {
                if ($row['refresh_token'] === $token) {
                    unset($state->accessTokens[$access]);
                }
            }
        }

        return FakeResponse::json(200, ['status' => 'success']);
    }

    private function serverInfo(): FakeResponse
    {
        $locations = [];

        foreach (array_keys(FakeZohoBooks::DATA_CENTRES) as $dc) {
            $locations[$dc] = $this->fake->accountsUrl($dc);
        }

        return FakeResponse::json(200, ['result' => 'success', 'locations' => $locations]);
    }

    /** @return list<string> Zoho scopes are comma-separated; spaces are tolerated */
    public static function scopes(string $scope): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[,\s]+/', $scope) ?: [])));
    }

    private static function error(string $error): FakeResponse
    {
        return FakeResponse::json(200, ['error' => $error]);
    }
}
