<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRefused;
use Elcreator\aFina\Console\ConnectionUpdateCommand;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Finance\Testing\MockPaymentProvider;
use Elcreator\aFina\SCommerce\Payments\CheckoutPayments;
use Elcreator\aFina\SCommerce\Payments\PaymentMethodCatalog;
use Elcreator\aZoho\Delivery\Consumers;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Payments\PaymentMethodCodes;
use Elcreator\aZoho\Readiness\ReadinessItem;
use Elcreator\aZoho\Support\Clock;
use Elcreator\aZoho\Tax\TaxResolverInterface;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Config\Repository;
use Illuminate\Console\OutputStyle;
use Illuminate\Container\Container;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-07T10:00:00Z');
    $this->services = azohoServices($this->fake, azohoHttp($this->fake));
    $this->id = azohoConnected($this->services, $this->fake)->id();
    $this->change = fn (callable $change) => $this->services['connections']->updateSettings(azohoConnections()->get($this->id), $change);
    ($this->change)(static fn (array $s) => ['export_enabled' => false] + $s);
    $this->check = fn (array $package = [], ?TaxResolverInterface $taxes = null, ?array $fields = null) => azohoReadiness($this->services['connections'], new Clock(fn () => $this->fake->now()), $package, $taxes)
        ->check(azohoConnections()->get($this->id), $fields);
    $this->item = fn (string $key, array $package = []) => ($this->check)($package)->item($key);
    // The whole form as aFina posts it, with changes.
    $this->save = fn (array $fields) => $this->services['manager']->update($this->id, azohoConnections()->get($this->id)->configRevision(),
        $fields + ['label' => 'Shop', 'data_centre' => 'eu', 'organization_id' => FakeZohoBooks::ORGANIZATION_ID]);
    // A shop that charges for delivery, unless a test says otherwise.
    azohoDeliveryMethods([['cost' => 5]]);
    $this->exporting = fn () => azohoConnections()->get($this->id)->config()['export_enabled'] ?? false;
});

it('is ready when every point is met, and calls no Zoho for it', function () {
    azohoReadyMappings(azohoConnections()->get($this->id));

    $readiness = ($this->check)();

    expect(array_map(fn (ReadinessItem $item) => [$item->key, $item->state], $readiness->items))->toBe([
        ['sign_in', 'ok'], ['organization', 'ok'], ['snapshot', 'ok'], ['currencies', 'ok'], ['payment_methods', 'ok'],
        ['taxes', 'ok'], ['accounts', 'ok'], ['routing', 'ok'], ['accountant', 'unconfirmed'], ['deposits', 'unconfirmed'],
    ])
        ->and($readiness->ready())->toBeTrue()
        ->and($this->fake->calls())->toBe([]);
});

it('says that the old e-mail setting has no effect once aFina decides, without stopping the export', function (bool $set, bool $decided, bool $said, bool $own = false) {
    azohoReadyMappings(azohoConnections()->get($this->id));
    $own && ($this->change)(static fn (array $s) => ['azoho' => ['invoice.send_email' => $set]] + $s);
    $readiness = azohoReadiness($this->services['connections'], new Clock(fn () => $this->fake->now()), $own ? [] : ['invoice' => ['send_email' => $set]], mailsDecided: $decided)->check(azohoConnections()->get($this->id));

    expect(array_filter($readiness->items, fn (ReadinessItem $item) => $item->key === 'buyer_mails') !== [])->toBe($said)
        ->and($readiness->ready())->toBeTrue();
})->with(['on' => [true, true, true], 'on for the connection only' => [true, true, true, true], 'off' => [false, true, false], 'older aFina' => [true, false, false]]);

