<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\OAuth;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\OAuth\OAuthCredentials;

/**
 * Where a Zoho grant lives in the connection's credentials: under the keys of aFina's OAuth (K47), whoever wrote it
 * (aFina's Connect, aZoho's self-client or its deprecated callback, a refresh). The key names are spelled out here,
 * so an aFina without its own OAuth stores the same layout.
 *
 * - `expires_at`: unix seconds; `oauth_issued_at`: when the access token was stored.
 * - `oauth_scope`: the scopes Zoho listed, comma-separated; absent when it listed none.
 * - `oauth_claims`: JSON with the `api_domain` of the last token answer.
 * - `grant_client`: aFina's hash of the client id the grant belongs to.
 *
 * aZoho 0.1.7 kept `access_token_expires_at` (ISO 8601), `api_domain` and `granted_scopes` instead. Such a grant is
 * adopted (`adoption()`) the first time aZoho reads it under the row lock: the token refresh or the check. No
 * migration does it, as decrypting the credentials needs the site's key and the environment's OAuth client, which a
 * deploy step may lack; and the refresh token itself never moves, so the connection keeps working without a reconnect.
 */
final class ZohoGrant
{
    public const ACCESS_TOKEN = 'access_token';
    public const REFRESH_TOKEN = 'refresh_token';
    public const EXPIRES_AT = 'expires_at';
    public const ISSUED_AT = 'oauth_issued_at';
    public const GRANT_CLIENT = 'grant_client';
    public const SCOPE = 'oauth_scope';
    public const CLAIMS = 'oauth_claims';
    public const TOKEN_URL = 'oauth_token_url';

    /** The aZoho 0.1.7 keys a stored grant may still carry. */
    public const LEGACY = ['access_token_expires_at', 'api_domain', 'granted_scopes'];

    /** Every key of a grant, current and legacy: what a disconnect wipes. */
    public const KEYS = [self::ACCESS_TOKEN, self::REFRESH_TOKEN, self::EXPIRES_AT, self::ISSUED_AT, self::GRANT_CLIENT, self::SCOPE, self::CLAIMS, self::TOKEN_URL, ...self::LEGACY];

    /**
     * The credentials update that stores a new grant (a connect): the token URL aFina may have recorded for an
     * earlier grant goes, as the connection's data centre now names the token endpoint.
     *
     * @param list<string>|null $scopes the scopes Zoho listed, null when it listed none
     * @return array<string, ?string>
     */
    public static function connected(TokenGrant $grant, string $clientId, ?array $scopes, \DateTimeImmutable $now): array
    {
        return [
            self::REFRESH_TOKEN => $grant->refreshToken,
            self::GRANT_CLIENT => self::clientHash($clientId),
            self::SCOPE => $scopes === null ? null : implode(',', $scopes),
            self::TOKEN_URL => null,
        ] + self::refreshed($grant, $now) + array_fill_keys(self::LEGACY, null);
    }

