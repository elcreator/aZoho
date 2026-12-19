<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Connections;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\LinkingConnectionSource;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aZoho\Invoices\InvoiceDocuments;
use Elcreator\aZoho\Support\ZohoLinks;

/**
 * Links the organization, the exported invoices and their contacts to Zoho Books in aFina's manager
 * screens. Loaded only where aFina has {@see LinkingConnectionSource}.
 */
final class ZohoLinkingConnectionSource extends ZohoOrganizationConnectionSource implements LinkingConnectionSource
{
    public function connectionLinks(Connection $connection): array
    {
        return self::links(['link_organization' => ZohoLinks::organization($connection)]);
    }

    public function documentLinks(Connection $connection, LegalDocument $document): array
    {
        return self::links([
            'link_invoice' => $document->kind === LegalDocument::INVOICE ? ZohoLinks::invoice($connection, $document->externalId) : null,
            'link_credit_note' => $document->kind === LegalDocument::CREDIT_NOTE ? ZohoLinks::creditNote($connection, $document->externalId) : null,
            'link_contact' => ZohoLinks::contact($connection, $document->identifiers[InvoiceDocuments::CONTACT_IDENTIFIER] ?? ''),
        ]);
    }

    /**
     * @param array<string, ?string> $urls by language key
     * @return list<array{label: string, url: string}>
     */
    private static function links(array $urls): array
    {
        $links = [];

        foreach (array_filter($urls) as $key => $url) {
            $links[] = ['label' => 'aZoho::global.' . $key, 'url' => $url];
        }

        return $links;
    }
}
