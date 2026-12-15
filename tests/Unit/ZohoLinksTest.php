<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Connections\LinkingConnectionSource;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aZoho\Connections\ZohoConnectionSource;
use Elcreator\aZoho\Invoices\InvoiceTrigger;
use Elcreator\aZoho\Support\ZohoLinks;
use Elcreator\aZoho\Testing\FakeZohoBooks;

beforeEach(function () {
    azohoBoot();
});

it('addresses the organization in the web app of its data centre', function (string $dataCentre, string $host) {
    $connection = azohoConnection('shop', ['organization_id' => '20122391092', 'data_centre' => $dataCentre]);

    expect(ZohoLinks::organization($connection))->toBe("https://{$host}/app/20122391092")
        ->and(ZohoLinks::invoice($connection, '460001'))->toBe("https://{$host}/app/20122391092#/invoices/460001")
        ->and(ZohoLinks::contact($connection, '460002'))->toBe("https://{$host}/app/20122391092#/contacts/460002");
})->with([['us', 'books.zoho.com'], ['eu', 'books.zoho.eu'], ['in', 'books.zoho.in'], ['au', 'books.zoho.com.au'], ['jp', 'books.zoho.jp'],
    ['ca', 'books.zohocloud.ca'], ['sa', 'books.zoho.sa'], ['uk', 'books.zoho.uk'], ['ae', 'books.zoho.ae'], ['cn', 'books.zoho.com.cn']]);

it('gives no address without an organization, a known data centre or a plain id', function () {
    $connection = azohoConnection('shop', ['organization_id' => '1', 'data_centre' => 'eu']);

    expect(ZohoLinks::organization(azohoConnection('none', ['organization_id' => '', 'data_centre' => 'eu'])))->toBeNull()
        ->and(ZohoLinks::organization(azohoConnection('odd', ['organization_id' => '1', 'data_centre' => 'mars'])))->toBeNull()
        ->and(ZohoLinks::organization(azohoConnection('bad', ['organization_id' => '1/../2', 'data_centre' => 'eu'])))->toBeNull()
        ->and(ZohoLinks::invoice($connection, ''))->toBeNull()
        ->and(ZohoLinks::contact($connection, '1?x'))->toBeNull();
});

it('links the organization, the invoice and its contact in aFina', function () {
    $fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $services = azohoServices($fake, azohoHttp($fake));
    $connection = azohoConnected($services, $fake);
    azohoInvoiceMappings($connection);
    $shop = azohoShop([azohoSimpleOrder()]);
    $invoice = azohoInvoices($services, $shop)['exporter']->export($shop->orders['813'], $connection, InvoiceTrigger::ON_PAYMENT)['invoice_id'];
    $document = (new DocumentQueries())->forOrder('813', 'live', 'scommerce', 'order')[0];
    $sources = new ConnectionSources();
    $sources->add(ZohoConnectionSource::make(azohoConnections(), fn () => $services['clients']));
    $base = 'https://books.zoho.eu/app/' . FakeZohoBooks::ORGANIZATION_ID;
    $contact = $fake->record('invoices', $invoice)['customer_id'];

    expect($sources->links($connection))->toBe([['label' => 'aZoho::global.link_organization', 'url' => $base]])
        ->and($sources->links($connection, $document))->toBe([
            ['label' => 'aZoho::global.link_invoice', 'url' => "{$base}#/invoices/{$invoice}"],
            ['label' => 'aZoho::global.link_contact', 'url' => "{$base}#/contacts/{$contact}"],
        ]);
})->skip(!interface_exists(LinkingConnectionSource::class), 'This aFina shows no links.');
