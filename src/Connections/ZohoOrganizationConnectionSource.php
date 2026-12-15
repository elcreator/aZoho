<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Connections;

use Elcreator\aFina\Connections\ChoicesProvidingConnectionSource;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionCheck;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionField;
use Elcreator\aFina\Connections\ConnectionSchema;
use Elcreator\aFina\Connections\ValidatingConnectionSource;
use Elcreator\aZoho\Exceptions\ConnectionStateException;
use Elcreator\aZoho\Organization\OrganizationClaims;
use Elcreator\aZoho\Organization\OrganizationService;

/**
 * The Zoho kind with the organization chosen on aFina's connection form: `organization_id` is a field bound after
 * connect whose choices are the organizations of the connected login.
 *
 * aFina stores only the id after checking it against the list. The check that follows finishes the choice with the
 * code the JSON step uses ({@see OrganizationService}): claim, `organization` record, snapshot. Until then
 * {@see ZohoConnections::organizationPending()} keeps the organization from being used.
 *
 * Made by {@see ZohoConnectionSource::make()} only on an aFina with choices after connect; this file is never loaded
 * on an older one, which lacks its interfaces.
 */
final class ZohoOrganizationConnectionSource extends ZohoOAuthConnectionSource implements ChoicesProvidingConnectionSource, ValidatingConnectionSource
{
    public const FIELD = 'organization_id';

    private const ATTEMPTS = 3;

    private const HAS_DOCUMENTS = 'The connection has Zoho documents of its organization; create a new connection for another one.';

    protected function organizationFields(): array
    {
        return [new ConnectionField(self::FIELD, label: 'aZoho::global.field_organization', help: 'aZoho::global.field_organization_help',
            boundAfterConnect: true, choicesAfterConnect: true)];
    }

    protected function organizationHint(): string
    {
        return 'Choose the Zoho organization on this connection\'s form in aFina.';
    }

    public function fieldChoices(Connection $connection, string $field): array
    {
        if ($field !== self::FIELD) {
            return [];
        }

        $choices = [];

        foreach ($this->organizations()->organizations($connection->id())['organizations'] as $organization) {
            $name = trim((string) ($organization['name'] ?? ''));
            $where = implode(', ', array_filter([(string) ($organization['country_code'] ?? ''), (string) ($organization['currency_code'] ?? '')]));
            $id = (string) $organization['organization_id'];
            $choices[] = ['value' => $id, 'label' => ($name !== '' ? $name : $id) . ($where !== '' ? " ({$where})" : '')];
        }

        return $choices;
    }

    /** Local only: the organization another Zoho connection holds, and a change of the organization of a connection with documents. */
    public function validate(array $fields, ConnectionSchema $schema, string $environment, ?Connection $current = null): array
    {
        if ($schema->provider !== ZohoConnections::PROVIDER) {
            return [];
        }

        $new = (string) ($fields[self::FIELD] ?? '');
        $old = $current === null ? '' : (string) ($current->config()[self::FIELD] ?? '');

        if ($new === $old) {
            return [];
        }

        $zoho = new ZohoConnections($this->connections);

        // Covers a changed and a cleared or dropped organization.
        if ($old !== '' && $zoho->hasDocuments($current->id())) {
            return [self::FIELD => self::HAS_DOCUMENTS];
        }

        $dataCentre = (string) ($fields['data_centre'] ?? $current?->config()['data_centre'] ?? '');

        if ($new !== '' && (new OrganizationClaims($zoho))->heldByAnother($current?->id() ?? '', $dataCentre, $new)) {
            return [self::FIELD => 'Another Zoho connection uses this organization already.'];
        }

        return [];
    }

    /** Starts over on the stored settings when another save changed them meanwhile: the last choice is the one to finish. */
    protected function finishOrganization(Connection $connection): Connection|ConnectionCheck
    {
        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            try {
                $finished = $this->finishOnce($connection);

                if ($finished instanceof ConnectionCheck || !ZohoConnections::organizationPending($finished)) {
                    return $finished;
                }
            } catch (ConnectionException) {
                // The kernel refused a write on the revision.
            } catch (ConnectionStateException $e) {
                if ($e->errorCode !== ConnectionStateException::CONFLICT) {
                    throw $e;
                }
            }

            $connection = $this->connections->get($connection->id());
        }

        return new ConnectionCheck('degraded', 'The organization of the connection kept changing while it was checked. Test the connection again.',
            ['connected' => true, 'organization' => false]);
    }

    private function finishOnce(Connection $connection): Connection|ConnectionCheck
    {
        $id = (string) ($connection->config()[self::FIELD] ?? '');
        $service = $this->organizations();

        if ($id === '') {
            $settings = $connection->config();

            // The id was cleared (only without documents): let the claim, record and snapshot go.
            return isset($settings['organization']) || isset($settings['org_snapshot']) ? $service->releaseChoice($connection->id()) : $connection;
        }

        $declared = ZohoConnections::declaredUnrecorded($connection);

        if (!$declared && !ZohoConnections::organizationPending($connection)) {
            return $connection;
        }

        try {
            return $service->finishChoice($connection->id())['connection'];
        } catch (ConnectionStateException $e) {
            if (!in_array($e->errorCode, [ConnectionStateException::DUPLICATE_ORG, ConnectionStateException::ORG_UNKNOWN, ConnectionStateException::ORG_CHANGE_FORBIDDEN], true)) {
                throw $e;
            }

            if ($declared) {
                // The config decides: it goes on without a claim, and the health read reports what Zoho says.
                return $connection;
            }

            // The choice cannot stand: never leave the connection holding an organization it has no claim on.
            $after = $service->abandonChoice($connection->id(), $id);

            if (ZohoConnections::organizationPending($after)) {
                return $after;
            }

            $kept = (string) ($after->config()[self::FIELD] ?? '') !== '';

            return new ConnectionCheck('degraded', $e->getMessage() . ($kept ? ' The previous organization stays.' : ' The organization choice was cleared; choose another one.'),
                ['connected' => true, 'organization' => $kept], false);
        }
    }

    private function organizations(): OrganizationService
    {
        return new OrganizationService(new ZohoConnections($this->connections), ($this->clients)());
    }
}
