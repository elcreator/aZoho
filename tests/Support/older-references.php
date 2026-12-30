<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/** How aZoho reads a refused reference of an aFina before 0.1.86, which has only the base exception. Arguments: the aFina and the aZoho source. */
[, $afina, $azoho] = $argv;

spl_autoload_register(static function (string $class) use ($afina, $azoho): void {
    if (preg_match('~^Elcreator\\\\aFina\\\\References\\\\Reference(Conflict|Contention|Erased)Exception$~', $class) === 1) {
        return;
    }

    foreach (['Elcreator\\aFina\\' => $afina, 'Elcreator\\aZoho\\' => $azoho] as $prefix => $source) {
        if (str_starts_with($class, $prefix)) {
            require $source . '/' . strtr(substr($class, strlen($prefix)), '\\', '/') . '.php';
        }
    }
});

$e = Elcreator\aZoho\Support\References::refusal(new Elcreator\aFina\References\ReferenceException('Refused.'), 'zoho.books.contact', ['invoice_id' => '9']);

echo json_encode([$e::class, $e->errorCode, $e->getMessage(), $e->context]);
