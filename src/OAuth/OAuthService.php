<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\OAuth;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\ConnectionStateException;
use Elcreator\aZoho\Exceptions\OAuthException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Http\ZohoClientFactory;
use Elcreator\aZoho\Organization\OrganizationClaims;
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
 * - A grant that replaces another on a connection with an organization is checked first: the
 *   organization stays only if the grant is for the same data centre, the new login lists it
 *   and the claim on it holds. Otherwise it is cleared for a new choice, or, when the connection
 *   has Zoho documents, the grant is refused and revoked and nothing is stored. A grant short of
 *   scopes, which may not list organizations, is checked for the data centre only: it leaves the
 *   connection in `needs_reauth`, so the full check runs on the reconnect that completes it.
 * - After a stored grant the connection is checked through the kernel, so its card shows the new state.
 * - `disconnect()` disables the connection, revokes the refresh token at Zoho (a failure is
 *   logged and does not stop the disconnect) and wipes the tokens.
 */
final class OAuthService
{
    public const CALLBACK_ROUTE = SiteUrls::CALLBACK_PATH;
    public const SCOPE_REASON = 'AZOHO_SCOPE_MISSING';
    public const DISCONNECT_REASON = 'AZOHO_DISCONNECTED';

    /** Credential keys a disconnect wipes; the OAuth client stays unless forgotten too. */
    public const GRANT_KEYS = [...ZohoGrant::KEYS, 'webhook_secret', 'webhook_path_token'];

    private readonly LoggerInterface $logger;

    private readonly OrganizationClaims $claims;

