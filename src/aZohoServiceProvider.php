<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho;

use Elcreator\aZoho\Http\RateWindowThrottleStore;
use Elcreator\aZoho\Http\ThrottleStore;
use EvolutionCMS\ServiceProvider;

/**
 * Registers aZoho with Evolution CMS. The package depends on the aFina kernel only: it boots
 * without sCommerce, without any Finance provider and without core task classes, and does no
 * network or database work while registering.
 */
class aZohoServiceProvider extends ServiceProvider
{
    /** Translation namespace, and the config key under `cms.settings`. */
    public const NAME = 'aZoho';
    public const VERSION = '0.1.0';

    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__) . '/config/aZoho.php', 'cms.settings.' . self::NAME);
        // TODO(K33): bind the adapter over the kernel's connection throttle once aFina has it.
        $this->app->bindIf(ThrottleStore::class, RateWindowThrottleStore::class);
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);
        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');
    }
}
