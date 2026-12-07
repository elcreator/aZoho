<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Mappings;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Mappings\MappingValue;
use Elcreator\aZoho\Connections\ZohoConnections;

/**
 * Writes the aZoho mappings of one scope as the §12.1 file:
 * `{"version":1,"connection":"<key or null>","mappings":{"<domain>":{"<source_key>":<target>}}}`.
 *
 * Only mapping rows of aZoho's domains go out, never a connection setting or credential.
 * Rows of the default scope (no connection) are exported with `connection: null`.
 */
final class MappingExporter
{
    public const VERSION = 1;

    public function __construct(private readonly Mappings $mappings, private readonly ZohoConnections $connections)
    {
    }

    /**
     * @param Connection|null $connection null for the rows that apply to every connection
     * @param string $environment the environment of the default scope; a connection has its own
     * @return array{version: int, connection: ?string, mappings: array<string, array<string, mixed>>}
     */
    public function export(?Connection $connection, string $environment = ZohoConnections::ENVIRONMENT): array
    {
        $rows = $this->mappings->list($connection?->id() ?? '', $connection?->environment() ?? $environment, array_keys(MappingDomains::ALL));
        $out = [];

        foreach ($rows as $row) {
            /** @var MappingValue $row */
            $out[$row->domain][$row->sourceKey] = $row->value;
        }

        ksort($out, SORT_STRING);

        foreach ($out as &$domain) {
            ksort($domain, SORT_STRING);
        }

        return ['version' => self::VERSION, 'connection' => $connection?->accountKey(), 'mappings' => $out];
    }

    public function toJson(array $export): string
    {
        // An empty domain list stays an object, so the file round-trips through import.
        $export['mappings'] = $export['mappings'] === [] ? new \stdClass() : $export['mappings'];

        return json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }
}
