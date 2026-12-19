<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Events\Money;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aZoho\Exceptions\InDoubtException;
use Elcreator\aZoho\Exceptions\MappingException;
use Elcreator\aZoho\Items\ItemResolution;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Testing\Fault;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-07T10:00:00Z');
    $this->http = azohoHttp($this->fake);
    $this->services = azohoServices($this->fake, $this->http);
    $this->connection = azohoConnected($this->services, $this->fake);
    $this->items = fn (string $mode = 'match_or_create', array $more = []) => azohoResolvers($this->services, ['items' => ['mode' => $mode] + $more])['items'];
    $this->zohoItem = fn (array $item) => $this->services['clients']->forConnection($this->connection)->post('/items', $item + ['rate' => 1])->json('item.item_id');
    $this->ref = fn (string $sku) => (new ExternalReferenceRepository())->find(new ReferenceQuery('zoho', 'zoho.books.item', 'commerce.sku', $sku, $this->connection->id(), 'live'));
});

it('creates a missing item by SKU and remembers it', function () {
    $resolution = ($this->items)()->resolve(azohoLine(['unitPriceNet' => new Money(8130, 'EUR')]), $this->connection);
    $item = $this->fake->record('items', $resolution->itemId);
    $this->fake->clearJournal();
    $again = ($this->items)()->resolve(azohoLine(['lineKey' => 'l9']), $this->connection);

    expect($resolution->source)->toBe(ItemResolution::CREATED)
        ->and($item)->toMatchArray(['name' => 'Water filter RO 500', 'sku' => 'WF-RO-500', 'rate' => 81.3, 'product_type' => 'goods', 'item_type' => 'sales'])
        ->and(($this->ref)('WF-RO-500')->externalId)->toBe($resolution->itemId)
        ->and(DB::table('afina_operations')->value('idempotency_key'))->toBe('azoho/' . $this->connection->id() . '/item.create/sku-wf-ro-500-' . substr(hash('sha256', 'sku-WF-RO-500'), 0, 8))
        ->and([$again->source, $again->itemId])->toBe([ItemResolution::REFERENCE, $resolution->itemId])
        ->and($this->fake->calls())->toBe([]);
});

it('adopts an item that Zoho already has instead of creating one', function (string $mode) {
    $existing = ($this->zohoItem)(['name' => 'RO 500', 'sku' => 'WF-RO-500']);
    $this->fake->clearJournal();

    $resolution = ($this->items)($mode)->resolve(azohoLine(), $this->connection);

    expect([$resolution->source, $resolution->itemId])->toBe([ItemResolution::SEARCH, $existing])
        ->and($this->fake->writes())->toBe([])
        ->and(($this->ref)('WF-RO-500')->metadata)->toBe(['adopted' => true]);
})->with(['match_or_create', 'match_only']);

it('parks a line without a Zoho item in match_only', function () {
    $e = azohoCatch(fn () => ($this->items)('match_only')->resolve(azohoLine(), $this->connection));

    expect($e)->toBeInstanceOf(MappingException::class)
        ->and($e->errorCode)->toBe(MappingException::ITEM)
        ->and($this->fake->writes())->toBe([]);
});

it('sends adhoc lines with the generic item, or without any item', function () {
    $without = ($this->items)('adhoc')->resolve(azohoLine(), $this->connection);
    azohoMapping(MappingDomains::ACCOUNT, 'adhoc', '460000000099999', $this->connection->id());
    $generic = ($this->items)('adhoc')->resolve(azohoLine(), $this->connection);

    expect([$without->source, $without->itemId, $without->adhoc()])->toBe([ItemResolution::ADHOC, null, true])
        ->and($generic->itemId)->toBe('460000000099999')
        ->and($this->fake->calls())->toBe([]);
});

it('applies items.missing_sku to a line without SKU, after a product override', function () {
    $line = azohoLine(['sku' => '', 'productSku' => '', 'productId' => 42, 'requiresShipping' => false]);

    $adhoc = ($this->items)()->resolve($line, $this->connection);
    $parked = azohoCatch(fn () => ($this->items)('match_or_create', ['missing_sku' => 'park'])->resolve($line, $this->connection));
    azohoMapping(MappingDomains::ITEM, 'product:42', '460000000077777');
    $override = ($this->items)('match_or_create', ['missing_sku' => 'park'])->resolve($line, $this->connection);

    expect([$adhoc->source, $adhoc->service])->toBe([ItemResolution::ADHOC, true])
        ->and($parked->errorCode)->toBe(MappingException::ITEM)
        ->and([$override->source, $override->itemId])->toBe([ItemResolution::OVERRIDE, '460000000077777'])
        ->and($this->fake->calls())->toBe([]);
});

it('keys a variant by its own SKU and creates services as service items', function () {
    $resolution = ($this->items)()->resolve(azohoLine(['variantSku' => 'WF-RO-500-XL', 'requiresShipping' => false]), $this->connection);

    expect($this->fake->record('items', $resolution->itemId))->toMatchArray(['sku' => 'WF-RO-500-XL', 'product_type' => 'service'])
        ->and(($this->ref)('WF-RO-500-XL'))->not->toBeNull();
});

it('creates one item per SKU even when two SKUs read alike in a key', function (string $first, string $second) {
    $a = ($this->items)()->resolve(azohoLine(['sku' => $first, 'productSku' => $first]), $this->connection);
    $b = ($this->items)()->resolve(azohoLine(['sku' => $second, 'productSku' => $second]), $this->connection);

    expect($a->itemId)->not->toBe($b->itemId)
        ->and([$this->fake->record('items', $a->itemId)['sku'], $this->fake->record('items', $b->itemId)['sku']])->toBe([$first, $second])
        ->and(DB::table('afina_operations')->pluck('state')->all())->toBe(['succeeded', 'succeeded']);
})->with(['slash and dash' => ['A/B', 'A-B'], 'case' => ['ABC', 'abc']]);

it('takes an azoho.item override by SKU before searching Zoho', function () {
    azohoMapping(MappingDomains::ITEM, 'sku:WF-RO-500', '460000000012345', $this->connection->id());

    $resolution = ($this->items)()->resolve(azohoLine(), $this->connection);

    expect([$resolution->source, $resolution->itemId])->toBe([ItemResolution::OVERRIDE, '460000000012345'])
        ->and($this->fake->calls())->toBe([]);
});

it('looks the item up after a lost answer instead of creating it twice', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'items');

    $e = azohoCatch(fn () => ($this->items)()->resolve(azohoLine(), $this->connection));
    // The search before creating finds it already; the kernel operation stays open for its own recovery.
    $resolution = ($this->items)()->resolve(azohoLine(), $this->connection);

    expect($e)->toBeInstanceOf(InDoubtException::class)
        ->and($resolution->source)->toBe(ItemResolution::SEARCH)
        ->and(array_filter($this->fake->records('items'), static fn (array $item) => $item['item_id'] !== AZOHO_SHIPPING_ITEM))->toHaveCount(1);
});

it('uses the income account and the product type of the tax class when creating', function () {
    $items = ($this->items)('match_or_create', ['income_account_id' => '460000000000301', 'product_type_by_tax_class' => ['electronic_service' => 'digital_service']]);

    $resolution = $items->resolve(azohoLine(['sku' => 'EBOOK-1']), $this->connection, 'electronic_service');

    expect($this->fake->writes('/books/v3/items')[0]->body)->toMatchArray(['product_type' => 'digital_service', 'account_id' => '460000000000301', 'is_taxable' => true])
        ->and($resolution->source)->toBe(ItemResolution::CREATED);
});
