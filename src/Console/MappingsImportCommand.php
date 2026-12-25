<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Console;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Mappings\MappingImporter;
use Illuminate\Console\Command;

/** Imports a §12.1 mappings file; checks every row first, writes nothing on an error. */
class MappingsImportCommand extends Command
{
    protected $signature = 'azoho:mappings:import
        {file : Path of the JSON file}
        {--connection= : Connection id or key; else the file\'s own connection, else the default scope}
        {--environment=live : Environment of the default scope (live or test)}
        {--dry-run : Report what would change without writing}
        {--strict : Treat unknown Zoho ids as errors}';

    protected $description = 'Import aZoho mappings from JSON (idempotent upsert).';

    public function handle(ZohoConnections $connections, MappingImporter $importer): int
    {
        $path = (string) $this->argument('file');
        $json = is_file($path) ? @file_get_contents($path) : false;

        if ($json === false) {
            $this->line('[azoho:mappings:import] cannot read the file.');

            return self::FAILURE;
        }

        $wanted = (string) ($this->option('connection') ?? '');
        $connection = null;

        if ($wanted !== '') {
            $connection = current(array_filter($connections->all(), static fn (Connection $c) => in_array($wanted, [$c->id(), $c->accountKey()], true))) ?: null;

            if ($connection === null) {
                $this->line('[azoho:mappings:import] no matching connection.');

                return self::FAILURE;
            }
        }

        try {
            $report = $importer->import(MappingImporter::decode($json), $connection, (string) ($this->option('environment') ?: ZohoConnections::ENVIRONMENT),
                (bool) $this->option('dry-run'), (bool) $this->option('strict'));
        } catch (AZohoException $e) {
            $this->line("[azoho:mappings:import] {$e->errorCode} {$e->getMessage()}");

            return self::FAILURE;
        }

        if ($report['file_connection'] !== null) {
            $this->line("[azoho:mappings:import] the file is for {$report['file_connection']}; importing into {$report['connection']} as asked.");
        }

        foreach ($report['errors'] as $line) {
            $this->line("[azoho:mappings:import] error: {$line}");
        }

        foreach ($report['warnings'] as $line) {
            $this->line("[azoho:mappings:import] warning: {$line}");
        }

        foreach ([...$report['skipped'], ...$report['left_to_person']] as $line) {
            $this->line("[azoho:mappings:import] skipped: {$line}");
        }

        $scope = ($report['connection'] ?? 'default scope') . ' (' . $report['environment'] . ')';
        $verb = $report['errors'] !== [] ? 'nothing imported' : ($report['dry_run'] ? 'dry run' : 'imported');
        $this->line("[azoho:mappings:import] {$scope}: {$verb}, {$report['created']} new, {$report['updated']} changed, {$report['unchanged']} unchanged.");

        return $report['errors'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
