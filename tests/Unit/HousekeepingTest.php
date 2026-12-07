<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aZoho\Support\Lang;

/** Repository rules that nothing else in the suite would notice. */

it('starts every PHP file with the SPDX licence header', function () {
    $missing = array_values(array_filter(azohoFiles(['php']), static function (string $file): bool {
        $head = implode("\n", array_slice(file(azohoPath($file), FILE_IGNORE_NEW_LINES) ?: [], 0, 3));

        return !str_contains($head, '// SPDX-License-Identifier: GPL-3.0-or-later');
    }));

    expect($missing)->toBe([]);
});

it('has every referenced aZoho::global key in English', function () {
    $english = require azohoPath('lang/en/global.php');
    $missing = [];

    foreach (azohoFiles(['php']) as $file) {
        if (!preg_match('~^(src|views|config|database)/~', $file)) {
            continue;
        }

        $code = (string) preg_replace(['~/\*.*?\*/~s', '~^\s*(//|\*).*$~m'], '', (string) file_get_contents(azohoPath($file)));

        if (preg_match_all('/aZoho::global\.([a-z][a-z0-9_]*)/', $code, $m)) {
            foreach ($m[1] as $key) {
                if (!array_key_exists($key, $english)) {
                    $missing[] = "{$key} ({$file})";
                }
            }
        }
    }

    expect($missing)->toBe([]);
});

it('ships English only and no empty string', function () {
    $english = require azohoPath('lang/en/global.php');

    expect(array_map('basename', glob(azohoPath('lang/*'), GLOB_ONLYDIR) ?: []))->toBe(['en'])
        ->and(array_filter($english, static fn ($text) => !is_string($text) || trim($text) === ''))->toBe([]);
});

it('translates through Lang without a translator, falling back to the English file', function () {
    expect(Lang::get('permission_manage'))->toBe('Manage aZoho')
        ->and(Lang::get('aZoho::global.module_name'))->toBe('aZoho')
        ->and(Lang::get('no_such_key'))->toBe('aZoho::global.no_such_key')
        ->and(Lang::get('other::global.key'))->toBe('other::global.key');
});

it('marks every fake fixture as synthetic and keeps secrets and real hosts out of it', function () {
    $fixtures = azohoFiles(['json']);

    expect($fixtures)->not->toBe([]);

    foreach ($fixtures as $file) {
        $raw = (string) file_get_contents(azohoPath($file));
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        if (str_ends_with($file, 'composer.json')) {
            continue;
        }

        expect($data['_meta']['source'] ?? '')->toStartWith('synthetic')
            ->and($data['_meta'])->toHaveKeys(['endpoint', 'dc', 'date'])
            ->and($raw)->not->toMatch('/1000\.[0-9a-f]{32}/')
            ->and($raw)->not->toMatch('/(access|refresh)_token|client_secret/')
            ->and(preg_match_all('/[\w.+-]+@[\w-]+(\.[\w-]+)+/', $raw, $m) ? array_unique(array_map(static fn ($e) => substr($e, strrpos($e, '.')), $m[0])) : [])
            ->each->toBe('.test');
    }
});