it('names what a freshly connected connection lacks', function () {
    expect(array_map(fn (ReadinessItem $item) => $item->key, ($this->check)()->missing()))->toBe(['currencies', 'payment_methods', 'taxes', 'accounts'])
        ->and(($this->item)('currencies')->detail)->toContain('EUR')
        ->and(($this->item)('payment_methods')->detail)->toContain('payment_mode[*]')->toContain('azoho.deposit_account[*]')
        ->and(($this->item)('taxes')->detail)->toContain('SK|*|b2c|product')->toContain('and 1 more')
        ->and(($this->item)('accounts')->detail)->toContain('shipping')
        ->and(($this->item)('taxes')->fix)->toBe(ReadinessItem::FIX_MAPPINGS);
});

it('misses the sign-in without a grant, with fewer scopes, with another data centre or on a stopped connection', function () {
    $missing = fn (?array $fields = null) => ($this->check)([], null, $fields)->item('sign_in')->state;
    $fields = azohoConnections()->get($this->id)->config();
    $seen = ['connected' => $missing()];

    azohoConnections()->transitionStatus($this->id, 'degraded');
    $seen['degraded'] = $missing();
    azohoConnections()->transitionStatus($this->id, 'paused');
    $seen['paused'] = $missing();
    azohoConnections()->transitionStatus($this->id, 'active');
    $seen['needs_reauth'] = azohoConnections()->transitionStatus($this->id, 'needs_reauth') ? $missing() : null;
    azohoConnections()->transitionStatus($this->id, 'active');
    $seen['data centre'] = $missing(['data_centre' => 'us'] + $fields);

    $credentials = fn (array $change) => azohoConnections()->replaceCredentials($this->id, azohoConnections()->get($this->id)->credentialsRevision(), $change);
    $credentials(['oauth_scope' => 'ZohoBooks.invoices.READ']);
    $seen['scopes'] = $missing();
    $credentials(['refresh_token' => null]);
    $seen['no grant'] = $missing();

    expect($seen)->toBe(['connected' => 'ok', 'degraded' => 'missing', 'paused' => 'missing', 'needs_reauth' => 'missing', 'data centre' => 'missing', 'scopes' => 'missing', 'no grant' => 'missing']);
});

it('misses an organization that is not chosen, or chosen and not confirmed yet', function () {
    $fields = azohoConnections()->get($this->id)->config();
    $state = fn (array $change) => ($this->check)([], null, $change + $fields)->item('organization')->state;

    expect([$state([]), $state(['organization_id' => null]), $state(['organization_id' => FakeZohoBooks::SECOND_ORGANIZATION_ID])])->toBe(['ok', 'missing', 'missing']);
});

it('misses a snapshot that was never taken or is a day old', function () {
    $seen = [($this->item)('snapshot')->state];
    $this->fake->freeze('2026-12-08T09:59:59Z');
    $seen[] = ($this->item)('snapshot')->state;
    $this->fake->freeze('2026-12-08T10:00:00Z');
    $seen[] = ($this->item)('snapshot')->state;
    ($this->change)(static fn (array $s) => array_diff_key($s, ['org_snapshot' => 1]));
    $seen[] = ($this->item)('snapshot')->state;

    expect($seen)->toBe(['ok', 'ok', 'missing', 'missing'])
        ->and(($this->item)('snapshot')->fix)->toBe(ReadinessItem::FIX_REFRESH);
});

it('checks the currency of the organization, or the ones the site lists, against its snapshot', function () {
    azohoMapping(MappingDomains::CURRENCY, 'EUR', '9000000000101', $this->id);
    $listed = ['readiness' => ['currencies' => ['EUR', 'CZK']]];
    $seen = [($this->item)('currencies')->state, ($this->item)('currencies', $listed)->state];
    azohoMapping(MappingDomains::CURRENCY, 'CZK', '777');
    $unknownId = ($this->item)('currencies', $listed);
    azohoMapping(MappingDomains::CURRENCY, 'CZK', '9000000000102', $this->id);
    $seen[] = ($this->item)('currencies', $listed)->state;

    expect($seen)->toBe(['ok', 'missing', 'ok'])
        ->and($unknownId->state)->toBe('missing')
        ->and($unknownId->detail)->toContain('CZK')
        ->and($unknownId->detail)->not->toContain('EUR');
});

