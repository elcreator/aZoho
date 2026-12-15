<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Organization;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\ConnectionStateException;
use Elcreator\aZoho\Exceptions\InDoubtException;
use Elcreator\aZoho\Exceptions\RateLimitException;
use Elcreator\aZoho\Exceptions\ZohoAuthException;
use Elcreator\aZoho\Http\ZohoClientFactory;
use Elcreator\aZoho\Http\ZohoHttpClient;
use Illuminate\Support\Facades\DB;

/**
 * Organization selection and the metadata snapshot (§8, §6.3).
 *
 * - `organizations()` lists the organizations of the connected Zoho login.
 * - `select()` (the deprecated JSON step) and `finishChoice()` (a choice aFina stored as the bare id) share `choose()`: they check the choice against that list and
 *   claim (data centre, organization) for the connection (OrganizationClaims: unique over the Zoho connections), refuse another organization once the
 *   connection has Zoho documents, stores `organization_id` and `organization`, then refreshes
 *   the snapshot at once. The manager always chooses, also when the login has one organization:
 *   the spec has no automatic choice.
 * - `refreshMetadata()` stores `organization` (its time zone drives the daily budget of the
 *   rate limiter) and `org_snapshot` with its time. Organization and taxes must load; the other
 *   sections are listed under `unavailable` when Zoho refuses them (tax exemptions exist in the
 *   US edition only). Rate limits and auth failures abort the refresh.
 *
 * The snapshot feeds the mapping UI and the readiness check; exports never decide from it.
 */
final class OrganizationService
{
    /** Verified standard payment modes (Appendix A). Custom modes have no verified endpoint. */
    public const PAYMENT_MODES = ['check', 'cash', 'creditcard', 'banktransfer', 'bankremittance', 'autotransaction', 'others'];

    /** Chart-of-accounts types the mapping UI offers (§8.3; the type values are to verify). */
    public const ACCOUNT_TYPES = ['bank', 'cash', 'income', 'other_current_liability'];

    private const ORGANIZATION_FIELDS = ['organization_id', 'name', 'country', 'country_code', 'currency_code', 'time_zone', 'is_default_org', 'version', 'fiscal_year_start_month'];

    /** Section => [path, list key, kept fields]. */
    private const SECTIONS = [
        'taxes' => ['/settings/taxes', 'taxes', ['tax_id', 'tax_name', 'tax_percentage', 'tax_type', 'country_code', 'status', 'is_default_tax']],
        'currencies' => ['/settings/currencies', 'currencies', ['currency_id', 'currency_code', 'currency_name', 'is_base_currency', 'price_precision']],
        'accounts' => ['/chartofaccounts', 'chartofaccounts', ['account_id', 'account_name', 'account_code', 'account_type', 'currency_id', 'is_active']],
        'templates' => ['/invoices/templates', 'templates', ['template_id', 'template_name', 'template_type', 'is_default']],
        'tax_exemptions' => ['/settings/taxexemptions', 'tax_exemptions', ['tax_exemption_id', 'tax_exemption_code', 'description', 'type']],
    ];

    private const REQUIRED = ['taxes'];

    private const MAX_PAGES = 10;

    private readonly OrganizationClaims $claims;

    public function __construct(private readonly ZohoConnections $connections, private readonly ZohoClientFactory $clients, ?OrganizationClaims $claims = null)
    {
        $this->claims = $claims ?? new OrganizationClaims($connections, $clients->clock());
    }

