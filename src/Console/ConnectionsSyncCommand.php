<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Console;

use Elcreator\aZoho\aZohoServiceProvider;
use Elcreator\aZoho\Connections\ZohoConnections;
use Illuminate\Console\Command;
use Illuminate\Container\Container;

/** Mirrors config-declared connections (§28.2) into the kernel; never deletes, never stores secrets. */
class ConnectionsSyncCommand extends Command
{
    protected $signature = 'azoho:connections:sync {--force : Overwrite settings changed in the UI with the declared ones}';

    protected $description = 'Create or update the Zoho connections declared in the aZoho config.';

    public function handle(ZohoConnections $connections): int
    {
        $declared = Container::getInstance()->make('config')->get('cms.settings.' . aZohoServiceProvider::NAME . '.connections', []);
        $report = $connections->syncFromConfig(is_array($declared) ? $declared : [], (bool) $this->option('force'));

        foreach ($report as $key => $outcome) {
            $this->line("[azoho:connections:sync] {$key}: {$outcome}");
        }

        if ($report === []) {
            $this->line('[azoho:connections:sync] no connections declared.');
        }

        return self::SUCCESS;
    }
}
