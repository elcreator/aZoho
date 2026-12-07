<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Support;

use Elcreator\aFina\Security\SecretMask;

/**
 * Redaction for everything aZoho logs, throws or stores (§30.2), on top of the kernel's
 * SecretMask: the Zoho OAuth keys, the Authorization and webhook signature headers, values
 * shaped like Zoho tokens and email addresses in URLs.
 */
final class Redactor
{
    public const MASK = SecretMask::MASK;

    /** Keys masked at any depth, compared case-insensitively. */
    public const KEYS = ['access_token', 'refresh_token', 'client_secret', 'code', 'code_verifier', 'token', 'webhook_secret'];

    public const HEADERS = ['authorization', 'x-zoho-webhook-signature'];

    /** Zoho token shape (to verify against real tokens). */
    private const TOKEN = '~1000\.[0-9a-f]{32}\.[0-9a-f]{32}~i';

    private const EMAIL = '~[\w.+\-]+(?:@|%40)[\w\-]+(?:\.[\w\-]+)+~i';

    /** Free text such as an exception message or a Zoho error message. */
    public static function text(string $text, int $limit = 1000): string
    {
        $text = (string) preg_replace(self::TOKEN, self::MASK, $text);
        $text = (string) preg_replace('~\b(Zoho-oauthtoken)\s+\S+~i', '$1 ' . self::MASK, $text);
        $text = (string) preg_replace_callback('~\bhttps?://\S+~i', static fn (array $m) => self::url($m[0]), $text);

        return SecretMask::redact($text, $limit);
    }

    /** A URL with the secret query values and any email address masked. */
    public static function url(string $url): string
    {
        $url = (string) preg_replace_callback('~([?&])([^=&#]+)=([^&#]*)~', static function (array $m): string {
            return in_array(strtolower(urldecode($m[2])), self::KEYS, true) ? $m[1] . $m[2] . '=' . self::MASK : $m[0];
        }, $url);

        return (string) preg_replace(self::EMAIL, self::MASK, $url);
    }

    /**
     * A nested structure such as a request body or an exception context.
     *
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    public static function tree(array $values): array
    {
        array_walk_recursive($values, static function (mixed &$value): void {
            if (is_string($value)) {
                $value = self::text($value, 2000);
            }
        });

        return SecretMask::tree($values, self::KEYS);
    }

    /**
     * @param array<string, string|list<string>> $headers
     * @return array<string, string|list<string>>
     */
    public static function headers(array $headers): array
    {
        foreach ($headers as $name => $value) {
            if (in_array(strtolower((string) $name), self::HEADERS, true)) {
                $headers[$name] = self::MASK;
            }
        }

        return $headers;
    }
}
