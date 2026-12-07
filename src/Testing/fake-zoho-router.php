<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * Router script for the HTTP mode of FakeZohoBooks (see FakeHttpServer):
 *
 *     php -S 127.0.0.1:8099 src/Testing/fake-zoho-router.php
 *
 * Needs no Composer autoloader: the fake engine is plain PHP.
 */

spl_autoload_register(static function (string $class): void {
    $prefix = 'Elcreator\\aZoho\\Testing\\';

    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

        if (is_file($file)) {
            require $file;
        }
    }
});

Elcreator\aZoho\Testing\FakeHttpServer::fromEnvironment()->serve();
