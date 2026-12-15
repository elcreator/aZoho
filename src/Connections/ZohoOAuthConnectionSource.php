<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Connections;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\OAuth\GrantVerifyingConnectionSource;
use Elcreator\aFina\Connections\OAuth\OAuthEndpointChoice;
use Elcreator\aFina\Connections\OAuth\OAuthGrant;
use Elcreator\aFina\Connections\OAuth\OAuthProfile;
use Elcreator\aFina\Connections\OAuth\TokenEndpointDeclaringConnectionSource;
use Elcreator\aFina\Connections\OAuth\TokenEndpointVetoingConnectionSource;
use Elcreator\aZoho\Exceptions\ConfigurationException;
use Elcreator\aZoho\Http\ZohoClientConfig;
use Elcreator\aZoho\OAuth\ClientCredentials;
use Elcreator\aZoho\OAuth\DataCentre;
use Elcreator\aZoho\OAuth\Scopes;
use Elcreator\aZoho\OAuth\TokenGrant;

/**
 * The Zoho kind with aFina's Connect (K47, K74, K75): aFina runs the authorization code flow through its own
 * callback, picks the token endpoint of the owner's data centre from Zoho's `accounts-server` and stores the grant
 * where aZoho reads it ({@see \Elcreator\aZoho\OAuth\ZohoGrant}). aZoho keeps the token refresh, which also serves an
 * OAuth client from the environment.
 *
 * Made by {@see ZohoConnectionSource::make()} only on an aFina with the token endpoint choice and the grant check;
 * this file is never loaded on an older one, which lacks its interfaces.
 */
final class ZohoOAuthConnectionSource extends ZohoConnectionSource implements TokenEndpointVetoingConnectionSource, TokenEndpointDeclaringConnectionSource, GrantVerifyingConnectionSource
{
    public const TOKEN_PATH = '/oauth/v2/token';
    public const REVOKE_PATH = '/oauth/v2/token/revoke';

    /**
     * Null for a connection aFina's Connect cannot serve: an unknown data centre, or an OAuth client that comes from
     * the environment, which only aZoho reads; such a connection connects in aZoho as before.
     */
    public function oauthProfile(Connection $connection): ?OAuthProfile
    {
        $dc = DataCentre::tryFrom(strtolower((string) ($connection->config()['data_centre'] ?? '')));

        if ($connection->provider() !== ZohoConnections::PROVIDER || $dc === null || $this->clientFromEnvironment($connection)) {
            return null;
        }

        $accounts = $dc->accountsUrl();

        return new OAuthProfile(
            // Zoho's own form: comma-separated scopes, and a refresh token only with offline access and consent.
            authorizeUrl: $accounts . '/oauth/v2/auth?' . http_build_query([
                'scope' => Scopes::scopeString(),
                'access_type' => 'offline',
                'prompt' => 'consent',
            ], '', '&', PHP_QUERY_RFC3986),
            tokenUrl: $accounts . self::TOKEN_PATH,
            revokeUrl: $accounts . self::REVOKE_PATH,
            // PKCE support at Zoho is unverified (docs/zoho-api-notes.md); aZoho never sent a challenge.
            pkce: OAuthProfile::PKCE_NONE,
            clientAuth: OAuthProfile::CLIENT_POST,
            fields: ['api_domain'],
            tokenEndpoint: self::accountsServerChoice(),
        );
    }

    /** Zoho's `accounts-server`, declared so aFina's public callback bounce passes it on. */
    public function tokenEndpointChoices(): array
    {
        return [self::accountsServerChoice()];
    }

