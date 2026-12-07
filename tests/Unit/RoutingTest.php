<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aZoho\Exceptions\ConfigurationException;
use Elcreator\aZoho\Exceptions\MappingException;
use Elcreator\aZoho\Http\OutcomeMapper;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Mappings\Mappings;
use Elcreator\aZoho\Orders\OrderSource;
use Elcreator\aZoho\Routing\ConnectionRouter;
use Elcreator\aZoho\Testing\FakeZohoBooks;

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded();
    $this->services = azohoServices($this->fake, azohoHttp($this->fake));
    $this->router = azohoResolvers($this->services)['router'];
    // The suite's default connection: active, but not export-enabled.
    $this->sk = azohoConnections()->get($GLOBALS['azohoConnectionId']);
    $this->enable = fn ($connection) => $this->services['connections']->updateSettings($connection, static fn (array $s) => ['export_enabled' => true] + $s);
    $this->route = fn (?array $o = []) => $this->router->forOrder(azohoOrder($o));
});

it('uses the only active connection when there are no routes', function () {
    $sk = ($this->enable)($this->sk);
    azohoConnection('shop-cz', ['export_enabled' => true], 'paused');
    azohoConnection('shop-test', ['export_enabled' => true], 'active', null, 'test');

    expect(($this->route)()->id())->toBe($sk->id());
});

it('defers when no connection or several take the order', function () {
    $none = azohoCatch(fn () => ($this->route)());
    ($this->enable)($this->sk);
    azohoConnection('shop-cz', ['export_enabled' => true]);
    $two = azohoCatch(fn () => ($this->route)());

    expect($none)->toBeInstanceOf(MappingException::class)
        ->and($none->errorCode)->toBe(MappingException::ROUTING)
        ->and($none->context['connection_key'])->toBe('shop-eu')
        ->and($two->errorCode)->toBe(MappingException::ROUTING)
        ->and($two->context['connections'])->toBe(['shop-cz', 'shop-eu'])
        ->and([(new OutcomeMapper())->map($two)->waits, (new OutcomeMapper())->map($two)->code, (new OutcomeMapper())->map($two)->retryAfterSeconds])->toBe([true, DeliveryOutcome::DEFERRED, OutcomeMapper::ROUTING_WAIT_SECONDS]);
});

it('ignores active connections without exports when there are no routes', function () {
    azohoConnection('shop-cz', ['export_enabled' => true]);

    expect(($this->route)()->accountKey())->toBe('shop-cz');
});

it('follows azoho.route in the order of section 10', function () {
    $sk = ($this->enable)($this->sk);
    $cz = azohoConnection('shop-cz', ['export_enabled' => true]);
    $de = azohoConnection('shop-de', ['export_enabled' => true]);
    $fix = azohoConnection('shop-fix', ['export_enabled' => true]);
    azohoMapping(MappingDomains::ROUTE, 'default', 'shop-eu');
    azohoMapping(MappingDomains::ROUTE, 'currency:CZK', 'shop-cz');
    azohoMapping(MappingDomains::ROUTE, 'country:DE', 'shop-de');
    azohoMapping(MappingDomains::ROUTE, 'domain:cz-shop', 'shop-cz');
    azohoMapping(MappingDomains::ROUTE, 'order:77', 'shop-fix');
    azohoMapping(MappingDomains::ROUTE, '*', 'shop-de');

    expect(($this->route)()->id())->toBe($sk->id())
        ->and(($this->route)(['currency' => 'CZK'])->id())->toBe($cz->id())
        ->and(($this->route)(['currency' => 'CZK', 'billing' => ['country' => 'DE']])->id())->toBe($de->id())
        ->and(($this->route)(['currency' => 'EUR', 'billing' => ['country' => 'DE'], 'domain' => 'cz-shop'])->id())->toBe($cz->id())
        ->and(($this->route)(['localId' => '77', 'domain' => 'cz-shop'])->id())->toBe($fix->id());
});

it('never routes across environments and defers when no route matches', function () {
    ($this->enable)($this->sk);
    azohoConnection('shop-test', ['export_enabled' => true], 'active', null, 'test');
    azohoMapping(MappingDomains::ROUTE, 'currency:EUR', 'shop-test');
    azohoMapping(MappingDomains::ROUTE, 'currency:CZK', 'shop-eu', '', 'test');

    $live = azohoCatch(fn () => ($this->route)());
    $czk = azohoCatch(fn () => ($this->route)(['environment' => 'test', 'currency' => 'CZK']));
    $unmatched = azohoCatch(fn () => ($this->route)(['environment' => 'test']));

    expect($live->errorCode)->toBe(MappingException::ROUTING)
        ->and($live->context['connection_key'])->toBe('shop-test')
        ->and($czk->errorCode)->toBe(MappingException::ROUTING)
        ->and($czk->context['connection_key'])->toBe('shop-eu')
        ->and($unmatched->errorCode)->toBe(MappingException::ROUTING)
        ->and($unmatched->getMessage())->toContain('no azoho.route mapping matches');
});

it('routes a test order to the test connection', function () {
    ($this->enable)($this->sk);
    $test = azohoConnection('shop-test', ['export_enabled' => true], 'active', null, 'test');

    expect(($this->route)(['environment' => 'test'])->id())->toBe($test->id())
        ->and(($this->route)()->id())->toBe($this->sk->id());
});

it('keeps the connection recorded at the first export when the routes change', function () {
    ($this->enable)($this->sk);
    $cz = azohoConnection('shop-cz', ['export_enabled' => true]);
    (new ExternalReferenceRepository())->attach(new ReferenceBinding(new ReferenceQuery('zoho', ConnectionRouter::INVOICE_ENTITY, 'scommerce.order', '813', $cz->id(), 'live'),
        '460000000055555', ['routed_connection_key' => 'shop-cz']));
    azohoMapping(MappingDomains::ROUTE, 'default', 'shop-eu');

    expect(($this->route)()->id())->toBe($cz->id());
});

it('reads the order through the kernel order provider only', function () {
    ($this->enable)($this->sk);
    $provider = new class () implements OrderProviderInterface {
        public array $asked = [];

        public function get(string $localId): OrderSnapshot
        {
            $this->asked[] = $localId;

            return azohoOrder(['localId' => $localId]);
        }
    };
    $router = new ConnectionRouter($this->services['connections'], new Mappings(new \Elcreator\aFina\Mappings\MappingRepository()), new ExternalReferenceRepository(), new OrderSource($provider));

    expect($router->forOrderId('901')->id())->toBe($this->sk->id())
        ->and($provider->asked)->toBe(['901'])
        ->and((new OrderSource($provider))->queries())->toBeNull()
        ->and(azohoCatch(fn () => (new OrderSource())->get('1'))->errorCode)->toBe(ConfigurationException::ORDER_SOURCE);
});