it('checks the methods the connected payment providers offer, when payments are exported', function () {
    $registry = new ProviderRegistry();
    $registry->registerProvider(MockPaymentProvider::manifestDefinition(), MockPaymentProvider::class);
    Container::getInstance()->instance(ProviderRegistry::class, $registry);
    azohoConnections()->upsert(new ConnectionChange(MockPaymentProvider::ID, 'payment', 'live', 'acc-1', 'active', []));

    azohoMapping('payment_mode', 'card', 'creditcard', $this->id);
    $noAccount = ($this->item)('payment_methods');
    $zohoChooses = ($this->item)('payment_methods', ['payments' => ['allow_default_account' => true]]);
    azohoMapping('azoho.deposit_account', '*', '9000000000901');

    expect((new PaymentMethodCodes(Container::getInstance()))->active('live'))->toBe(['card'])
        ->and((new PaymentMethodCodes(Container::getInstance()))->active('test'))->toBe([])
        ->and($noAccount->state)->toBe('missing')
        ->and($noAccount->detail)->toContain('azoho.deposit_account[card]')->not->toContain('payment_mode[card]')
        ->and($zohoChooses->state)->toBe('ok')
        ->and(($this->item)('payment_methods')->state)->toBe('ok');
});

it('asks for no mapping of a method whose payment connection takes no payments', function () {
    $registry = new ProviderRegistry();
    $registry->registerProvider(MockPaymentProvider::manifestDefinition(), MockPaymentProvider::class);
    Container::getInstance()->instance(ProviderRegistry::class, $registry);
    azohoMapping('payment_mode', 'cash', 'cash', $this->id);
    azohoMapping('azoho.deposit_account', 'cash', '9000000000901', $this->id);
    $payments = azohoConnections()->upsert(new ConnectionChange(MockPaymentProvider::ID, 'payment', 'live', 'acc-1', 'active', []))->id();
    $seen = ['active' => ($this->item)('payment_methods')->state];

    foreach (['degraded', 'paused', 'needs_reauth', 'error', 'pending_auth', 'disabled'] as $status) {
        azohoConnections()->transitionStatus($payments, $status);
        $seen[$status] = ($this->item)('payment_methods')->state;
    }

    // Active, but no account is bound yet: aFina starts no payment on it.
    azohoConnections()->upsert(new ConnectionChange(MockPaymentProvider::ID, 'payment', 'live', '', 'active', [], provisionalAccount: true));
    $seen['provisional'] = ($this->item)('payment_methods')->state;

    expect($seen)->toBe(['active' => 'missing', 'degraded' => 'ok', 'paused' => 'ok', 'needs_reauth' => 'ok', 'error' => 'ok',
        'pending_auth' => 'ok', 'disabled' => 'ok', 'provisional' => 'ok']);
});

it('counts a checkout method only while aFina can take payments with it', function () {
    $row = static fn (string $method, bool $active, bool $available) => ['method' => $method, 'active' => $active, 'available' => $available];
    Container::getInstance()->instance(CheckoutPayments::class, new stdClass());
    Container::getInstance()->instance(PaymentMethodCatalog::class, new class ([$row('card', true, true), $row('paused', true, false), $row('off', false, false)]) {
        public function __construct(private array $rows)
        {
        }

        public function methods(object $checkout): array
        {
            return $this->rows;
        }
    });

    expect((new PaymentMethodCodes(Container::getInstance()))->active('live'))->toBe(['card']);
});

it('asks for no payment mappings when payments are not exported', function () {
    expect(($this->item)('payment_methods', ['payments' => ['export' => false]])->state)->toBe('ok');
});

