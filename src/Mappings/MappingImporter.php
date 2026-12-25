<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Mappings;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Mappings\MappingChange;
use Elcreator\aFina\Mappings\MappingException as KernelMappingException;
use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\ValidationException;
use Illuminate\Support\Facades\DB;

/**
 * Reads a §12.1 mappings file into the kernel mappings of one scope (a connection, or the default
 * scope of an environment). Idempotent upsert: an unchanged row is left alone.
 *
 * Every row is checked first (MappingDomains); one error, or with `$strict` one warning, and
 * nothing is written. A dry run reports what an import would do and writes nothing. Rows that
 * another manager owns (`managed_by` config or hosted) are skipped and reported. A gift card
 * treatment that is new or differs from the stored one is never written: a file names no person,
 * and only a person decides it. The rows are written in one transaction.
 */
final class MappingImporter
{
    public function __construct(private readonly Mappings $mappings, private readonly ZohoConnections $connections)
    {
    }

    /**
     * @param array<string, mixed> $file the decoded file
     * @param Connection|null $target the connection to import into, which wins over the file's own key (copying
     *     mappings between connections); null takes the file's key, or the default scope when the file has none
     * @return array{connection: ?string, file_connection: ?string, environment: string, applied: bool, dry_run: bool,
     *     created: int, updated: int, unchanged: int, skipped: list<string>, left_to_person: list<string>, warnings: list<string>, errors: list<string>}
     *     `file_connection` is the file's key when the target overrode it, else null
     * @throws ValidationException MAPPINGS_FILE when the file's format or connection does not fit
     */
    public function import(array $file, ?Connection $target = null, string $environment = ZohoConnections::ENVIRONMENT, bool $dryRun = false, bool $strict = false): array
    {
        $chosen = $target;
        $target = $this->target($file, $target, $environment);
        $named = is_string($file['connection'] ?? null) ? $file['connection'] : null;
        $scope = $target?->id() ?? '';
        $environment = $target?->environment() ?? $environment;
        $report = ['connection' => $target?->accountKey(), 'file_connection' => $chosen !== null && $named !== null && $named !== $chosen->accountKey() ? $named : null,
            'environment' => $environment, 'applied' => false, 'dry_run' => $dryRun,
            'created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => [], 'left_to_person' => [], 'warnings' => [], 'errors' => []];
        $snapshot = is_array($target?->config()['org_snapshot'] ?? null) ? $target->config()['org_snapshot'] : null;
        $keys = array_map(static fn (Connection $c) => $c->accountKey(), $this->connections->all());
        $rows = [];

        foreach ($file['mappings'] as $domain => $entries) {
            if (!is_array($entries) || ($entries !== [] && array_is_list($entries))) {
                $report['errors'][] = "{$domain}: a domain holds an object of source keys";

                continue;
            }

            foreach ($entries as $key => $value) {
                $key = (string) $key;
                $check = MappingDomains::check((string) $domain, $key, $value, $snapshot, $keys);

                if ($check['error'] !== null) {
                    $report['errors'][] = "{$domain} {$key}: {$check['error']}";
                } elseif ($check['warning'] !== null) {
                    $report[$strict ? 'errors' : 'warnings'][] = "{$domain} {$key}: {$check['warning']}";
                }

                $rows[] = [(string) $domain, $key, $value];
            }
        }

        if ($report['errors'] !== []) {
            return $report;
        }

        $apply = function () use ($rows, $scope, $environment, $dryRun, &$report): void {
            foreach ($rows as [$domain, $key, $value]) {
                $existing = $this->mappings->repository()->getExact(new MappingQuery($domain, $key, $scope, $environment));

                if ($existing !== null && !$existing->tombstone && $existing->value === $value) {
                    $report['unchanged']++;

                    continue;
                }

                if ($domain === MappingDomains::VOUCHER_TREATMENT) {
                    $report['left_to_person'][] = "{$domain} {$key}: not imported, a person decides this in aFina's Reviews";

                    continue;
                }

                if ($existing !== null && $existing->managedBy !== 'local') {
                    $report['skipped'][] = "{$domain} {$key}: managed by {$existing->managedBy}";

                    continue;
                }

                if (!$dryRun) {
                    $this->mappings->repository()->put(new MappingChange($domain, $key, $value, $scope, $environment, '', $existing?->revision));
                }

                $report[$existing === null ? 'created' : 'updated']++;
            }
        };

        try {
            $dryRun ? $apply() : DB::connection()->transaction($apply);
        } catch (KernelMappingException $e) {
            // A concurrent edit of the same row: nothing of this import was kept.
            $report['errors'][] = $e->getMessage();
            $report['created'] = $report['updated'] = $report['unchanged'] = 0;
            $report['skipped'] = $report['left_to_person'] = [];

            return $report;
        }

        $report['applied'] = !$dryRun;

        return $report;
    }

    /**
     * @return array<string, mixed> the decoded file
     * @throws ValidationException MAPPINGS_FILE
     */
    public static function decode(string $json): array
    {
        try {
            $file = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw self::invalid('The mappings file is not valid JSON: ' . $e->getMessage());
        }

        return is_array($file) ? $file : throw self::invalid('The mappings file is a JSON object.');
    }

    /** @param array<string, mixed> $file */
    private function target(array $file, ?Connection $target, string $environment): ?Connection
    {
        if (($file['version'] ?? null) !== MappingExporter::VERSION) {
            throw self::invalid('The mappings file has no supported version (1).');
        }

        if (!is_array($file['mappings'] ?? null)) {
            throw self::invalid('The mappings file has no mappings object.');
        }

        $named = $file['connection'] ?? null;

        if ($named !== null && !is_string($named)) {
            throw self::invalid('The connection of a mappings file is a key or null.');
        }

        if ($target !== null) {
            return $target;
        }

        if ($named === null) {
            if (!in_array($environment, ZohoConnections::ENVIRONMENTS, true)) {
                throw self::invalid('The environment is live or test.');
            }

            return null;
        }

        return $this->connections->findByKey($named) ?? throw self::invalid("No Zoho connection has the key {$named}.");
    }

    private static function invalid(string $message): ValidationException
    {
        return new ValidationException(ValidationException::MAPPINGS_FILE, $message);
    }
}
