<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Issuer;

use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Checkpoints\CheckpointScope;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;
use Elcreator\aFina\Mappings\MappingValue;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Mappings\Mappings;
use Elcreator\aZoho\Routing\ConnectionRouter;

/**
 * Tells aFina when something {@see ZohoIssuer::accepts()} answers from has changed (the routes, the connections and their
 * state), so orders nobody was chosen for are decided again. aFina sees by itself only whether Zoho issues at all.
 */
final class AnswerWatch
{
    /** @param \Closure(): DocumentIssuers $issuers */
    public function __construct(
        private readonly ZohoConnections $connections,
        private readonly Mappings $mappings,
        private readonly CheckpointRepository $checkpoints,
        private readonly \Closure $issuers,
    ) {
    }

    /** @return list<string> the environments whose answers changed since the last call */
    public function refresh(): array
    {
        $changed = [];

        foreach (ZohoConnections::ENVIRONMENTS as $environment) {
            $state = $this->state($environment);
            $scope = new CheckpointScope('azoho.issuer', 'answers', environment: $environment);

            if (($this->checkpoints->get($scope)?->cursor['state'] ?? null) === $state) {
                continue;
            }

            // Woken before it is remembered: a stop in between wakes once more instead of never.
            ($this->issuers)()->rulesChanged($environment);
            $this->checkpoints->locked($scope, static fn () => ['state' => $state]);
            $changed[] = $environment;
        }

        return $changed;
    }

    private function state(string $environment): string
    {
        $connections = array_filter($this->connections->all(), static fn (Connection $c) => $c->environment() === $environment);

        return hash('sha256', (string) json_encode([
            array_values(array_map(static fn (Connection $c) => [$c->id(), $c->accountKey(), ConnectionRouter::issues($c), ConnectionRouter::exports($c)], $connections)),
            array_map(static fn (MappingValue $row) => [$row->sourceKey, $row->value], $this->mappings->every('', $environment, [MappingDomains::ROUTE])),
        ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }
}