it('misses an unmapped or incomplete tax, and one whose country is unknown', function () {
    azohoMapping(MappingDomains::TAX, '*|*|*|*', ['prices_include_tax' => true], $this->id);
    $incomplete = ($this->item)('taxes');
    ($this->change)(static fn (array $s) => ['organization' => array_diff_key($s['organization'], ['country_code' => 1])] + $s);
    $unknown = ($this->item)('taxes');
    azohoMapping(MappingDomains::TAX, 'SK|*|b2c|*', ['tax_id' => '9000000000111'], $this->id);

    expect([$incomplete->state, $unknown->state, $unknown->fix, ($this->item)('taxes')->state])->toBe(['missing', 'missing', ReadinessItem::FIX_REFRESH, 'ok']);
});

it('takes the word of a project tax resolver, and counts one that fails as missing', function () {
    $resolver = fn (?array $rows) => new class ($rows) implements TaxResolverInterface {
        public function __construct(private ?array $rows)
        {
        }

        public function resolveDocument(Elcreator\aZoho\Tax\TaxContext $context): Elcreator\aZoho\Tax\DocumentTaxDecision
        {
            throw new LogicException('not asked');
        }

        public function resolveLine(Elcreator\aZoho\Tax\TaxContext $context): Elcreator\aZoho\Tax\TaxDecision
        {
            throw new LogicException('not asked');
        }

        public function describeRequirements(Elcreator\aFina\Connections\ConnectionInterface $connection): array
        {
            return $this->rows ?? throw new RuntimeException('token=abc');
        }
    };
    $states = array_map(fn (?array $rows) => ($this->check)([], $resolver($rows))->item('taxes'), [[], [['status' => 'unmapped', 'country' => 'PL']], null]);

    expect(array_column($states, 'state'))->toBe(['ok', 'missing', 'missing'])
        ->and($states[1]->detail)->toContain('PL|*|*|*')
        ->and($states[2]->detail)->toContain('RuntimeException')->not->toContain('abc');
});

it('asks only for the service items the settings use', function () {
    expect(($this->item)('accounts')->detail)->toContain('shipping')->not->toContain('adjustment')
        ->and(($this->item)('accounts', ['shipping' => ['mode' => 'shipping_charge']])->state)->toBe('ok')
        ->and(($this->item)('accounts', ['cost_mismatch' => ['policy' => 'adjustment_line'], 'items' => ['mode' => 'adhoc']])->detail)->toContain('shipping, adjustment, adhoc');
});

it('asks for the shipping item only when the shop can charge for delivery', function (?array $methods, string $state) {
    $methods === null ? Container::getInstance()->make('db.schema')->drop('s_delivery_methods') : azohoDeliveryMethods($methods);
    $item = ($this->item)('accounts');

    expect($item->state)->toBe($state)
        ->and(in_array($item, ($this->check)()->missing(), false))->toBe($state === 'missing');

    // A mapped item always settles it.
    azohoMapping(MappingDomains::ACCOUNT, 'shipping', AZOHO_SHIPPING_ITEM, $this->id);
    expect(($this->item)('accounts')->state)->toBe('ok');
})->with([
    'no method, electronic only' => [[], 'ok'],
    'paid method switched off' => [[['cost' => 5, 'active' => false]], 'ok'],
    'pickup, whatever its row says' => [[['class' => 'PickupDelivery', 'cost' => 5]], 'ok'],
    'free courier' => [[['settings' => '{"cities":[{"city":"Nitra","extra_cost":"0"}]}'], ['class' => 'PickupDelivery']], 'ok'],
    'paid courier' => [[['class' => 'PickupDelivery'], ['cost' => 5]], 'missing'],
    'courier charging for a city' => [[['settings' => '{"cities":[{"city":"Nitra","extra_cost":"3.50"}]}']], 'missing'],
    'courier with unreadable settings' => [[['settings' => '{broken']], 'unconfirmed'],
    'own class with a cost' => [[['class' => 'Shop\\Parcel', 'cost' => 2]], 'missing'],
    'own class with a formula' => [[['class' => 'Shop\\Parcel', 'formula' => 'weight * 2']], 'missing'],
    'own class that says nothing' => [[['class' => 'Shop\\Parcel'], ['class' => 'PickupDelivery']], 'unconfirmed'],
    'own class that says nothing beside a paid one' => [[['class' => 'Shop\\Parcel'], ['cost' => 5]], 'missing'],
    'no table' => [null, 'unconfirmed'],
]);