    public function __construct(
        private readonly ZohoConnections $connections,
        private readonly ZohoClientFactory $clients,
        private readonly OAuthStates $states,
        private readonly SiteUrls $urls = new SiteUrls(),
        ?LoggerInterface $logger = null,
        ?OrganizationClaims $claims = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
        $this->claims = $claims ?? new OrganizationClaims($connections, $clients->clock());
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
     * module page. A refused state, manager or accounts host also fires `azoho.WebhookRejected`,
     * except a state aZoho does not know when the caller passes it on.
     *
     * @param array<string, mixed> $query the callback's query parameters
     * @param int $sessionUser the manager of the browser session, 0 for none
     * @param bool $forwardsUnknown the caller hands a STATE_INVALID outcome to aFina's callback, so it is no rejection
     * @return array{connection_id: ?string, error: ?string} error is an aZoho error code
     */
    public function callback(array $query, int $sessionUser = 0, bool $forwardsUnknown = false): array
    {
        try {
            return $this->handleCallback($query, $sessionUser, $forwardsUnknown);
        } catch (\Throwable $e) {
            // A database or kernel failure: the public route answers with a redirect, never a 500.
            $this->logger->error('azoho.oauth.callback', ['exception' => $e::class]);

            return ['connection_id' => null, 'error' => TransientException::OAUTH];
        }
    }

    /** @return array{connection_id: ?string, error: ?string} */
    private function handleCallback(array $query, int $sessionUser, bool $forwardsUnknown): array
    {
        try {
            $bound = $this->states->consume(self::param($query, 'state'));
        } catch (OAuthException $e) {
            if ($forwardsUnknown && $e->errorCode === OAuthException::STATE_INVALID) {
                return ['connection_id' => null, 'error' => $e->errorCode];
            }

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

        try {
            // The HTTP listing stays outside the lock; what it means is decided under it.
            $reachable = $missing === [] && (string) ($connection->config()['organization_id'] ?? '') !== ''
                ? $this->reachableOrganizations($connection, $dc, $grant)
                : null;

            // Tokens, settings, claim and status in one transaction: a half-stored grant never shows.
            $connection = $repository->withLock($connection->id(), function (Connection $c) use ($repository, $grant, $dc, $missing, $reachable, $client) {
                $clear = !$this->keepsOrganization($c, $dc, $missing === [] ? $reachable ?? [] : null);
                // The same layout aFina's Connect writes: either path refreshes and revokes the other's grant.
                ZohoGrant::store($repository, $c->id(), ZohoGrant::connected($grant, $client->clientId, $grant->scopes ?? Scopes::required(), $this->clients->clock()->now()));
                $this->connections->updateSettings($c, static function (array $settings) use ($dc, $grant, $clear) {
                    if ($clear) {
                        // Null, not removed: a config sync fills in only keys that are missing.
                        unset($settings['organization'], $settings['org_snapshot']);
                        $settings['organization_id'] = null;
                    }

                    return array_replace($settings, [
                        'data_centre' => $dc->value,
                        'accounts_server' => $dc->accountsUrl(),
                        'api_domain' => $grant->apiDomain,
                    ]);
                });

                if ($clear) {
                    $this->claims->release($c->id());
                }

                return $missing === []
                    ? $repository->transitionStatus($c->id(), 'active')
                    : $repository->transitionStatus($c->id(), 'needs_reauth', self::SCOPE_REASON);
            });
        } catch (\Throwable $e) {
            $this->discard($connection->id(), $dc, $grant);

            throw $e;
        }

        $this->clients->tokens($connection->id())->forget();

        if ($missing !== []) {
            $this->logger->warning('azoho.oauth.scope_missing', ['connection_id' => $connection->id(), 'missing' => $missing]);
        }

        return $this->recheck($connection);
    }

    /**
     * Records a fresh check of a new grant, so the connection card stops showing the check from before it. Best
     * effort: the grant is stored either way.
     */
    private function recheck(Connection $connection): Connection
    {
        try {
            return $this->connections->manager()->test($connection->id(), 'azoho:oauth')->connection;
        } catch (\Throwable $e) {
            $this->logger->warning('azoho.oauth.recheck_failed', ['connection_id' => $connection->id(), 'exception' => $e::class]);

            return $this->connections->get($connection->id());
        }
    }

    /**
     * Whether the organization the connection holds survives a new grant: same data centre, the
     * new login lists it and the claim on it holds. Throws when it does not but the connection
     * has documents there, which rolls the whole grant back.
     *
     * @param list<string>|null $reachable organization ids the new grant lists; null when it is
     *     short of scopes and only the data centre is checked
     * @throws ConnectionStateException ORG_UNREACHABLE
     */
    private function keepsOrganization(Connection $connection, DataCentre $dc, ?array $reachable): bool
    {
        $settings = $connection->config();
        $organizationId = (string) ($settings['organization_id'] ?? '');
        $sameDataCentre = (string) ($settings['data_centre'] ?? '') === $dc->value;

        if ($organizationId === '' || ($sameDataCentre && $reachable === null)) {
            return true;
        }

        if ($sameDataCentre && in_array($organizationId, $reachable, true)) {
            try {
                $this->claims->claim($connection, $dc->value, $organizationId);

                return true;
            } catch (ConnectionStateException $e) {
                if ($e->errorCode !== ConnectionStateException::DUPLICATE_ORG) {
                    throw $e;
                }
            }
        }

        if ($this->connections->hasDocuments($connection->id())) {
            throw new ConnectionStateException(ConnectionStateException::ORG_UNREACHABLE,
                'The new Zoho login cannot use the organization this connection has documents in.', ['organization_id' => $organizationId]);
        }

        return false;
    }

    /** @return list<string> organization ids the not yet stored grant can reach in its data centre */
    private function reachableOrganizations(Connection $connection, DataCentre $dc, TokenGrant $grant): array
    {
        $settings = array_replace($connection->config(), ['data_centre' => $dc->value, 'api_domain' => $grant->apiDomain]);
        $rows = $this->clients->forGrant($connection->id(), $settings, $grant)->get('/organizations')->data['organizations'] ?? [];

        return array_values(array_map(
            static fn (array $row) => (string) $row['organization_id'],
            array_filter(is_array($rows) ? $rows : [], static fn ($row) => is_array($row) && isset($row['organization_id'])),
        ));
    }

    /** Revokes a grant that is not stored, so Zoho does not keep an orphan refresh token. */
    private function discard(string $connectionId, DataCentre $dc, TokenGrant $grant): void
    {
        if ($grant->refreshToken === null || $grant->refreshToken === '') {
            return;
        }

        try {
            $this->clients->accounts()->revoke($dc, $grant->refreshToken);
        } catch (AZohoException $e) {
            $this->logger->warning('azoho.oauth.revoke_failed', ['connection_id' => $connectionId, 'error_code' => $e->errorCode, 'error' => $e->getMessage()]);
        }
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
