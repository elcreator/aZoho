<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * Boots the aZoho provider on a bare container in a fresh process, with neither sCommerce nor
 * a Finance provider nor core task classes around, and prints JSON: the merged `enabled` flag
 * and every loaded class of the optional layers (expected: none).
 */

require dirname(__DIR__) . '/autoload.php';

use Elcreator\aZoho\aZohoServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;

$app = new Container();
Container::setInstance($app);
$app->instance('config', new Repository());
$app->instance('events', new Dispatcher($app));

$provider = new aZohoServiceProvider($app);
$provider->register();
$provider->boot();

$optional = array_values(array_filter(
    [...get_declared_classes(), ...get_declared_interfaces()],
    static fn (string $class) => str_contains($class, 'aFina\\Finance\\')
        || stripos($class, 'scommerce') !== false
        || str_contains($class, 'SystemTask')
        || str_contains($class, 'aZoho\\Testing\\'),
));

echo json_encode(['enabled' => $app['config']->get('cms.settings.aZoho.enabled'), 'php' => PHP_VERSION, 'optional' => $optional]);
