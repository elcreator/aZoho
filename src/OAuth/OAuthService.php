<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\OAuth;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\OAuthException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Http\ZohoClientFactory;
use Elcreator\aZoho\Support\SiteUrls;
use Elcreator\aZoho\Support\SoftEvents;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Connecting and disconnecting a Zoho account (§7).
 *
 * - Server-based: `start()` gives the authorize URL with a one-time state; `callback()` checks
 *   the state, the manager and the `accounts-server`, exchanges the code and stores the grant.
 * - Self-client: `selfClient()` exchanges a code pasted from the Zoho API console.
 * - A stored grant activates the connection; if Zoho lists fewer scopes than required it waits
 *   in `needs_reauth` (`AZOHO_SCOPE_MISSING`). The organization is chosen afterwards (§8).
 * - `disconnect()` disables the connection, revokes the refresh token at Zoho (a failure is
 *   logged and does not stop the disconnect) and wipes the tokens.
 */
final class OAuthService
{
    public const CALLBACK_ROUTE = SiteUrls::CALLBACK_PATH;
    public const SCOPE_REASON = 'AZOHO_SCOPE_MISSING';
    public const DISCONNECT_REASON = 'AZOHO_DISCONNECTED';

    /** Credential keys a disconnect wipes; the OAuth client stays unless forgotten too. */
    public const GRANT_KEYS = ['refresh_token', 'access_token', 'access_token_expires_at', 'api_domain', 'granted_scopes', 'webhook_secret', 'webhook_path_token'];

    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly ZohoConnections $connections,
        private readonly ZohoClientFactory $clients,
        private readonly OAuthStates $states,
        private readonly SiteUrls $urls = new SiteUrls(),
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * @param string|null $dataCentre the DC the manager picked; null keeps the connection's
     * @throws AZohoException ConnectionStateException NOT_FOUND, OAuthException CLIENT_MISSING, ConfigurationException
     */
    public function start(string $connectionId, int $userId, ?string $dataCentre = null): string
    {
        $connection = $this->connections->get($connectionId);
        $client = ClientCredentials::resolve($this->credentials($connection), $this->clients->package());
        $dc = DataCentre::fromConfig($dataCentre !== null && $dataCentre !== '' ? $dataCentre : ($connection->config()['data_centre'] ?? null));
        $redirectUri = $this->urls->callback();
        $state = $this->states->create($connection->id(), $userId, $dc, $redirectUri, (int) ($this->clients->package()['oauth']['state_ttl_seconds'] ?? 600));

        return $dc->accountsUrl() . '/oauth/v2/auth?' . http_build_query([
            'scope' => Scopes::scopeString(),
            'client_id' => $client->clientId,
            'response_type' => 'code',
            'access_type' => 'offline',
            'prompt' => 'consent',
            'redirect_uri' => $redirectUri,
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Handles `GET azoho/oauth/callback`. Never throws: the outcome becomes a redirect to the
     * module page. A refused state, manager or accounts host also fires `azoho.WebhookRejected`.
     *
     * @param array<string, mixed> $query the callback's query parameters
     * @param int $sessionUser the manager of the browser session, 0 for none
     * @return array{connection_id: ?string, error: ?string} error is an aZoho error code
     */
    public function callback(array $query, int $sessionUser = 0): array
    {
        try {
            return $this->handleCallback($query, $sessionUser);
        } catch (\Throwable $e) {
            // A database or kernel failure: the public route answers with a redirect, never a 500.
            $this->logger->error('azoho.oauth.callback', ['exception' => $e::class]);

            return ['connection_id' => null, 'error' => TransientException::OAUTH];
        }
    }

    /** @return array{connection_id: ?string, error: ?string} */
    private function handleCallback(array $query, int $sessionUser): array
    {
        try {
            $bound = $this->states->consume(self::param($query, 'state'));
        } catch (OAuthException $e) {
            return $this->rejected(null, $e->errorCode);
        }

        $connectionId = $bound['connection_id'];

        // The state is the authorization; a manager session, if any, must be the one that started it.
        if ($sessionUser > 0 && $sessionUser !== $bound['user_id']) {
            return $this->rejected($connectionId, OAuthException::USER_MISMATCH);
        }

        $dc = DataCentre::tryFrom($bound['data_centre']) ?? DataCentre::EU;
        $accountsServer = self::param($query, 'accounts-server');

        if ($accountsServer !== '') {
            // It may name another DC than the one picked; the code belongs to that one.
            $dc = DataCentre::fromAccountsServer($accountsServer);

            if ($dc === null) {
                return $this->rejected($connectionId, OAuthException::ACCOUNTS_HOST);
            }
        }

        if (self::param($query, 'error') !== '') {
            return ['connection_id' => $connectionId, 'error' => OAuthException::ACCESS_DENIED];
        }

        try {
            $code = self::param($query, 'code');

            if ($code === '') {
                throw new OAuthException(OAuthException::CODE_REJECTED, 'The callback carries no grant code.');
            }

            $this->exchange($this->connections->get($connectionId), $dc, $code, $bound['redirect_uri']);
        } catch (AZohoException $e) {
            $this->logger->warning('azoho.oauth.callback', ['connection_id' => $connectionId, 'error_code' => $e->errorCode, 'error' => $e->getMessage()]);

            return ['connection_id' => $connectionId, 'error' => $e->errorCode];
        }

        return ['connection_id' => $connectionId, 'error' => null];
    }

    /**
     * Exchanges a self-client grant code (§7.3), without a redirect URI.
     *
     * @throws AZohoException OAuthException, ConnectionStateException, ConfigurationException, TransientException
     */
    public function selfClient(string $connectionId, string $dataCentre, string $code): Connection
    {
        $code = trim($code);

        if ($code === '') {
            throw new OAuthException(OAuthException::CODE_REJECTED, 'Paste the grant code from the Zoho API console.');
        }

        return $this->exchange($this->connections->get($connectionId), DataCentre::fromConfig($dataCentre), $code, null);
    }

    /**
     * §7.5: disabled first (no new deliveries), then the revoke, then the wipe.
     *
     * @return array{connection: Connection, revoked: ?bool} revoked is null when there was no refresh token
     */
    public function disconnect(string $connectionId, bool $forgetClient = false): array
    {
        $connection = $this->connections->get($connectionId);
        $repository = $this->connections->repository();
        $repository->transitionStatus($connection->id(), 'disabled', self::DISCONNECT_REASON);
        $credentials = $this->credentials($connection);
        $refreshToken = (string) ($credentials['refresh_token'] ?? '');
        $revoked = null;

        if ($refreshToken !== '') {
            try {
                $this->clients->accounts()->revoke(DataCentre::fromConfig($connection->config()['data_centre'] ?? null), $refreshToken);
                $revoked = true;
            } catch (AZohoException $e) {
                $revoked = false;
                $this->logger->warning('azoho.oauth.revoke_failed', ['connection_id' => $connection->id(), 'error_code' => $e->errorCode, 'error' => $e->getMessage()]);
            }
        }

        $wipe = array_fill_keys([...self::GRANT_KEYS, ...($forgetClient ? ['client_id', 'client_secret'] : [])], null);
        $connection = $repository->withLock($connection->id(), static fn (Connection $c) => $repository->replaceCredentials($c->id(), $c->credentialsRevision(), $wipe));
        $this->clients->tokens($connection->id())->forget();

        return ['connection' => $connection, 'revoked' => $revoked];
    }

    private function exchange(Connection $connection, DataCentre $dc, string $code, ?string $redirectUri): Connection
    {
        $client = ClientCredentials::resolve($this->credentials($connection), $this->clients->package());
        $grant = $this->clients->accounts()->exchange($dc, $client->clientId, $client->clientSecret, $code, $redirectUri);
        $missing = $grant->scopes === null ? [] : Scopes::missing($grant->scopes);
        $repository = $this->connections->repository();

        // Tokens, settings and status in one transaction: a half-stored grant never shows.
        $connection = $repository->withLock($connection->id(), function (Connection $c) use ($repository, $grant, $dc, $missing) {
            $repository->replaceCredentials($c->id(), $c->credentialsRevision(), $grant->credentials() + [
                'granted_scopes' => implode(',', $grant->scopes ?? Scopes::required()),
            ]);
            $this->connections->updateSettings($c, static fn (array $settings) => array_replace($settings, [
                'data_centre' => $dc->value,
                'accounts_server' => $dc->accountsUrl(),
                'api_domain' => $grant->apiDomain,
            ]));

            return $missing === []
                ? $repository->transitionStatus($c->id(), 'active')
                : $repository->transitionStatus($c->id(), 'needs_reauth', self::SCOPE_REASON);
        });
        $this->clients->tokens($connection->id())->forget();

        if ($missing !== []) {
            $this->logger->warning('azoho.oauth.scope_missing', ['connection_id' => $connection->id(), 'missing' => $missing]);
        }

        return $connection;
    }

    /** @return array{connection_id: ?string, error: string} */
    private function rejected(?string $connectionId, string $errorCode): array
    {
        SoftEvents::webhookRejected(self::CALLBACK_ROUTE, substr($errorCode, strlen('azoho.oauth.')));

        return ['connection_id' => $connectionId, 'error' => $errorCode];
    }

    /** @return array<string, string> */
    private function credentials(Connection $connection): array
    {
        return $this->connections->repository()->credentials($connection->id());
    }

    private static function param(array $query, string $name): string
    {
        $value = $query[$name] ?? '';

        return is_string($value) ? trim($value) : '';
    }
}
