<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aZoho\aZohoServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;

beforeEach(function () {
    $this->app = new Container();
    Container::setInstance($this->app);
    $this->app->instance('config', new Repository());
});

it('merges the defaults under cms.settings.aZoho in register()', function () {
    (new aZohoServiceProvider($this->app))->register();

    expect($this->app['config']->get('cms.settings.aZoho.enabled'))->toBeTrue()
        ->and($this->app['config']->get('cms.settings.aZoho.rate.per_minute'))->toBe(80);
});

it('keeps a site override over the defaults', function () {
    $this->app['config']->set('cms.settings.aZoho', ['enabled' => false]);

    (new aZohoServiceProvider($this->app))->register();

    expect($this->app['config']->get('cms.settings.aZoho.enabled'))->toBeFalse()
        ->and($this->app['config']->get('cms.settings.aZoho.services'))->toBe(['books']);
});

it('registers its translations and migrations on boot', function () {
    $paths = [];
    $this->app->instance('translator', new Translator(new FileLoader(new Filesystem(), azohoPath('lang')), 'en'));
    $this->app->bind('migrator', function () use (&$paths) {
        return new class ($paths) {
            public function __construct(private array &$paths)
            {
            }

            public function path(string $path): void
            {
                $this->paths[] = str_replace('\\', '/', $path);
            }
        };
    });

    $provider = new aZohoServiceProvider($this->app);
    $provider->register();
    $provider->boot();
    $this->app->make('migrator');

    expect($this->app['translator']->get('aZoho::global.module_name'))->toBe('aZoho')
        ->and($paths)->toBe([str_replace('\\', '/', azohoPath('database/migrations'))]);
});

it('boots in a fresh process without sCommerce, Finance or core task classes', function () {
    $process = proc_open([PHP_BINARY, azohoPath('tests/Support/boot-bare.php')], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    $code = proc_close($process);

    expect($code)->toBe(0, $err)
        ->and(json_decode($out, true))->toMatchArray(['enabled' => true, 'optional' => []]);
});

it('lints every PHP file of the package on this PHP version', function () {
    $files = azohoFiles(['php']);
    $failed = [];

    expect($files)->toContain('src/aZohoServiceProvider.php', 'src/Testing/FakeZohoBooks.php');

    foreach ($files as $file) {
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg(azohoPath($file)) . ' 2>&1', $output, $code);

        if ($code !== 0) {
            $failed[] = $file;
        }
    }

    expect($failed)->toBe([]);
});