it('warns without blocking when it cannot tell whether the shop charges for delivery', function () {
    azohoReadyMappings(azohoConnections()->get($this->id));
    azohoUnmap(MappingDomains::ACCOUNT, 'shipping', $this->id);
    azohoDeliveryMethods([['class' => 'Shop\\Parcel']]);
    $warned = ($this->check)();
    $other = ($this->item)('accounts', ['items' => ['mode' => 'adhoc']]);

    expect([$warned->ready(), $warned->item('accounts')->state, $warned->item('accounts')->fix])->toBe([true, 'unconfirmed', ReadinessItem::FIX_MAPPINGS])
        ->and($warned->item('accounts')->detail)->toContain('azoho.account shipping')
        ->and($other->state)->toBe('missing')
        ->and($other->detail)->toContain('adhoc')->not->toContain('shipping');
});

it('asks for the shipping item in shipping_charge mode when a tax of shipping needs a line', function () {
    $charge = ['shipping' => ['mode' => 'shipping_charge']];
    $state = fn (array $package = []) => ($this->item)('accounts', $charge + $package)->state;
    azohoMapping(MappingDomains::TAX, '*|*|*|*', ['tax_id' => '9000000000111'], $this->id);
    $seen = ['taxed' => $state()];

    azohoMapping(MappingDomains::TAX_RATE, 'SK|0.00', ['tax_exemption_id' => '555'], $this->id);
    $seen['a rate may be exempt'] = $state();
    $seen['rates not read'] = $state(['tax' => ['line_data_mode' => 'ignore']]);

    azohoMapping(MappingDomains::TAX, 'SK|*|b2c|product', ['tax_exemption_id' => '555'], $this->id);
    $seen['only products exempt'] = $state(['tax' => ['line_data_mode' => 'ignore']]);

    azohoMapping(MappingDomains::TAX, 'SK|*|b2c|shipping', ['tax_exemption_id' => '555'], $this->id);
    $seen['shipping exempt'] = $state();
    azohoUnmap(MappingDomains::TAX, 'SK|*|b2c|shipping', $this->id);
    azohoMapping(MappingDomains::TAX, 'SK|*|b2c|shipping', ['tax_id' => '9000000000111', 'tax_treatment_code' => 'uk_x'], $this->id);
    $seen['shipping with a treatment'] = $state();
    azohoDeliveryMethods([]);
    $seen['nothing charged'] = $state();

    expect($seen)->toBe(['taxed' => 'ok', 'a rate may be exempt' => 'unconfirmed', 'rates not read' => 'ok', 'only products exempt' => 'ok',
        'shipping exempt' => 'missing', 'shipping with a treatment' => 'missing', 'nothing charged' => 'ok']);
});

it('judges the settings about to be stored, not the stored ones, in both directions', function () {
    $stored = fn (array $azoho) => ($this->change)(static fn (array $s) => ['azoho' => $azoho] + $s);
    // As aFina passes them: the whole settings, where a cleared one is absent.
    $proposed = function (string $key, ?array $azoho): string {
        $fields = array_diff_key(azohoConnections()->get($this->id)->config(), ['azoho' => 1]);

        return ($this->check)([], null, $azoho === null ? $fields : $fields + ['azoho' => $azoho])->item($key)->state;
    };
    azohoMapping(MappingDomains::CURRENCY, 'EUR', '9000000000101', $this->id);
    azohoMapping(MappingDomains::ACCOUNT, 'shipping', AZOHO_SHIPPING_ITEM, $this->id);
    azohoMapping(MappingDomains::TAX, 'SK|*|b2c|*', ['tax_id' => '9000000000111'], $this->id);
    $strict = ['items' => ['mode' => 'adhoc'], 'readiness' => ['currencies' => ['CZK'], 'countries' => ['PL']]];
    $keys = ['currencies', 'taxes', 'accounts'];
    $seen = ['added' => array_map(fn (string $key) => $proposed($key, $strict), $keys)];

    $stored($strict);
    $seen['cleared'] = array_map(fn (string $key) => $proposed($key, null), $keys);
    // Without proposed settings (the tab) the stored ones count.
    $seen['stored'] = array_map(fn (string $key) => ($this->item)($key)->state, $keys);

    expect($seen)->toBe([
        'added' => ['missing', 'missing', 'missing'],
        'cleared' => ['ok', 'ok', 'ok'],
        'stored' => ['missing', 'missing', 'missing'],
    ]);
});

