<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\OAuth;

use Elcreator\aZoho\Exceptions\ConfigurationException;

/**
 * Zoho data centres (§6.4). Hosts marked "to verify" in docs/zoho-api-notes.md (uk API, ae and
 * cn accounts) are used as listed until checked against `accounts.zoho.com/oauth/serverinfo`.
 */
enum DataCentre: string
{
    case US = 'us';
    case EU = 'eu';
    case IN = 'in';
    case AU = 'au';
    case JP = 'jp';
    case CA = 'ca';
    case SA = 'sa';
    case UK = 'uk';
    case AE = 'ae';
    case CN = 'cn';

    /** Throws for a data centre aZoho does not know, so a bad connection fails before any request. */
    public static function fromConfig(mixed $value): self
    {
        $dc = is_string($value) ? self::tryFrom(strtolower(trim($value))) : null;

        if ($dc === null) {
            throw new ConfigurationException(ConfigurationException::DATA_CENTRE, 'Unknown Zoho data centre "' . (is_scalar($value) ? (string) $value : get_debug_type($value)) . '".');
        }

        return $dc;
    }

    public function accountsHost(): string
    {
        return match ($this) {
            self::US => 'accounts.zoho.com',
            self::EU => 'accounts.zoho.eu',
            self::IN => 'accounts.zoho.in',
            self::AU => 'accounts.zoho.com.au',
            self::JP => 'accounts.zoho.jp',
            self::CA => 'accounts.zohocloud.ca',
            self::SA => 'accounts.zoho.sa',
            self::UK => 'accounts.zoho.uk',
            self::AE => 'accounts.zoho.ae',
            self::CN => 'accounts.zoho.com.cn',
        };
    }

    public function apiHost(): string
    {
        return match ($this) {
            self::US => 'www.zohoapis.com',
            self::EU => 'www.zohoapis.eu',
            self::IN => 'www.zohoapis.in',
            self::AU => 'www.zohoapis.com.au',
            self::JP => 'www.zohoapis.jp',
            self::CA => 'www.zohoapis.ca',
            self::SA => 'www.zohoapis.sa',
            self::UK => 'www.zohoapis.uk',
            self::AE => 'www.zohoapis.ae',
            self::CN => 'www.zohoapis.com.cn',
        };
    }

    public function accountsUrl(): string
    {
        return 'https://' . $this->accountsHost();
    }

    /** The fallback API domain, used when the token response carried no `api_domain`. */
    public function apiDomain(): string
    {
        return 'https://' . $this->apiHost();
    }

    /** Books API root for an `api_domain` (FD-12: always `{api_domain}/books/v3`). */
    public function booksBase(?string $apiDomain = null): string
    {
        return rtrim($apiDomain ?? $this->apiDomain(), '/') . '/books/v3';
    }

    /**
     * The data centre of an `accounts-server` callback parameter (§7.2): an https URL whose
     * host is on the allowlist, without path, port or credentials. Null for anything else.
     */
    public static function fromAccountsServer(string $url): ?self
    {
        $parts = parse_url(trim($url));

        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || isset($parts['port']) || isset($parts['user'])
            || isset($parts['query']) || isset($parts['fragment']) || !in_array($parts['path'] ?? '', ['', '/'], true)) {
            return null;
        }

        $host = strtolower($parts['host'] ?? '');

        foreach (self::cases() as $dc) {
            if ($dc->accountsHost() === $host) {
                return $dc;
            }
        }

        return null;
    }

    /** Hosts an `accounts-server` callback parameter may name (§7.2). */
    public static function allowedAccountsHosts(): array
    {
        return array_map(static fn (self $dc) => $dc->accountsHost(), self::cases());
    }

    /** API hosts an `api_domain` may name besides the `zohoapis` pattern (§30.4). */
    public static function allowedApiHosts(): array
    {
        return array_map(static fn (self $dc) => $dc->apiHost(), self::cases());
    }
}
