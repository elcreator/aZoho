<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Connections;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\OAuth\OAuthEndpointChoice;
use Elcreator\aFina\Connections\OAuth\OAuthProfile;
use Elcreator\aFina\Connections\OAuth\TokenEndpointVetoingConnectionSource;
use Elcreator\aZoho\Exceptions\ConfigurationException;
use Elcreator\aZoho\Http\ZohoClientConfig;
use Elcreator\aZoho\OAuth\ClientCredentials;
use Elcreator\aZoho\OAuth\DataCentre;
use Elcreator\aZoho\OAuth\Scopes;

/**
 * The Zoho kind with aFina's Connect (K47, K74, K75): aFina runs the authorization code flow through its own
 * callback, picks the token endpoint of the owner's data centre from Zoho's `accounts-server` and stores the grant
 * where aZoho reads it ({@see \Elcreator\aZoho\OAuth\ZohoGrant}). aZoho keeps the token refresh, which also serves an
 * OAuth client from the environment.
 *
 * Made by {@see ZohoConnectionSource::make()} only on an aFina with the token endpoint choice; this file is never
 * loaded on an older one, which lacks its interfaces.
 */
final class ZohoOAuthConnectionSource extends ZohoConnectionSource implements TokenEndpointVetoingConnectionSource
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
            tokenEndpoint: new OAuthEndpointChoice('accounts-server', DataCentre::allowedAccountsHosts(), self::TOKEN_PATH, self::REVOKE_PATH),
        );
    }

    /**
     * Refuses a grant of another data centre than the chosen organization lives in, and one whose `api_domain` is
     * not a Zoho host. An accepted grant records its data centre and `api_domain` in the settings, which the check
     * aFina runs next reads. Whether the new login reaches the organization is that check's to find out.
     */
    public function acceptGrantFrom(Connection $connection, array $claims, ?string $tokenUrl): ?string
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
            $apiDomain = ZohoClientConfig::checkApiDomain(($claims['api_domain'] ?? '') === '' ? null : $claims['api_domain'], $dc);
        } catch (ConfigurationException) {
            return 'aZoho::global.oauth_grant_api_domain';
        }

        (new ZohoConnections($this->connections))->updateSettings($connection, static fn (array $s) => array_replace($s, [
            'data_centre' => $dc->value,
            'accounts_server' => $dc->accountsUrl(),
            'api_domain' => $apiDomain,
        ]));

        return null;
    }

    protected function connectHint(): string
    {
        return 'Connect the Zoho account (Connect on this connection, or in aZoho) to use this connection.';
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
