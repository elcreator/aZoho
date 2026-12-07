<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\OAuth;

use Elcreator\aZoho\Exceptions\OAuthException;

/**
 * The OAuth client of a connection (§6.2): its own encrypted `client_id`/`client_secret` win,
 * else the environment variables named by `client.id_env`/`client.secret_env`, read through
 * getenv() at use time and never copied anywhere.
 */
final readonly class ClientCredentials
{
    private function __construct(public string $clientId, public string $clientSecret)
    {
    }

    /**
     * @param array<string, string> $credentials the connection's decrypted credentials
     * @param array<string, mixed> $package `cms.settings.aZoho`
     * @throws OAuthException CLIENT_MISSING
     */
    public static function resolve(array $credentials, array $package): self
    {
        $id = trim((string) ($credentials['client_id'] ?? '')) ?: self::env($package['client']['id_env'] ?? 'AZOHO_CLIENT_ID');
        $secret = (string) ($credentials['client_secret'] ?? '') ?: self::env($package['client']['secret_env'] ?? 'AZOHO_CLIENT_SECRET');

        if ($id === '' || $secret === '') {
            throw new OAuthException(OAuthException::CLIENT_MISSING, 'No Zoho OAuth client id and secret: set them on the connection or in the environment.');
        }

        return new self($id, $secret);
    }

    private static function env(mixed $name): string
    {
        if (!is_string($name) || $name === '') {
            return '';
        }

        $value = getenv($name);

        return is_string($value) ? trim($value) : '';
    }
}
