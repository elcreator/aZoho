<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Console\ConnectionsSyncCommand;
use Elcreator\aZoho\Console\MetadataCommand;
use Elcreator\aZoho\Http\KernelThrottleStore;
use Elcreator\aZoho\Http\ThrottleStore;
use Elcreator\aZoho\Http\ZohoClientFactory;
use Elcreator\aZoho\OAuth\OAuthService;
use Elcreator\aZoho\OAuth\OAuthStates;
use Elcreator\aZoho\Organization\OrganizationService;
use Elcreator\aZoho\Support\EdgeBypass;
use Elcreator\aZoho\Support\ManagerAccess;
use Elcreator\aZoho\Support\SiteUrls;
use Elcreator\aZoho\Support\SoftEvents;
use EvolutionCMS\ServiceProvider;
use Illuminate\Http\Client\Factory;

/**
 * Registers aZoho with Evolution CMS. The package depends on the aFina kernel only: it boots
 * without sCommerce, without any Finance provider and without core task classes, and does no
 * network or database work while registering. Services are resolved lazily.
 */
class aZohoServiceProvider extends ServiceProvider
{
    /** Translation namespace, and the config key under `cms.settings`. */
    public const NAME = 'aZoho';
    public const VERSION = '0.1.0';
    public const MODULE_ICON = 'fa fa-file-invoice-dollar';

    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__) . '/config/aZoho.php', 'cms.settings.' . self::NAME);

        $this->app->bindIf(ThrottleStore::class, static fn ($app) => new KernelThrottleStore($app->make(ConnectionRepository::class)));
        $this->app->singleton(ZohoConnections::class, static fn ($app) => new ZohoConnections($app->make(ConnectionRepository::class)));
        $this->app->singleton(ZohoClientFactory::class, static fn ($app) => new ZohoClientFactory(
            $app->make(ConnectionRepository::class),
            $app->make(Factory::class),
            $app->make(ThrottleStore::class),
            self::package($app),
            null,
            $app->bound('log') ? $app->make('log') : null,
        ));
        $this->app->singleton(OAuthStates::class, static fn () => new OAuthStates());
        $this->app->singleton(SiteUrls::class, static fn () => new SiteUrls());
        $this->app->singleton(ManagerAccess::class, static fn () => new ManagerAccess());
        $this->app->singleton(OAuthService::class, static fn ($app) => new OAuthService(
            $app->make(ZohoConnections::class),
            $app->make(ZohoClientFactory::class),
            $app->make(OAuthStates::class),
            $app->make(SiteUrls::class),
            $app->bound('log') ? $app->make('log') : null,
        ));
        $this->app->singleton(OrganizationService::class, static fn ($app) => new OrganizationService(
            $app->make(ZohoConnections::class),
            $app->make(ZohoClientFactory::class),
        ));
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);
        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');
        $this->commands([ConnectionsSyncCommand::class, MetadataCommand::class]);

        if (!$this->app['config']->get('cms.settings.' . self::NAME . '.enabled', true)) {
            return;
        }

        if ($this->app->bound('events')) {
            $this->app->make('events')->listen(SoftEvents::COLLECT_BYPASS, new EdgeBypass());
        }

        if ($this->app->bound('router')) {
            $this->loadRoutesFrom(dirname(__DIR__) . '/routes/public.php');
        }

        // Refuses outside the backend; wraps the routes in `mgr` (session, CSRF) and the module ACL.
        if (method_exists($this->app, 'registerRoutingModule')) {
            $this->app->registerRoutingModule(self::NAME, dirname(__DIR__) . '/routes/manager.php', self::MODULE_ICON);
        }
    }

    /** @return array<string, mixed> `cms.settings.aZoho` */
    private static function package($app): array
    {
        $package = $app['config']->get('cms.settings.' . self::NAME, []);

        return is_array($package) ? $package : [];
    }
}
