<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Events\Money;
use Elcreator\aZoho\Console\InvoiceExportCommand;
use Elcreator\aZoho\Invoices\InvoiceExporter;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Orders\OrderSource;
use Elcreator\aZoho\Routing\ConnectionRouter;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Console\OutputStyle;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

require_once __DIR__ . '/../issuers.php';

beforeEach(function () {
    $this->app = azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $this->services = azohoServices($this->fake, azohoHttp($this->fake));
    $this->connection = azohoConnected($this->services, $this->fake);
    azohoInvoiceMappings($this->connection);
    $this->shop = azohoShop([azohoSimpleOrder(), azohoSimpleOrder(['localId' => '814', 'status' => 9]), azohoSimpleOrder(['localId' => '815', 'total' => new Money(1, 'EUR')])]);
    ['exporter' => $exporter, 'orders' => $orders] = azohoInvoices($this->services, $this->shop);
    $this->app->instance(InvoiceExporter::class, $exporter);
    $this->app->instance(OrderSource::class, $orders);
    $this->app->instance(\Elcreator\aZoho\Issuer\OrderClaims::class, azohoIssuers($this->services)->claims);
    $this->app->instance(ConnectionRouter::class, azohoResolvers($this->services)['router']);
    $this->run = function (string $order): array {
        $command = new InvoiceExportCommand();
        // The suite has no console application, so the command gets its input and output by hand.
        $command->setLaravel($this->app);
        $command->setInput(new ArrayInput(['order' => $order], $command->getDefinition()));
        $command->setOutput(new OutputStyle(new ArrayInput([]), $output = new BufferedOutput()));

        return [$this->app->call([$command, 'handle']), $output->fetch()];
    };
});

it('exports an order by hand as a draft with its link, once', function () {
    [$code, $text] = ($this->run)('813');
    ($this->run)('813');
    $id = $this->fake->records('invoices')[0]['invoice_id'];

    expect($code)->toBe(0)
        ->and($text)->toContain('order 813: invoice INV-000001 (draft), 123.00 EUR, connection shop-new')
        ->and($text)->toContain("https://books.zoho.eu/app/20000000001#/invoices/{$id}")
        ->and($this->fake->records('invoices'))->toHaveCount(1);
});

it('says why an order is not exported', function () {
    [$skipped, $cancelled] = ($this->run)('814');
    [$failed, $mismatch] = ($this->run)('815');
    [$missing, $none] = ($this->run)('999');

    expect([$skipped, $failed, $missing])->toBe([0, 1, 1])
        ->and($cancelled)->toContain('skipped: azoho.order.not_exportable')
        ->and($mismatch)->toContain('azoho.invoice.cost_mismatch')
        ->and($none)->toContain('the shop has no order 999')
        ->and($this->fake->records('invoices'))->toBe([]);
});

it('warns that the order changed after its invoice was finalized, not of a difference of zero', function () {
    ($this->run)('813');
    $id = $this->fake->records('invoices')[0]['invoice_id'];
    $this->services['clients']->forConnection($this->connection)->post("/invoices/{$id}/status/sent");
    $this->shop->orders['813'] = azohoSimpleOrder(['customerId' => '16']);
    [, $text] = ($this->run)('813');

    expect($text)->toContain('The order changed after its invoice')
        ->and($text)->not->toContain('differs');
});

it('refuses an order of another service by its name, also when no route takes the order', function () {
    $set = azohoIssuers($this->services);
    $set->registry->register(new AzohoOtherIssuer());
    $set->rules = ['live' => [['provider' => 'fakturoid']]];
    [$code, $text] = ($this->run)('813');
    azohoMapping(MappingDomains::ROUTE, 'country:CZ', 'shop-new');
    [$unrouted, $same] = ($this->run)('813');

    expect([$code, $unrouted])->toBe([1, 1])
        ->and($text)->toContain('azoho.order.other_issuer')->toContain('Fakturoid')
        ->and($same)->toBe($text)
        ->and($this->fake->records('invoices'))->toBe([]);
});