    /**
     * @return array{organizations: list<array<string, mixed>>, selected: ?string}
     * @throws AZohoException
     */
    public function organizations(string $connectionId): array
    {
        $connection = $this->connections->get($connectionId);
        $rows = $this->clients->forAccount($connection)->get('/organizations')->data['organizations'] ?? [];
        $organizations = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && isset($row['organization_id'])) {
                $organizations[] = self::organization($row);
            }
        }

        $selected = $connection->config()['organization_id'] ?? null;

        return ['organizations' => $organizations, 'selected' => is_scalar($selected) && $selected !== '' ? (string) $selected : null];
    }

    /**
     * @return array{connection: Connection, metadata_error: ?string} the snapshot failure, if any, as an error code
     * @throws AZohoException ConnectionStateException ORG_UNKNOWN, DUPLICATE_ORG or ORG_CHANGE_FORBIDDEN, or the Zoho failure of the list
     */
    public function select(string $connectionId, string $organizationId): array
    {
        $connection = $this->choose($connectionId, $organizationId, null);

        try {
            return ['connection' => $this->refreshMetadata($connection->id()), 'metadata_error' => null];
        } catch (AZohoException $e) {
            return ['connection' => $this->connections->get($connection->id()), 'metadata_error' => $e->errorCode];
        }
    }

    /**
     * Completes a choice aFina stored as the bare `organization_id` (the connection form): the same claim and
     * record as {@see select()}, with the organization recorded before as the one it changes from. The snapshot is
     * left to the caller, which retries it.
     *
     * @throws AZohoException as select(), and CONFLICT when the choice changed while Zoho was asked
     */
    public function finishChoice(string $connectionId): Connection
    {
        $connection = $this->connections->get($connectionId);

        return $this->choose($connectionId, (string) ($connection->config()['organization_id'] ?? ''), self::recordedId($connection));
    }

    /**
     * Puts back the organization recorded before an unfinished choice, or clears the choice when there was none or
     * another connection took it meanwhile (the settings did not name it, so its claim was free to take).
     * Does nothing when the connection names another organization by now.
     */
    public function abandonChoice(string $connectionId, string $organizationId): Connection
    {
        return DB::connection()->transaction(function () use ($connectionId, $organizationId) {
            $connection = $this->connections->get($connectionId);
            $settings = $connection->config();

            if ((string) ($settings['organization_id'] ?? '') !== $organizationId) {
                return $connection;
            }

            $recorded = self::recordedId($connection);
            // The record of a connection with documents stays, so no other organization can be chosen for them.
            $forget = !$this->connections->hasDocuments($connectionId);

            try {
                if ($recorded !== '') {
                    $this->claims->claim($connection, (string) ($settings['data_centre'] ?? ''), $recorded);
                }
            } catch (ConnectionStateException) {
                $recorded = '';
            }

            if ($recorded === '') {
                $this->claims->release($connectionId);
            }

            return $this->connections->updateSettings($connection, static function (array $s) use ($recorded, $forget) {
                if ($recorded === '' && $forget) {
                    unset($s['organization'], $s['org_snapshot'], $s[ZohoConnections::ORGANIZATION_DECLARED]);
                }

                return ['organization_id' => $recorded === '' ? null : $recorded] + $s;
            });
        });
    }

    /**
     * Releases the claim and drops the record and snapshot of a choice that was cleared; nothing when one was made since.
     *
     * @throws ConnectionStateException ORG_CHANGE_FORBIDDEN when a document was made since the clear was allowed
     */
    public function releaseChoice(string $connectionId): Connection
    {
        return DB::connection()->transaction(function () use ($connectionId) {
            $connection = $this->connections->get($connectionId);

            if ((string) ($connection->config()['organization_id'] ?? '') !== '') {
                return $connection;
            }

            if (($recorded = self::recordedId($connection)) !== '' && $this->connections->hasDocuments($connectionId)) {
                throw self::changeForbidden($recorded);
            }

            $this->claims->release($connectionId);

            return $this->connections->updateSettings($connection, static function (array $s) {
                unset($s['organization'], $s['org_snapshot'], $s[ZohoConnections::ORGANIZATION_DECLARED]);

                return $s;
            });
        });
    }

    private static function changeForbidden(string $organizationId): ConnectionStateException
    {
        return new ConnectionStateException(ConnectionStateException::ORG_CHANGE_FORBIDDEN, 'The connection has Zoho documents of its organization; create a new connection for another one.', ['organization_id' => $organizationId]);
    }

    /** The organization id in the `organization` record, which is what the claim and the snapshot belong to. */
    public static function recordedId(Connection $connection): string
    {
        $record = $connection->config()['organization'] ?? null;

        return is_array($record) && is_scalar($record['organization_id'] ?? null) ? (string) $record['organization_id'] : '';
    }

    /**
     * @param ?string $previous the organization the connection changes from, for a choice already stored, which must
     *        still stand when it is written; null stores the choice over the current `organization_id`
     */
    private function choose(string $connectionId, string $organizationId, ?string $previous): Connection
    {
        $listed = null;

        foreach ($this->organizations($connectionId)['organizations'] as $organization) {
            if ((string) $organization['organization_id'] === $organizationId) {
                $listed = $organization;
            }
        }

        if ($listed === null) {
            throw new ConnectionStateException(ConnectionStateException::ORG_UNKNOWN, 'The organization is not one of the connected Zoho login.', ['organization_id' => $organizationId]);
        }

        // Claim, document check and the write in one transaction: a refusal releases the claim.
        return DB::connection()->transaction(function () use ($connectionId, $organizationId, $listed, $previous) {
            $connection = $this->connections->get($connectionId);
            $settings = $connection->config();
            $current = $previous ?? (string) ($settings['organization_id'] ?? '');

            // Zoho was asked meanwhile: a newer save must not be overwritten by the choice it replaced.
            if ($previous !== null && ((string) ($settings['organization_id'] ?? '') !== $organizationId || self::recordedId($connection) !== $previous)) {
                throw new ConnectionStateException(ConnectionStateException::CONFLICT, 'The connection changed meanwhile.');
            }

            $this->claims->claim($connection, (string) ($settings['data_centre'] ?? ''), $organizationId);

            if ($current !== '' && $current !== $organizationId && $this->connections->hasDocuments($connection->id())) {
                throw self::changeForbidden($current);
            }

            $now = $this->clients->clock()->now()->format(DATE_ATOM);

            return $this->connections->updateSettings($connection, static function (array $s) use ($organizationId, $listed, $current, $now) {
                if ($current !== $organizationId) {
                    unset($s['org_snapshot']);
                }

                return array_replace($s, ['organization_id' => $organizationId, 'organization' => $listed + ['fetched_at' => $now]]);
            });
        });
    }

    /** @throws AZohoException ConfigurationException without an organization, rate limit or auth failures, or a required section */
    public function refreshMetadata(string $connectionId): Connection
    {
        $connection = $this->connections->get($connectionId);
        $organizationId = (string) ($connection->config()['organization_id'] ?? '');
        $client = $this->clients->forConnection($connection);
        $organization = $client->get('/organizations/' . rawurlencode($organizationId))->data['organization'] ?? null;

        if (!is_array($organization)) {
            throw new ConnectionStateException(ConnectionStateException::ORG_UNKNOWN, 'Zoho returned no details of the organization.', ['organization_id' => $organizationId]);
        }

        if (!is_string($organization['country_code'] ?? null) || $organization['country_code'] === '') {
            // The details name the country in the address only; its code, which the taxes need, is in the list.
            foreach ($this->organizations($connectionId)['organizations'] as $listed) {
                if ((string) $listed['organization_id'] === $organizationId) {
                    $organization = array_replace($organization, array_intersect_key($listed, ['country' => true, 'country_code' => true]));
                }
            }
        }

        $snapshot = ['payment_modes' => self::PAYMENT_MODES];
        $unavailable = [];

        foreach (self::SECTIONS as $section => [$path, $key, $fields]) {
            try {
                $rows = $this->listAll($client, $path, $key);
            } catch (RateLimitException|ZohoAuthException|InDoubtException $e) {
                throw $e;
            } catch (AZohoException $e) {
                if (in_array($section, self::REQUIRED, true)) {
                    throw $e;
                }

                $unavailable[$section] = $e->errorCode;
                $snapshot[$section] = [];

                continue;
            }

            if ($section === 'accounts') {
                $rows = array_filter($rows, static fn (array $r) => in_array($r['account_type'] ?? null, self::ACCOUNT_TYPES, true));
            }

            $snapshot[$section] = array_values(array_map(static fn (array $r) => array_intersect_key($r, array_flip($fields)), $rows));
        }

        $now = $this->clients->clock()->now()->format(DATE_ATOM);
        $snapshot['unavailable'] = $unavailable;
        $snapshot['fetched_at'] = $now;

        return $this->connections->updateSettings($this->connections->get($connectionId), static function (array $s) use ($organizationId, $organization, $snapshot, $now) {
            if ((string) ($s['organization_id'] ?? '') !== $organizationId) {
                throw new ConnectionStateException(ConnectionStateException::ORG_UNKNOWN, 'The organization changed during the refresh.', ['organization_id' => $organizationId]);
            }

            return array_replace($s, ['organization' => self::organization($organization) + ['fetched_at' => $now], 'org_snapshot' => $snapshot]);
        });
    }

    /** @return list<array<string, mixed>> */
    private function listAll(ZohoHttpClient $client, string $path, string $key): array
    {
        $rows = [];

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $data = $client->get($path, ['page' => $page, 'per_page' => 200])->data;
            $rows = array_merge($rows, array_values(array_filter(is_array($data[$key] ?? null) ? $data[$key] : [], 'is_array')));

            if (!($data['page_context']['has_more_page'] ?? false)) {
                break;
            }
        }

        return $rows;
    }

    /** @param array<string, mixed> $row */
    private static function organization(array $row): array
    {
        $organization = array_intersect_key($row, array_flip(self::ORGANIZATION_FIELDS));

        if (array_key_exists('version', $organization)) {
            $organization['edition'] = $organization['version'];
            unset($organization['version']);
        }

        return $organization;
    }
}
