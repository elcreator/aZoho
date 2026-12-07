<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Support;

use Elcreator\aFina\Connections\Connection;

/**
 * One aZoho setting of a connection (§28.1): the connection's `azoho` override (a dotted key or
 * nested arrays), else the package config `cms.settings.aZoho`, else the default.
 */
final class Settings
{
    /** @param array<string, mixed> $package `cms.settings.aZoho` */
    public static function get(Connection $connection, array $package, string $key, mixed $default = null): mixed
    {
        $overrides = $connection->config()['azoho'] ?? null;
        $overrides = is_array($overrides) ? $overrides : [];

        if (array_key_exists($key, $overrides)) {
            return $overrides[$key];
        }

        return self::dig($overrides, $key) ?? self::dig($package, $key) ?? $default;
    }

    private static function dig(array $tree, string $key): mixed
    {
        foreach (explode('.', $key) as $part) {
            if (!is_array($tree) || !array_key_exists($part, $tree)) {
                return null;
            }

            $tree = $tree[$part];
        }

        return $tree;
    }
}
