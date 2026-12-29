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

it('keeps nested defaults next to a nested site override', function () {
    $this->app['config']->set('cms.settings.aZoho', ['rate' => ['per_minute' => 40], 'tax' => ['vies' => ['enabled' => true]]]);

    (new aZohoServiceProvider($this->app))->register();

    expect($this->app['config']->get('cms.settings.aZoho.rate'))->toBe(['per_minute' => 40, 'per_day' => 1800])
        ->and($this->app['config']->get('cms.settings.aZoho.tax.vies'))->toBe(['enabled' => true, 'on_unavailable' => 'defer'])
        ->and($this->app['config']->get('cms.settings.aZoho.oauth.state_ttl_seconds'))->toBe(600);
});

it('replaces lists from the site whole instead of merging them by index', function () {
    $this->app['config']->set('cms.settings.aZoho', [
        'services' => ['crm'],
        'invoice' => ['completion_statuses' => [], 'shipment_statuses' => [3, 4]],
        'tax' => ['eu_countries' => ['SK']],
    ]);

    (new aZohoServiceProvider($this->app))->register();

    expect($this->app['config']->get('cms.settings.aZoho.services'))->toBe(['crm'])
        ->and($this->app['config']->get('cms.settings.aZoho.invoice.completion_statuses'))->toBe([])
        ->and($this->app['config']->get('cms.settings.aZoho.invoice.shipment_statuses'))->toBe([3, 4])
        ->and($this->app['config']->get('cms.settings.aZoho.invoice.trigger'))->toBe('on_payment')
        ->and($this->app['config']->get('cms.settings.aZoho.tax.eu_countries'))->toBe(['SK']);
});

it('binds every optional part of the Zoho tab, as the container gives an unbound optional class its default, null', function () {
    (new aZohoServiceProvider($this->app))->register();
    $optional = array_filter((new ReflectionMethod(\Elcreator\aZoho\Manager\ZohoTab::class, '__construct'))->getParameters(),
        static fn (ReflectionParameter $p) => $p->isDefaultValueAvailable() && $p->getType() instanceof ReflectionNamedType && !$p->getType()->isBuiltin());
    $bound = array_map(fn (ReflectionParameter $p) => $p->getType()->getName() . ' ' . var_export($this->app->bound($p->getType()->getName()), true), $optional);

    expect(array_values($bound))->toBe([\Elcreator\aZoho\Manager\RefundsPanel::class . ' true']);
});

it('hands Zoho to aFina as a sender of e-mails once aFina asks, and only while the package is on', function (bool $enabled) {
    if (!class_exists(\Elcreator\aFina\BuyerMail\BuyerMailSenders::class)) {
        $this->markTestSkipped('This aFina has no ledger of e-mails to buyers.');
    }

    $this->app['config']->set('cms.settings.aZoho', ['enabled' => $enabled]);
    $this->app->singleton(\Elcreator\aFina\BuyerMail\BuyerMailSenders::class);
    (new aZohoServiceProvider($this->app))->register();
    $this->app->instance(\Elcreator\aZoho\Invoices\ZohoMailSender::class, (new ReflectionClass(\Elcreator\aZoho\Invoices\ZohoMailSender::class))->newInstanceWithoutConstructor());
    $this->app->instance(\Elcreator\aZoho\Connections\ZohoConnections::class, (new ReflectionClass(\Elcreator\aZoho\Connections\ZohoConnections::class))->newInstanceWithoutConstructor());

    expect($this->app->make(\Elcreator\aFina\BuyerMail\BuyerMailSenders::class)->get('zoho') !== null)->toBe($enabled)
        // An aFina that asks for a missing PDF gets a sender it can ask.
        ->and($this->app->make(\Elcreator\aFina\BuyerMail\BuyerMailSenders::class)->get('zoho') instanceof \Elcreator\aFina\BuyerMail\ProvidesDocumentFile)
        ->toBe($enabled && interface_exists(\Elcreator\aFina\BuyerMail\ProvidesDocumentFile::class));
})->with([true, false]);

it('registers the job that fetches the PDF of an invoice', function () {
    $this->app->singleton(\Elcreator\aFina\Jobs\JobHandlerRegistry::class);
    (new aZohoServiceProvider($this->app))->register();

    expect($this->app->make(\Elcreator\aFina\Jobs\JobHandlerRegistry::class)->has('azoho.invoice_pdf'))->toBeTrue();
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

it('registers nothing in the core while the package is off', function () {
    $this->app->instance('events', new Illuminate\Events\Dispatcher($this->app));
    $this->app->singleton(Elcreator\aFina\Connections\ConnectionSources::class);
    $this->app['config']->set('cms.settings.aZoho', ['enabled' => false]);
    $provider = new aZohoServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    expect($this->app->make(Elcreator\aFina\Connections\ConnectionSources::class)->schemas())->toBe([])
        ->and($this->app->make('events')->hasListeners(Elcreator\aZoho\Support\SoftEvents::COLLECT_BYPASS))->toBeFalse();
});

it('reads the enabled flag from AZOHO_ENABLED', function () {
    putenv('AZOHO_ENABLED=false');
    $off = azohoConfig()['enabled'];
    putenv('AZOHO_ENABLED');

    expect($off)->toBeFalse()
        ->and(azohoConfig()['enabled'])->toBeTrue();
});

it('picks the menu icon the installed Tabler set has, else Font Awesome', function (array $svgs, string $icon) {
    $dir = sys_get_temp_dir() . '/azoho-tabler-' . bin2hex(random_bytes(4));
    mkdir($dir);
    foreach ($svgs as $svg) {
        file_put_contents($dir . '/' . $svg . '.svg', '<svg/>');
    }
    $provider = new class(new Illuminate\Container\Container(), $dir) extends aZohoServiceProvider {
        public function __construct($app, private string $dir)
        {
            parent::__construct($app);
        }

        public function icon(): string
        {
            return $this->moduleIcon();
        }

        protected function tablerSvgDir(): ?string
        {
            return $this->dir;
        }
    };

    try {
        expect($provider->icon())->toBe($icon);
    } finally {
        array_map('unlink', glob($dir . '/*.svg') ?: []);
        rmdir($dir);
    }
})->with([
    'current Tabler set' => [['file-invoice', 'receipt'], 'tabler-file-invoice'],
    'older Tabler set' => [['receipt'], 'tabler-receipt'],
    'no Tabler SVG' => [[], 'fa fa-file-invoice-dollar'],
]);

it('prefers a Tabler icon the installed set has', function () {
    $package = 'secondnetwork/blade-tabler-icons';
    if (!class_exists(Composer\InstalledVersions::class) || !Composer\InstalledVersions::isInstalled($package)) {
        $this->markTestSkipped('blade-tabler-icons is not installed.');
    }

    $svg = Composer\InstalledVersions::getInstallPath($package) . '/resources/svg/' . substr(aZohoServiceProvider::MODULE_ICONS[0], 7) . '.svg';

    expect(is_file($svg))->toBeTrue();
});
