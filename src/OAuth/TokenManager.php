<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\OAuth;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\StatusTransitionException;
use Elcreator\aZoho\Exceptions\OAuthException;
use Elcreator\aZoho\Exceptions\ZohoAuthException;
use Elcreator\aZoho\Http\AccessTokenProvider;
use Elcreator\aZoho\Support\Clock;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * The access token of one connection (§6.5), shared by every process of the site.
 *
 * - A token this instance holds is used while it is valid for more than 120 s, the connection
 *   is still usable, its credentials are the revision the token came from and it is still the
 *   stored access token (two reads per call: another process may have disabled, disconnected,
 *   refreshed or reconnected it; aFina's OAuth writer leaves the revision as it is).
 * - Otherwise, under the kernel connection lock (KR-2): the credentials are read again, and a
 *   token another process stored meanwhile is used; only if there is none is the refresh token
 *   spent. The new token is stored in aFina's OAuth layout ({@see ZohoGrant}), which adopts a grant of
 *   aZoho 0.1.7 first.
 *   So many workers on an expired token cause one refresh (single flight), which keeps a busy
 *   site under Zoho's per-refresh-token mint limit.
 * - A forced refresh (Zoho answered 401) skips a stored token only if it is the one refused.
 * - Zoho refusing the refresh token moves the connection to `needs_reauth` (reason
 *   `AZOHO_REAUTH`, config revision untouched) and throws ZohoAuthException, which
 *   OutcomeMapper turns into an inactive wait for the deliveries.
 *
 * The refresh is an HTTP call inside a database transaction. Call this outside
 * `OperationRunner::run` (warm the token before an operation), never in a caller's transaction.
 */
final class TokenManager implements AccessTokenProvider
{
    public const MARGIN_SECONDS = 120;
    public const REAUTH_REASON = 'AZOHO_REAUTH';

    /** Statuses in which a token may be minted. */
    private const USABLE = ['active', 'degraded'];

    private ?string $token = null;

    private ?\DateTimeImmutable $expiresAt = null;

    /** Credentials revision the held token was read or stored at. */
    private ?int $revision = null;

    private readonly Clock $clock;

    private readonly LoggerInterface $logger;

    /** @param array<string, mixed> $package `cms.settings.aZoho` */
    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly ZohoAccounts $accounts,
        private readonly string $connectionId,
        private readonly array $package = [],
        ?Clock $clock = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->clock = $clock ?? new Clock();
        $this->logger = $logger ?? new NullLogger();
    }

    public function accessToken(bool $forceRefresh = false): string
    {
        if (!$forceRefresh && $this->token !== null && $this->fresh($this->expiresAt)) {
            $current = $this->connections->get($this->connectionId);

            if (in_array($current->status(), self::USABLE, true) && $current->credentialsRevision() === $this->revision
                && hash_equals((string) ($this->connections->credentials($this->connectionId)[ZohoGrant::ACCESS_TOKEN] ?? ''), $this->token)) {
                return $this->token;
            }
        }

        $refused = $forceRefresh ? $this->token : null;
        [$outcome, $detail] = $this->connections->withLock($this->connectionId, fn (Connection $c) => $this->underLock($c, $refused));

        if ($outcome === 'token') {
            [$this->token, $this->expiresAt, $this->revision] = $detail;

            return $this->token;
        }

        $this->forget();

        if ($outcome === 'reauth') {
            // After the lock: a throw inside it would roll the status change back.
            $this->markReauth($detail);
        }

        throw $detail;
    }

    /** Forgets the token this instance holds, e.g. after a disconnect. */
    public function forget(): void
    {
        $this->token = $this->expiresAt = $this->revision = null;
    }

    /**
     * Never throws a ZohoAuthException itself: returning it lets the caller change the status
     * after the lock is released.
     *
     * @return array{0: 'token', 1: array{0: string, 1: \DateTimeImmutable, 2: int}}|array{0: 'reauth'|'refused', 1: ZohoAuthException}
     */
    private function underLock(Connection $connection, ?string $refused): array
    {
        if (!in_array($connection->status(), self::USABLE, true)) {
            return ['refused', new ZohoAuthException(ZohoAuthException::NOT_CONNECTED,
                "The Zoho connection is {$connection->status()}; reconnect it first.", ['status' => $connection->status()])];
        }

        $credentials = ZohoGrant::adopt($this->connections, $connection, $this->connections->credentials($this->connectionId), $this->package);
        $connection = $this->connections->get($this->connectionId);
        $stored = (string) ($credentials[ZohoGrant::ACCESS_TOKEN] ?? '');
        $storedUntil = ZohoGrant::expiresAt($credentials);

        if ($stored !== '' && $this->fresh($storedUntil) && $stored !== $refused) {
            return ['token', [$stored, $storedUntil, $connection->credentialsRevision()]];
        }

        $refreshToken = (string) ($credentials[ZohoGrant::REFRESH_TOKEN] ?? '');

        if ($refreshToken === '') {
            return ['reauth', new ZohoAuthException(ZohoAuthException::REAUTH, 'The connection holds no refresh token.')];
        }

        try {
            $client = ClientCredentials::resolve($credentials, $this->package);
        } catch (OAuthException $e) {
            // This process lacks the client (e.g. no AZOHO_CLIENT_ID in a CLI worker): no status change for everyone.
            return ['refused', new ZohoAuthException(ZohoAuthException::NOT_CONNECTED, $e->getMessage())];
        }

        try {
            $grant = $this->accounts->refresh(DataCentre::fromConfig($connection->config()['data_centre'] ?? null), $client->clientId, $client->clientSecret, $refreshToken);
        } catch (ZohoAuthException $e) {
            return ['reauth', $e];
        }

        // Nested in withLock this is a savepoint of the same transaction.
        $updated = ZohoGrant::store($this->connections, $this->connectionId, ZohoGrant::refreshed($grant, $this->clock->now()));

        return ['token', [$grant->accessToken, $grant->expiresAt, $updated->credentialsRevision()]];
    }

    private function markReauth(ZohoAuthException $cause): void
    {
        try {
            $this->connections->transitionStatus($this->connectionId, 'needs_reauth', self::REAUTH_REASON, self::USABLE);
        } catch (StatusTransitionException) {
            // Paused or disabled meanwhile: that status stays, the deliveries wait either way.
        }

        $this->logger->warning('azoho.oauth.reauth', ['connection_id' => $this->connectionId, 'error_code' => $cause->errorCode, 'error' => $cause->getMessage()]);
    }

    private function fresh(?\DateTimeImmutable $until): bool
    {
        return $until !== null && $until->getTimestamp() - $this->clock->now()->getTimestamp() > self::MARGIN_SECONDS;
    }
}