    /**
     * The credentials update after a refresh: Zoho sends no new refresh token and no scopes.
     *
     * @return array<string, ?string>
     */
    public static function refreshed(TokenGrant $grant, \DateTimeImmutable $now): array
    {
        return [
            self::ACCESS_TOKEN => $grant->accessToken,
            self::EXPIRES_AT => (string) $grant->expiresAt->getTimestamp(),
            self::ISSUED_AT => (string) $now->getTimestamp(),
            self::CLAIMS => json_encode(['api_domain' => $grant->apiDomain], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ];
    }

    /**
     * The update that rewrites an aZoho 0.1.7 grant in this layout, or null when the credentials hold none. The
     * tokens stay as they are.
     *
     * @param array<string, string> $credentials
     * @param string $clientId the client the grant was issued to, empty when unknown here
     * @return array<string, ?string>|null
     */
    public static function adoption(array $credentials, string $clientId): ?array
    {
        if (array_intersect(self::LEGACY, array_keys($credentials)) === []) {
            return null;
        }

        $expires = self::time($credentials['access_token_expires_at'] ?? null);
        $apiDomain = (string) ($credentials['api_domain'] ?? '');
        $scopes = Scopes::parse((string) ($credentials['granted_scopes'] ?? ''));

        return array_fill_keys(self::LEGACY, null) + array_filter([
            self::EXPIRES_AT => ($credentials[self::EXPIRES_AT] ?? '') === '' && $expires !== null ? (string) $expires->getTimestamp() : null,
            self::SCOPE => ($credentials[self::SCOPE] ?? '') === '' && $scopes !== [] ? implode(',', $scopes) : null,
            self::CLAIMS => ($credentials[self::CLAIMS] ?? '') === '' && $apiDomain !== '' ? json_encode(['api_domain' => $apiDomain], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) : null,
            self::GRANT_CLIENT => ($credentials[self::GRANT_CLIENT] ?? '') === '' && $clientId !== '' ? self::clientHash($clientId) : null,
        ], static fn (?string $value) => $value !== null);
    }

    /**
     * Adopts an aZoho 0.1.7 grant; the caller holds the row lock. Returns the credentials as stored now.
     *
     * @param array<string, string> $credentials
     * @param array<string, mixed> $package `cms.settings.aZoho`, for a client from the environment
     * @return array<string, string>
     */
    public static function adopt(ConnectionRepository $connections, Connection $connection, array $credentials, array $package): array
    {
        $client = '';

        try {
            $client = ClientCredentials::resolve($credentials, $package)->clientId;
        } catch (\Elcreator\aZoho\Exceptions\OAuthException) {
            // No client in this process: the grant is adopted without it.
        }

        $update = self::adoption($credentials, $client);

        if ($update === null) {
            return $credentials;
        }

        // Removing the legacy keys raises credentials_revision once; aFina's own writer takes only its keys.
        $connections->replaceCredentials($connection->id(), $connections->get($connection->id())->credentialsRevision(), $update);

        return $connections->credentials($connection->id());
    }

    /**
     * Stores a grant update: through aFina's OAuth writer where it has one and takes every key, which leaves
     * credentials_revision alone, so a manager's open form still saves after a token refresh.
     *
     * @param array<string, ?string> $update
     */
    public static function store(ConnectionRepository $connections, string $connectionId, array $update): Connection
    {
        if (method_exists($connections, 'replaceOAuthCredentials') && class_exists(OAuthCredentials::class)
            && array_diff(array_keys($update), OAuthCredentials::KEYS) === []) {
            return $connections->replaceOAuthCredentials($connectionId, $update);
        }

        return $connections->replaceCredentials($connectionId, $connections->get($connectionId)->credentialsRevision(), $update);
    }

    /** @param array<string, string> $credentials */
    public static function expiresAt(array $credentials): ?\DateTimeImmutable
    {
        $at = (string) ($credentials[self::EXPIRES_AT] ?? '');

        if ($at !== '' && ctype_digit($at)) {
            return (new \DateTimeImmutable('@' . $at))->setTimezone(new \DateTimeZone('UTC'));
        }

        return self::time($credentials['access_token_expires_at'] ?? null);
    }

    /**
     * The scopes Zoho listed for the grant, or null when it listed none.
     *
     * @param array<string, string> $credentials
     * @return list<string>|null
     */
    public static function scopes(array $credentials): ?array
    {
        $scopes = Scopes::parse((string) ($credentials[self::SCOPE] ?? $credentials['granted_scopes'] ?? ''));

        return $scopes === [] ? null : $scopes;
    }

    /** @param array<string, string> $credentials */
    public static function apiDomain(array $credentials): ?string
    {
        $claims = json_decode((string) ($credentials[self::CLAIMS] ?? ''), true);
        $domain = is_array($claims) && is_string($claims['api_domain'] ?? null) ? $claims['api_domain'] : (string) ($credentials['api_domain'] ?? '');

        return $domain === '' ? null : $domain;
    }

    /** aFina's hash of a client id, so its Connect card tells the grant belongs to the connection's client. */
    public static function clientHash(string $clientId): ?string
    {
        return class_exists(OAuthCredentials::class) && $clientId !== '' ? OAuthCredentials::clientHash($clientId) : null;
    }

    private static function time(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }
}