    /**
     * Refuses a grant without a refresh token, and one that cannot reach the organization the connection uses, so a
     * reconnect with another login keeps the working grant (as aZoho's own connect does). Asks Zoho with the new
     * access token only after the data centre and `api_domain` checks of {@see acceptGrantFrom()}; a grant short of
     * scopes is left to the check, which asks for a reconnect with all of them.
     */
    public function verifyGrant(Connection $connection, OAuthGrant $grant, ?string $tokenUrl): ?string
    {
        $organizationId = (string) ($connection->config()['organization_id'] ?? '');

        if ($connection->provider() !== ZohoConnections::PROVIDER) {
            return null;
        }

        // aFina would store the grant without one, dropping the working refresh token (aZoho's own connect refuses it too).
        if (($grant->refreshToken ?? '') === '') {
            return 'aZoho::global.oauth_grant_refresh_token';
        }

        if ($organizationId === '') {
            return null;
        }

        $target = $this->grantTarget($connection, $grant->claims, $tokenUrl);

        if (is_string($target)) {
            return $target;
        }

        $scopes = Scopes::parse($grant->scope);

        if ($scopes !== [] && Scopes::missing($scopes) !== []) {
            return null;
        }

        [$dc, $apiDomain] = $target;
        $settings = array_replace($connection->config(), ['data_centre' => $dc->value, 'api_domain' => $apiDomain]);
        $expiresAt = new \DateTimeImmutable('+' . max(60, $grant->expiresIn ?? 3600) . ' seconds');
        $rows = ($this->clients)()->forGrant($connection->id(), $settings, new TokenGrant($grant->accessToken, $expiresAt, $apiDomain))
            ->get('/organizations')->data['organizations'] ?? [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && (string) ($row['organization_id'] ?? '') === $organizationId) {
                return null;
            }
        }

        return 'aZoho::global.oauth_grant_organization';
    }

    /**
     * Refuses a grant of another data centre than the chosen organization lives in, and one whose `api_domain` is
     * not a Zoho host. An accepted grant records its data centre and `api_domain` in the settings, which the check
     * aFina runs next reads, and which needs_reauth it answers: stored under the same lock, that marker cannot tie
     * with the status change as the grant's issue second can. Whether the new login reaches the organization
     * {@see verifyGrant()} found out before.
     */
    public function acceptGrantFrom(Connection $connection, array $claims, ?string $tokenUrl): ?string
    {
        $target = $this->grantTarget($connection, $claims, $tokenUrl);

        if (is_string($target)) {
            return $target;
        }

        [$dc, $apiDomain] = $target;

        $answered = $connection->status() === 'needs_reauth' ? self::reauthStamp($connection) : null;

        (new ZohoConnections($this->connections))->updateSettings($connection, static fn (array $s) => array_filter(array_replace($s, [
            'data_centre' => $dc->value,
            'accounts_server' => $dc->accountsUrl(),
            'api_domain' => $apiDomain,
            self::REAUTH_ANSWERED => $answered,
        ]), static fn ($value, $key) => $key !== self::REAUTH_ANSWERED || $value !== null, ARRAY_FILTER_USE_BOTH));

        return null;
    }

    protected function connectHint(): string
    {
        return 'Connect the Zoho account (Connect on this connection, or in aZoho) to use this connection.';
    }

    private static function accountsServerChoice(): OAuthEndpointChoice
    {
        return new OAuthEndpointChoice('accounts-server', DataCentre::allowedAccountsHosts(), self::TOKEN_PATH, self::REVOKE_PATH);
    }

    /**
     * The data centre and `api_domain` a new grant serves, or the reason it is refused: an unknown data centre,
     * another one than the chosen organization lives in, or an `api_domain` off Zoho's hosts.
     *
     * @param array<string, mixed> $claims
     * @return array{0: DataCentre, 1: string}|string
     */
    private function grantTarget(Connection $connection, array $claims, ?string $tokenUrl): array|string
    {
        $settings = $connection->config();
        $current = DataCentre::tryFrom(strtolower((string) ($settings['data_centre'] ?? '')));
        $dc = $tokenUrl === null ? $current : DataCentre::fromAccountsServer('https://' . parse_url($tokenUrl, PHP_URL_HOST));

        if ($dc === null) {
            return 'aZoho::global.oauth_grant_data_centre';
        }

        if ((string) ($settings['organization_id'] ?? '') !== '' && $dc !== $current) {
            return 'aZoho::global.oauth_grant_other_data_centre';
        }

        try {
            return [$dc, ZohoClientConfig::checkApiDomain(($claims['api_domain'] ?? '') === '' ? null : $claims['api_domain'], $dc)];
        } catch (ConfigurationException) {
            return 'aZoho::global.oauth_grant_api_domain';
        }
    }

    private function clientFromEnvironment(Connection $connection): bool
    {
        $credentials = $connection->hasCredentials() ? $this->connections->credentials($connection->id()) : [];

        if (trim((string) ($credentials['client_id'] ?? '')) !== '') {
            return false;
        }

        try {
            ClientCredentials::resolve([], ($this->clients)()->package());

            return true;
        } catch (\Elcreator\aZoho\Exceptions\OAuthException) {
            return false;
        }
    }
}
