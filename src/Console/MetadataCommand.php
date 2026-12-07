<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Console;

use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Organization\OrganizationService;
use Illuminate\Console\Command;

/** Refreshes the organization details and the metadata snapshot (§8.3) of one connection or all. */
class MetadataCommand extends Command
{
    protected $signature = 'azoho:metadata {connection? : Connection id or key; all connections with an organization when omitted}';

    protected $description = 'Refresh the Zoho organization details, taxes, currencies, accounts and templates of a connection.';

    public function handle(ZohoConnections $connections, OrganizationService $organizations): int
    {
        $wanted = (string) ($this->argument('connection') ?? '');
        $targets = [];

        foreach ($connections->all() as $connection) {
            $selected = (string) ($connection->config()['organization_id'] ?? '') !== '' && in_array($connection->status(), ['active', 'degraded'], true);

            if ($wanted === '' ? $selected : in_array($wanted, [$connection->id(), $connection->accountKey()], true)) {
                $targets[] = $connection;
            }
        }

        if ($targets === []) {
            $this->line('[azoho:metadata] no matching connection.');

            return $wanted === '' ? self::SUCCESS : self::FAILURE;
        }

        $failed = false;

        foreach ($targets as $connection) {
            try {
                $snapshot = $organizations->refreshMetadata($connection->id())->config()['org_snapshot'] ?? [];
                $missing = array_keys($snapshot['unavailable'] ?? []);
                $this->line("[azoho:metadata] {$connection->accountKey()}: refreshed" . ($missing === [] ? '' : ' (unavailable: ' . implode(', ', $missing) . ')'));
            } catch (AZohoException $e) {
                $failed = true;
                $this->line("[azoho:metadata] {$connection->accountKey()}: {$e->errorCode} {$e->getMessage()}");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
