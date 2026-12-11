<?php

// SPDX-License-Identifier: GPL-3.0-or-later

/** docs/configuration.md names every config key and every environment variable the package reads. */

function azohoFlatKeys(array $tree, string $prefix = ''): array
{
    $keys = [];

    foreach ($tree as $name => $value) {
        $key = $prefix === '' ? (string) $name : $prefix . '.' . $name;

        if (is_array($value) && $value !== [] && !array_is_list($value)) {
            $keys = [...$keys, ...azohoFlatKeys($value, $key)];
        } else {
            $keys[] = $key;
        }
    }

    return $keys;
}

function azohoConfigurationDoc(): string
{
    $file = azohoPath('docs/configuration.md');

    return is_file($file) ? (string) file_get_contents($file) : '';
}

it('documents the config key :key', function (string $key) {
    expect(azohoConfigurationDoc())->toContain('`' . $key . '`');
})->with(fn () => array_map(static fn (string $key) => [$key], azohoFlatKeys(azohoConfigFile())));

it('documents the environment variable :name', function (string $name) {
    expect(azohoConfigurationDoc())->toContain('`' . $name . '`');
})->with(function () {
    $names = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(azohoPath('src'), FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php' && preg_match_all('~getenv\(\s*\'([A-Z0-9_]+)\'~', (string) file_get_contents($file->getPathname()), $m)) {
            array_push($names, ...$m[1]);
        }
    }

    $client = azohoConfigFile()['client'];
    $names = [...$names, $client['id_env'], $client['secret_env']];

    return array_map(static fn (string $name) => [$name], array_values(array_unique($names)));
});

it('is linked from the README', function () {
    expect((string) file_get_contents(azohoPath('README.md')))->toContain('docs/configuration.md');
});

function azohoConfigFile(): array
{
    return require azohoPath('config/aZoho.php');
}
