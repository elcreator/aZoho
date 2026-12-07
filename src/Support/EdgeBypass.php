<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Support;

/**
 * aZoho's answer to `aCloudflare.CollectBypass`: its public routes, which an edge must never
 * cache, challenge or put behind its WAF. Today that is the OAuth callback; webhooks join it
 * when they arrive (Gate B).
 */
final class EdgeBypass
{
    public const PATHS = [SiteUrls::CALLBACK_PATH];

    /** @param string|null $baseUrl the site's base path such as `/` or `/shop/`; null reads EVO_BASE_URL */
    public function __construct(private readonly ?string $baseUrl = null)
    {
    }

    /** @return array{paths: list<string>, cookies: list<string>, query_params: list<string>, waf_skip: true} */
    public function __invoke(mixed ...$ignored): array
    {
        $base = rtrim('/' . trim($this->baseUrl ?? self::siteBase(), '/'), '/');

        return [
            'paths' => array_map(static fn (string $path) => $base . '/' . $path, self::PATHS),
            'cookies' => [],
            'query_params' => [],
            'waf_skip' => true,
        ];
    }

    private static function siteBase(): string
    {
        foreach (['EVO_BASE_URL', 'MODX_BASE_URL'] as $constant) {
            if (defined($constant) && is_string(constant($constant))) {
                return constant($constant);
            }
        }

        return '/';
    }
}
