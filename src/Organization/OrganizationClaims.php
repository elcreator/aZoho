<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Organization;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\ConnectionStateException;
use Elcreator\aZoho\Support\Clock;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Which Zoho connection holds a (data centre, organization), kept unique by the primary key of
 * `azoho_organization_claims`, so two managers choosing the same organization on different
 * connections at once cannot both succeed.
 *
 * A claim whose holder is gone, disabled or no longer names that pair is stale and taken over.
 * Organizations declared in config never pass through a claim, so the settings of the other
 * connections are scanned as well. Call `claim()` inside the transaction that stores the choice.
 */
final class OrganizationClaims
{
    public const TABLE = 'azoho_organization_claims';

    public function __construct(private readonly ZohoConnections $connections, private readonly Clock $clock = new Clock())
    {
    }

    /**
     * Claims the pair for the connection and releases its other claims.
     *
     * @throws ConnectionStateException DUPLICATE_ORG
     */
    public function claim(Connection $connection, string $dataCentre, string $organizationId): void
    {
        if ($this->heldByAnother($connection->id(), $dataCentre, $organizationId) || !$this->secure($connection->id(), $dataCentre, $organizationId)) {
            throw self::duplicate($organizationId);
        }

        // Only once the pair is held: a DELETE that matches nothing before the INSERT takes an
        // InnoDB gap lock, and two such claims of different organizations would deadlock.
        $this->db()->table(self::TABLE)->where('connection_id', $connection->id())
            ->where(fn ($q) => $q->where('data_centre', '!=', $dataCentre)->orWhere('organization_id', '!=', $organizationId))
            ->delete();
    }

    /**
     * Whether a Zoho connection other than `$connectionId` that is not disabled holds the pair in its settings, also
     * one declared in config. Writes nothing: the local check before a choice is stored.
     */
    public function heldByAnother(string $connectionId, string $dataCentre, string $organizationId): bool
    {
        foreach ($this->connections->all() as $other) {
            if ($other->id() !== $connectionId && self::holds($other, $dataCentre, $organizationId)) {
                return true;
            }
        }

        return false;
    }

    private function secure(string $connectionId, string $dataCentre, string $organizationId): bool
    {
        $key = ['data_centre' => $dataCentre, 'organization_id' => $organizationId];
        $now = $this->clock->now()->format('Y-m-d H:i:s');

        if ($this->db()->table(self::TABLE)->insertOrIgnore($key + ['connection_id' => $connectionId, 'claimed_at' => $now]) === 1) {
            return true;
        }

        $holder = (string) $this->db()->table(self::TABLE)->where($key)->value('connection_id');

        // A stale claim is taken over conditionally on the holder read: of two takeovers only one matches.
        return $holder === $connectionId
            || (!$this->holderKeeps($holder, $dataCentre, $organizationId)
                && $this->db()->table(self::TABLE)->where($key)->where('connection_id', $holder)->update(['connection_id' => $connectionId, 'claimed_at' => $now]) === 1);
    }

    public function release(string $connectionId): void
    {
        $this->db()->table(self::TABLE)->where('connection_id', $connectionId)->delete();
    }

    private function holderKeeps(string $holderId, string $dataCentre, string $organizationId): bool
    {
        try {
            return self::holds($this->connections->get($holderId), $dataCentre, $organizationId);
        } catch (ConnectionStateException) {
            return false;
        }
    }

    private static function holds(Connection $connection, string $dataCentre, string $organizationId): bool
    {
        return $connection->status() !== 'disabled'
            && (string) ($connection->config()['data_centre'] ?? '') === $dataCentre
            && (string) ($connection->config()['organization_id'] ?? '') === $organizationId;
    }

    private static function duplicate(string $organizationId): ConnectionStateException
    {
        return new ConnectionStateException(ConnectionStateException::DUPLICATE_ORG, 'Another Zoho connection uses this organization already.', ['organization_id' => $organizationId]);
    }

    private function db(): ConnectionInterface
    {
        return DB::connection();
    }
}
