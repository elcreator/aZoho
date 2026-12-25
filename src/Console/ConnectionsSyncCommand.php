<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Console;

use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aZoho\aZohoServiceProvider;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Mappings\MappingImporter;
use Elcreator\aZoho\Mappings\Mappings;
use Illuminate\Console\Command;
use Illuminate\Container\Container;

/**
 * Mirrors config-declared connections (§28.2) into the kernel through its ConnectionManager;
 * never deletes, never stores secrets. A declared `mappings_file` (relative to the site root) is
 * imported when its sha256 differs from the last import.
 */
class ConnectionsSyncCommand extends Command
{
    protected $signature = 'azoho:connections:sync {--force : Overwrite settings changed in the UI with the declared ones}';

    protected $description = 'Create or update the Zoho connections declared in the aZoho config.';

    public function handle(ZohoConnections $connections, ?MappingImporter $importer = null): int
    {
        $declared = Container::getInstance()->make('config')->get('cms.settings.' . aZohoServiceProvider::NAME . '.connections', []);
        $declared = is_array($declared) ? $declared : [];
        $report = $connections->syncFromConfig($declared, (bool) $this->option('force'));
        $failed = false;

        foreach ($report as $key => $outcome) {
            $this->line("[azoho:connections:sync] {$key}: {$outcome}");
        }

        foreach ($declared as $key => $declaration) {
            $file = is_array($declaration) && is_string($declaration['mappings_file'] ?? null) ? $declaration['mappings_file'] : '';

            if ($file !== '' && str_starts_with($report[(string) $key] ?? 'skipped', 'skipped') === false) {
                [$ok, $line, $left] = $this->mappingsFile($connections, $importer, (string) $key, $file) + [2 => []];
                $failed = $failed || !$ok;
                $this->line("[azoho:connections:sync] {$key}: {$line}");

                foreach ($left as $skipped) {
                    $this->line("[azoho:connections:sync] {$key}: skipped: {$skipped}");
                }
            }
        }

        if ($report === []) {
            $this->line('[azoho:connections:sync] no connections declared.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return array{0: bool, 1: string, 2?: list<string>} success, the report line and the rows left to a person */
    private function mappingsFile(ZohoConnections $connections, ?MappingImporter $importer, string $key, string $file): array
    {
        $path = preg_match('~^([A-Za-z]:)?[/\\\\]~', $file) === 1 || !defined('EVO_BASE_PATH') ? $file : rtrim(EVO_BASE_PATH, '/\\') . '/' . ltrim($file, '/\\');
        $json = is_file($path) ? @file_get_contents($path) : false;
        $connection = $connections->findByKey($key);

        if ($json === false || $connection === null) {
            return [false, 'mappings file cannot be read'];
        }

        $sha = hash('sha256', $json);

        if (($connection->config()['mappings_file_sha256'] ?? null) === $sha) {
            return [true, 'mappings file unchanged'];
        }

        $importer ??= Container::getInstance()->bound(MappingImporter::class)
            ? Container::getInstance()->make(MappingImporter::class)
            : new MappingImporter(new Mappings(new MappingRepository()), $connections);

        try {
            $result = $importer->import(MappingImporter::decode($json), $connection);
        } catch (AZohoException $e) {
            return [false, "mappings file refused: {$e->getMessage()}"];
        }

        if ($result['errors'] !== []) {
            return [false, 'mappings file refused: ' . implode('; ', array_slice($result['errors'], 0, 5))];
        }

        $connections->updateSettings($connections->get($connection->id()), static fn (array $s) => ['mappings_file_sha256' => $sha] + $s);

        $from = $result['file_connection'] !== null ? ", written for {$result['file_connection']}" : '';

        return [true, "mappings file imported ({$result['created']} new, {$result['updated']} changed, {$result['unchanged']} unchanged{$from})", $result['left_to_person']];
    }
}