it('asks for payment mappings when the save switches payments on, and not when it switches them off', function () {
    $state = fn (?array $azoho) => ($this->check)([], null, ['azoho' => $azoho] + azohoConnections()->get($this->id)->config())->item('payment_methods')->state;
    $off = ['payments' => ['export' => false]];
    $seen = [($this->item)('payment_methods')->state, $state($off)];
    ($this->change)(static fn (array $s) => ['azoho' => $off] + $s);
    array_push($seen, ($this->item)('payment_methods')->state, $state(['payments.export' => true]), $state(null));

    expect($seen)->toBe(['missing', 'ok', 'ok', 'missing', 'missing']);
});

it('misses routing that would leave orders without a connection', function () {
    $alone = ($this->item)('routing');
    $other = azohoConnection('shop-cz', ['organization_id' => '9', 'export_enabled' => true]);
    $several = ($this->item)('routing');
    azohoMapping(MappingDomains::ROUTE, 'domain:cz', 'shop-cz');
    $elsewhere = ($this->item)('routing');
    azohoMapping(MappingDomains::ROUTE, 'default', 'shop-new');
    $routed = ($this->item)('routing');
    azohoMapping(MappingDomains::ROUTE, 'domain:old', 'shop-gone');
    $dead = ($this->item)('routing');

    expect([$alone->state, $several->state, $elsewhere->state, $routed->state, $dead->state])->toBe(['ok', 'missing', 'missing', 'ok', 'missing'])
        ->and($several->detail)->toContain($other->accountKey())
        ->and($elsewhere->detail)->toContain('shop-new')
        ->and($dead->detail)->toContain('domain:old');
});

