<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Console;

use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Mappings\MappingExporter;
use Illuminate\Console\Command;

/** Exports the aZoho mappings of a connection, or of the default scope, as a §12.1 JSON file. */
class MappingsExportCommand extends Command
{
    protected $signature = 'azoho:mappings:export
        {connection? : Connection id or key; the mappings of every connection (default scope) when omitted}
        {--environment=live : Environment of the default scope (live or test)}
        {--output= : Write the file here instead of to the console}';

    protected $description = 'Export aZoho mappings as JSON (no secrets).';

    public function handle(ZohoConnections $connections, MappingExporter $exporter): int
    {
        $wanted = (string) ($this->argument('connection') ?? '');
        $connection = null;

        if ($wanted !== '') {
            foreach ($connections->all() as $candidate) {
                if (in_array($wanted, [$candidate->id(), $candidate->accountKey()], true)) {
                    $connection = $candidate;

                    break;
                }
            }

            if ($connection === null) {
                $this->line('[azoho:mappings:export] no matching connection.');

                return self::FAILURE;
            }
        }

        $environment = (string) ($this->option('environment') ?: ZohoConnections::ENVIRONMENT);

        if (!in_array($environment, ZohoConnections::ENVIRONMENTS, true)) {
            $this->line('[azoho:mappings:export] the environment is live or test.');

            return self::FAILURE;
        }

        try {
            $json = $exporter->toJson($exporter->export($connection, $environment));
        } catch (AZohoException $e) {
            $this->line("[azoho:mappings:export] {$e->errorCode} {$e->getMessage()}");

            return self::FAILURE;
        }

        $output = (string) ($this->option('output') ?? '');

        if ($output === '') {
            $this->getOutput()->write($json);

            return self::SUCCESS;
        }

        if (@file_put_contents($output, $json) === false) {
            $this->line('[azoho:mappings:export] cannot write the output file.');

            return self::FAILURE;
        }

        $this->line('[azoho:mappings:export] written.');

        return self::SUCCESS;
    }
}
