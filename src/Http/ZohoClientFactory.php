<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Http;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\ConfigurationException;
use Elcreator\aZoho\Exceptions\ZohoAuthException;
use Elcreator\aZoho\OAuth\TokenGrant;
use Elcreator\aZoho\OAuth\TokenManager;
use Elcreator\aZoho\OAuth\ZohoAccounts;
use Elcreator\aZoho\Support\Clock;
use Illuminate\Http\Client\Factory;
use Psr\Log\LoggerInterface;

/**
 * Builds the Zoho clients of a process from the container's services: the HTTP factory, the
 * ThrottleStore binding (the kernel adapter in production), one TokenManager per connection
 * (so a process mints and reuses one token per connection) and one Clock for all of them.
 */
final class ZohoClientFactory
{
    private readonly Clock $clock;

    private readonly RetryTimes $times;

    private readonly RateLimiter $limiter;

    private readonly ZohoAccounts $accounts;

    /** @var array<string, TokenManager> */
    private array $tokens = [];

    /** @param array<string, mixed> $package `cms.settings.aZoho` */
    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly Factory $http,
        private readonly ThrottleStore $throttle,
        private readonly array $package = [],
        ?Clock $clock = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->clock = $clock ?? new Clock();
        $this->times = new RetryTimes($this->clock);
        $this->limiter = new RateLimiter($this->times);
        $this->accounts = new ZohoAccounts($http, $this->clock, $logger, (float) ($package['http']['timeout'] ?? 30));
    }

    /** @return array<string, mixed> `cms.settings.aZoho` */
    public function package(): array
    {
        return $this->package;
    }

    public function clock(): Clock
    {
        return $this->clock;
    }

    public function accounts(): ZohoAccounts
    {
        return $this->accounts;
    }

    public function tokens(string $connectionId): TokenManager
    {
        return $this->tokens[$connectionId] ??= new TokenManager($this->connections, $this->accounts, $connectionId, $this->package, $this->clock, $this->logger);
    }

    /** The client of a connection with its organization selected and its choice finished. */
    public function forConnection(Connection $connection): ZohoHttpClient
    {
        if (ZohoConnections::organizationPending($connection)) {
            throw new ConfigurationException(ConfigurationException::ORGANIZATION, 'The Zoho organization chosen for the connection is not finished yet; test the connection.', ['connection_id' => $connection->id()]);
        }

        return $this->client(ZohoClientConfig::fromConnection($connection, $this->package));
    }

    /** A client that may only list the organizations of the connection's Zoho login. */
    public function forAccount(Connection $connection): ZohoHttpClient
    {
        return $this->client(ZohoClientConfig::forAccount($connection->id(), $connection->config(), $this->package));
    }

    /**
     * A client that may only list the organizations reachable with a grant not stored yet, e.g.
     * to check a reconnect before it replaces the stored one.
     *
     * @param array<string, mixed> $settings the connection's settings with the grant's data centre and `api_domain`
     */
    public function forGrant(string $connectionId, array $settings, TokenGrant $grant): ZohoHttpClient
    {
        $token = new class ($grant->accessToken) implements AccessTokenProvider {
            public function __construct(private readonly string $token)
            {
            }

            public function accessToken(bool $forceRefresh = false): string
            {
                if ($forceRefresh) {
                    throw new ZohoAuthException(ZohoAuthException::TOKEN_REJECTED, 'Zoho refused the access token it just issued.');
                }

                return $this->token;
            }
        };

        return $this->client(ZohoClientConfig::forAccount($connectionId, $settings, $this->package), $token);
    }

    private function client(ZohoClientConfig $config, ?AccessTokenProvider $tokens = null): ZohoHttpClient
    {
        return new ZohoHttpClient($config, $tokens ?? $this->tokens($config->connectionId), $this->http, $this->throttle,
            $this->logger, $this->clock, $this->times, null, $this->limiter);
    }
}
