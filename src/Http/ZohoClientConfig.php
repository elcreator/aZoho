<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Http;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aZoho\Exceptions\ConfigurationException;
use Elcreator\aZoho\OAuth\DataCentre;

/**
 * What ZohoHttpClient needs to know about one connection, validated when it is built: an
 * unknown data centre, a foreign `api_domain` or a missing organization fail here, before any
 * request. Settings resolve connection (`azoho` overrides) > package config > default.
 *
 * An account-level config (`forAccount()`) has no organization yet: its client may only read
 * `/organizations`, which is how the organization gets chosen.
 */
final readonly class ZohoClientConfig
{
    private const API_DOMAIN = '~^https://(www\.)?zohoapis\.[a-z.]+$~';

    public string $apiDomain;

    public function __construct(
        public string $connectionId,
        public DataCentre $dataCentre,
        public string $organizationId,
        ?string $apiDomain = null,
        public float $timeout = 30.0,
        public float $connectTimeout = 10.0,
        public int $perMinute = 80,
        public int $perDay = 1800,
        public \DateTimeZone $timeZone = new \DateTimeZone('UTC'),
        public bool $logReads = false,
        public bool $accountLevel = false,
    ) {
        if ($accountLevel ? $organizationId !== '' : preg_match('~^[A-Za-z0-9]{1,32}$~', $organizationId) !== 1) {
            throw new ConfigurationException(ConfigurationException::ORGANIZATION, 'The connection has no valid Zoho organization selected.', ['connection_id' => $connectionId]);
        }

        $this->apiDomain = self::checkApiDomain($apiDomain, $dataCentre);

        if ($timeout <= 0 || $connectTimeout <= 0 || $perMinute < 1 || $perDay < 1) {
            throw new \InvalidArgumentException('Timeouts and rate limits must be positive.');
        }
    }

    /**
     * @param array<string, mixed> $connection the connection's plain settings (§6.3)
     * @param array<string, mixed> $package `cms.settings.aZoho`
     */
    public static function fromArray(string $connectionId, array $connection, array $package = [], bool $accountLevel = false): self
    {
        $setting = static function (string $key, mixed $default) use ($connection, $package): mixed {
            $overrides = is_array($connection['azoho'] ?? null) ? $connection['azoho'] : [];

            return $overrides[$key] ?? self::dig($overrides, $key) ?? self::dig($package, $key) ?? $default;
        };

        $zone = $connection['organization']['time_zone'] ?? null;

        try {
            $timeZone = new \DateTimeZone(is_string($zone) && $zone !== '' ? $zone : 'UTC');
        } catch (\Exception) {
            $timeZone = new \DateTimeZone('UTC');
        }

        $apiDomain = $connection['api_domain'] ?? null;

        return new self(
            $connectionId,
            DataCentre::fromConfig($connection['data_centre'] ?? null),
            $accountLevel ? '' : (string) ($connection['organization_id'] ?? ''),
            is_string($apiDomain) && $apiDomain !== '' ? $apiDomain : null,
            (float) $setting('http.timeout', 30),
            (float) $setting('http.connect_timeout', 10),
            (int) $setting('rate.per_minute', 80),
            (int) $setting('rate.per_day', 1800),
            $timeZone,
            filter_var($setting('log.reads', false), FILTER_VALIDATE_BOOL),
            $accountLevel,
        );
    }

    /**
     * A config without organization, for listing the organizations of the connection's Zoho login.
     *
     * @param array<string, mixed> $connection
     * @param array<string, mixed> $package
     */
    public static function forAccount(string $connectionId, array $connection, array $package = []): self
    {
        return self::fromArray($connectionId, $connection, $package, true);
    }

    /** @param array<string, mixed> $package `cms.settings.aZoho` */
    public static function fromConnection(Connection $connection, array $package = []): self
    {
        return self::fromArray($connection->id(), $connection->config(), $package);
    }

    public function booksBase(): string
    {
        return $this->dataCentre->booksBase($this->apiDomain);
    }

    /** The validated `api_domain` (lower case, no trailing slash), or the data centre default for null. */
    public static function checkApiDomain(?string $apiDomain, DataCentre $dataCentre): string
    {
        if ($apiDomain === null) {
            return $dataCentre->apiDomain();
        }

        $apiDomain = rtrim(strtolower(trim($apiDomain)), '/');
        $host = (string) parse_url($apiDomain, PHP_URL_HOST);
        // Stricter than the §30.4 pattern alone, which would also pass `zohoapis.evil.com`.
        $zohoHosts = array_merge(...array_map(static fn (string $h) => [$h, substr($h, 4)], DataCentre::allowedApiHosts()));
        $allowed = preg_match(self::API_DOMAIN, $apiDomain) === 1
            && $apiDomain === 'https://' . $host
            && in_array($host, $zohoHosts, true);

        if (!$allowed) {
            throw new ConfigurationException(ConfigurationException::API_DOMAIN, 'The connection\'s Zoho API domain is not a Zoho host.', ['data_centre' => $dataCentre->value]);
        }

        return $apiDomain;
    }

    private static function dig(array $values, string $key): mixed
    {
        foreach (explode('.', $key) as $part) {
            if (!is_array($values) || !array_key_exists($part, $values)) {
                return null;
            }

            $values = $values[$part];
        }

        return $values;
    }
}
