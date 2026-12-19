<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Support;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aZoho\OAuth\DataCentre;

/**
 * Addresses of records in the Zoho Books web app of a connection's data centre, for the manager.
 * Null when the connection has no organization or an unknown data centre. The app's own routes
 * (`/app/{organization}#/…`) are verified in the EU data centre only.
 */
final class ZohoLinks
{
    public static function organization(Connection $connection): ?string
    {
        $organization = (string) ($connection->config()['organization_id'] ?? '');
        $accounts = DataCentre::tryFrom((string) ($connection->config()['data_centre'] ?? ''))?->accountsHost();

        return $accounts === null || preg_match('/^[A-Za-z0-9]{1,32}$/D', $organization) !== 1 ? null
            : 'https://' . preg_replace('/^accounts\./', 'books.', $accounts) . '/app/' . $organization;
    }

    public static function invoice(Connection $connection, string $invoiceId): ?string
    {
        return self::record($connection, 'invoices', $invoiceId);
    }

    public static function creditNote(Connection $connection, string $creditNoteId): ?string
    {
        return self::record($connection, 'creditnotes', $creditNoteId);
    }

    public static function contact(Connection $connection, string $contactId): ?string
    {
        return self::record($connection, 'contacts', $contactId);
    }

    private static function record(Connection $connection, string $module, string $id): ?string
    {
        $organization = self::organization($connection);

        return $organization === null || preg_match('/^[A-Za-z0-9]{1,64}$/D', $id) !== 1 ? null : "{$organization}#/{$module}/{$id}";
    }
}
