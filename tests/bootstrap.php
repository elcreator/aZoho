<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * Test bootstrap: stubs what the CMS would define at boot instead of booting it. The
 * database is in-memory SQLite built by the real aFina and aZoho migrations.
 */

require __DIR__ . '/autoload.php';

$root = str_replace('\\', '/', sys_get_temp_dir()) . '/azoho-tests-' . getmypid();
@mkdir($root . '/core/custom', 0775, true);
@mkdir($root . '/storage', 0775, true);

define('AZOHO_TEST_ROOT', $root);
define('EVO_BASE_PATH', $root . '/');
define('EVO_CORE_PATH', $root . '/core/');
define('EVO_STORAGE_PATH', $root . '/storage');

define('IN_MANAGER_MODE', false);
define('IN_INSTALL_MODE', false);
define('EVO_API_MODE', false);

/** Stands in for `EvolutionCMS\Core` so `evo()` resolves (`EVO_CLASS` is the documented seam). */
final class AzohoTestCore
{
    public static ?AzohoTestCore $instance = null;

    public static array $config = [];

    public function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function bound(string $abstract): bool
    {
        return \Illuminate\Container\Container::getInstance()->bound($abstract);
    }

    public function make(string $abstract, array $parameters = [])
    {
        return \Illuminate\Container\Container::getInstance()->make($abstract, $parameters);
    }

    public function getConfig(string $key, $default = null)
    {
        return self::$config[$key] ?? $default;
    }
}

define('EVO_CLASS', AzohoTestCore::class);

require __DIR__ . '/helpers.php';

register_shutdown_function(static function () use ($root) {
    azohoRemoveTree($root);
});