describe('switching the export on', function () {
    beforeEach(function () {
        if (!azohoOrganizationField()) {
            $this->markTestSkipped('This aFina asks no source before a save with an organization field.');
        }
    });

    it('is refused with the reason until the connection is ready', function () {
        $refused = azohoCatch(fn () => ($this->save)(['export_enabled' => '1']));
        $off = ($this->exporting)();
        $this->fake->clearJournal();
        azohoReadyMappings(azohoConnections()->get($this->id));
        ($this->save)(['export_enabled' => '1']);

        expect($refused)->toBeInstanceOf(ConnectionRefused::class)
            ->and([$refused->reason, $refused->field])->toBe([ConnectionRefused::INVALID, 'config.export_enabled'])
            ->and($refused->getMessage())->toContain('cannot be switched on yet')->toContain('Currencies, Payment methods, Taxes, Service items')->toContain('Zoho tab')
            ->and($off)->toBeFalse()
            ->and(($this->exporting)())->toBeTrue();
    });

    it('keeps the whole reason within what aFina shows, when everything is missing', function () {
        azohoConnections()->transitionStatus($this->id, 'paused');
        ($this->change)(static fn (array $s) => array_diff_key($s, ['org_snapshot' => 1]));
        azohoMapping(MappingDomains::ROUTE, 'default', 'shop-gone');

        expect(azohoCatch(fn () => ($this->save)(['export_enabled' => '1', 'organization_id' => null]))->getMessage())
            ->toContain('Zoho account, Organization, Zoho reference data, Currencies, Payment methods, Taxes, Service items, Order routing.')
            ->toContain('The Zoho tab in aFina says how.');
    });

    it('is refused on a connection that is only being created', function () {
        $create = fn (array $fields) => $this->services['manager']->create('zoho', '', 'live', 'shop-second', $fields + ['data_centre' => 'eu']);

        expect(azohoCatch(fn () => $create(['export_enabled' => '1']))->getMessage())->toContain('Connect the Zoho account first')
            ->and($create(['export_enabled' => '0'])->connection->status())->toBe('pending_auth');
    });

    it('is refused by the console command, which a ready connection passes', function () {
        $run = function (): array {
            $command = new ConnectionUpdateCommand();
            // The suite has no console application, so the command gets its input and output by hand.
            $command->setLaravel(Container::getInstance());
            $command->setInput(new ArrayInput(['connection' => $this->id, '--config' => ['export_enabled=true']], $command->getDefinition()));
            $command->setOutput(new OutputStyle(new ArrayInput([]), $output = new BufferedOutput()));

            return [Container::getInstance()->call([$command, 'handle']), $output->fetch()];
        };

        [$refused, $text] = $run();
        $off = ($this->exporting)();
        azohoReadyMappings(azohoConnections()->get($this->id));
        [$passed] = $run();

        expect($refused)->not->toBe(0)
            ->and($text)->toContain('cannot be switched on yet')
            ->and($off)->toBeFalse()
            ->and($passed)->toBe(0)
            ->and(($this->exporting)())->toBeTrue();
    });

    it('refuses a degraded connection, whose orders would all wait', function () {
        azohoReadyMappings(azohoConnections()->get($this->id));
        azohoConnections()->transitionStatus($this->id, 'degraded');

        expect(fn () => ($this->save)(['export_enabled' => '1']))->toThrow(ConnectionRefused::class)
            ->and(($this->exporting)())->toBeFalse();
    });

    it('never questions an export that is on: other settings save, it goes on exporting, and it can be switched off', function () {
        ($this->change)(static fn (array $s) => ['export_enabled' => true] + $s);
        azohoConnections()->transitionStatus($this->id, 'degraded');
        // Nothing mapped, the snapshot a month old, and a check that would fail if it were asked.
        $this->fake->freeze('2027-01-07T10:00:00Z');
        Container::getInstance()->bind(Elcreator\aZoho\Readiness\ReadinessChecker::class, static fn () => throw new LogicException('asked'));

        $saved = ($this->save)(['label' => 'Renamed', 'export_enabled' => '1']);
        $consumers = (new Consumers(static fn () => throw new LogicException('not delivered here')))->register(new SubscriptionRegistry(), new Repository(), [$saved->connection]);
        $on = ($this->exporting)();
        ($this->save)(['export_enabled' => '0']);

        expect($saved->connection->config()['label'])->toBe('Renamed')
            ->and($on)->toBeTrue()
            ->and($consumers)->toHaveCount(2)
            ->and(($this->exporting)())->toBeFalse();
    });

    it('is decided on the settings of the same save', function () {
        $errors = function (array $azoho): array {
            $current = azohoConnections()->get($this->id);

            try {
                $this->services['manager']->validateFields($this->services['manager']->schema('zoho'),
                    ['export_enabled' => true, 'azoho' => $azoho] + $current->config(), 'live', $current);
            } catch (ConnectionRefused $e) {
                return $e->details;
            }

            return [];
        };
        azohoReadyMappings(azohoConnections()->get($this->id));
        $adhoc = $errors(['items' => ['mode' => 'adhoc']]);
        ($this->change)(static fn (array $s) => ['azoho' => ['items' => ['mode' => 'adhoc']]] + $s);

        expect($adhoc)->toHaveCount(1)
            ->and($adhoc[0])->toContain('Service items')
            ->and($errors([]))->toBe([]);
    });

    it('is not touched by other settings of a connection whose export is off', function () {
        expect(($this->save)(['label' => 'Renamed', 'export_enabled' => '0'])->connection->config()['label'])->toBe('Renamed');
    });
});
