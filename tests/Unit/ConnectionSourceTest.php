<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionConfigSync;
use Elcreator\aFina\Connections\ConnectionRefused;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aZoho\aZohoServiceProvider;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Delivery\Consumers;
use Elcreator\aZoho\OAuth\Scopes;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-07T10:00:00Z');
    $this->http = azohoHttp($this->fake);
    $this->services = azohoServices($this->fake, $this->http);
    $this->manager = $this->services['manager'];
    // The suite's default connection holds the seeded organization; it would count as a duplicate.
    azohoConnections()->transitionStatus($GLOBALS['azohoConnectionId'], 'disabled');
    $this->kernelCreate = fn (string $key = 'kernel-shop', string $environment = 'live') => $this->manager->create('zoho', '', $environment, $key,
        ['label' => 'Made in aFina', 'data_centre' => 'eu'], ['client_id' => FakeZohoBooks::CLIENT_ID, 'client_secret' => FakeZohoBooks::CLIENT_SECRET], '1');
    $this->connect = function (string $id): void {
        $this->services['oauth']->selfClient($id, 'eu', $this->fake->issueSelfClientCode(Scopes::required()));
        $this->services['organizations']->select($id, FakeZohoBooks::ORGANIZATION_ID);
    };
});

it('declares the Zoho kind to the kernel from the service provider', function () {
    $app = new Container();
    Container::setInstance($app);
    $app->instance('config', new Repository());
    $app->instance(Crypt::class, new Crypt(Crypt::generateKey()));
    $app->singleton(ConnectionRepository::class);
    $app->singleton(ConnectionSources::class);
    (new aZohoServiceProvider($app))->register();

    $schema = $app->make(ConnectionSources::class)->schema('zoho');

    expect($schema->toArray())->toMatchArray(['provider' => 'zoho', 'type' => 'accounting', 'environments' => ['live', 'test'], 'name' => 'aZoho::global.connection_zoho'])
        ->and(array_map(fn ($f) => [$f->key, $f->type, $f->required, $f->secret], $schema->fields))->toBe([
            ['label', 'string', false, false],
            ['data_centre', 'enum', true, false],
            ...(azohoOrganizationField() ? [['organization_id', 'string', false, false]] : []),
            ['export_enabled', 'bool', false, false],
            ['client_id', 'string', false, true],
            ['client_secret', 'string', false, true],
        ])
        ->and($schema->field('data_centre')->options)->toContain('eu', 'us', 'ca', 'cn')
        ->and([$schema->accountPattern, $schema->accountHelp])->toBe([ZohoConnections::ACCOUNT_PATTERN, 'aZoho::global.field_account_help']);
});

it('has the kernel refuse a connection key aZoho would reject, from any screen, before anything is stored', function () {
    $refused = [];
    $before = DB::table('afina_connections')->count();

    foreach (['Zoho Books', 'Shop', '', '-shop', str_repeat('a', 65)] as $key) {
        try {
            ($this->kernelCreate)($key);
        } catch (ConnectionRefused $e) {
            $refused[] = [$e->reason, $e->field];
        }
    }

    expect($refused)->toBe(array_fill(0, 5, [ConnectionRefused::INVALID, 'account']))
        ->and(DB::table('afina_connections')->count())->toBe($before)
        ->and(($this->kernelCreate)('20109039383')->connection->status())->toBe('pending_auth')
        ->and(preg_match(ZohoConnections::KEY, "shop\n"))->toBe(0);
});

it('creates a Zoho connection through the kernel ConnectionManager that aZoho then connects', function () {
    $saved = ($this->kernelCreate)();
    $id = $saved->connection->id();
    $row = DB::table('afina_connections')->where('id', $id)->first();

    ($this->connect)($id);
    $tested = $this->manager->test($id);

    expect([$saved->connection->environment(), $saved->connection->status(), $saved->connection->managedBy(), $saved->check->status])
        ->toBe(['live', 'pending_auth', 'ui', 'pending_auth'])
        ->and($saved->check->message)->toContain('Connect the Zoho account')
        ->and((string) $row->config)->not->toContain(FakeZohoBooks::CLIENT_SECRET)
        ->and($this->services['connections']->findByKey('kernel-shop')->id())->toBe($id)
        ->and([$tested->check->status, $tested->connection->status()])->toBe(['active', 'active'])
        ->and($tested->check->message)->toBe('Connected to the Zoho organization Example Shop SK.')
        ->and($this->fake->lastCall()->path)->toBe('/books/v3/organizations/' . FakeZohoBooks::ORGANIZATION_ID);
});

it('keeps what OAuth recorded when the kernel saves the form', function () {
    $id = ($this->kernelCreate)()->connection->id();
    ($this->connect)($id);
    $before = azohoConnections()->get($id);

    $this->manager->update($id, $before->configRevision(), ['label' => 'Renamed in aFina', 'data_centre' => 'eu'] + (azohoOrganizationField() ? ['organization_id' => FakeZohoBooks::ORGANIZATION_ID] : []));
    $after = azohoConnections()->get($id);

    expect($after->config())->toMatchArray([
        'label' => 'Renamed in aFina',
        'organization_id' => FakeZohoBooks::ORGANIZATION_ID,
        'api_domain' => $before->config()['api_domain'],
    ])
        ->and($after->config()['org_snapshot'])->toBe($before->config()['org_snapshot'])
        ->and(azohoConnections()->credentials($id))->toHaveKey('refresh_token')
        ->and($after->status())->toBe('active');
});

it('switches the invoice export on and off from the aFina form', function () {
    $id = ($this->kernelCreate)()->connection->id();
    ($this->connect)($id);
    azohoReadyMappings(azohoConnections()->get($id));
    $consumers = function () use ($id): array {
        $delivery = static fn () => throw new LogicException('not delivered here');

        return (new Consumers($delivery))->register(new SubscriptionRegistry(), new Repository(), [azohoConnections()->get($id)]);
    };
    $save = fn (mixed $on) => $this->manager->update($id, azohoConnections()->get($id)->configRevision(),
        ['label' => 'Made in aFina', 'data_centre' => 'eu', 'export_enabled' => $on] + (azohoOrganizationField() ? ['organization_id' => FakeZohoBooks::ORGANIZATION_ID] : []));
    $seen = [$consumers()];

    foreach (['1', '0'] as $on) {
        $save($on);
        $seen[] = $consumers();
    }

    expect(array_map('count', $seen))->toBe([0, 2, 0])
        ->and(azohoConnections()->get($id)->config()['organization_id'])->toBe(FakeZohoBooks::ORGANIZATION_ID);
});

it('never reports a connection active without a read, and never lifts needs_reauth', function () {
    $id = ($this->kernelCreate)()->connection->id();
    $this->services['oauth']->selfClient($id, 'eu', $this->fake->issueSelfClientCode(Scopes::required()));
    $noOrganization = $this->manager->test($id);
    $this->services['organizations']->select($id, FakeZohoBooks::ORGANIZATION_ID);
    azohoConnections()->transitionStatus($id, 'needs_reauth', 'refresh refused');
    $this->fake->clearJournal();

    $reauth = $this->manager->test($id);

    expect([$noOrganization->check->status, $noOrganization->connection->status(), $noOrganization->check->message])
        ->toBe(['active', 'active', 'Connected. Choose the Zoho organization ' . (azohoOrganizationField() ? 'on this connection\'s form in aFina.' : 'in aZoho.')])
        ->and([$reauth->check->status, $reauth->connection->status()])->toBe(['needs_reauth', 'needs_reauth'])
        ->and($this->fake->calls())->toBe([]);
});

it('asks for a new grant when the data centre is changed after connecting', function () {
    $id = ($this->kernelCreate)()->connection->id();
    ($this->connect)($id);

    $saved = $this->manager->update($id, azohoConnections()->get($id)->configRevision(), ['label' => 'Made in aFina', 'data_centre' => 'us']);

    expect([$saved->check->status, $saved->connection->status()])->toBe(['needs_reauth', 'needs_reauth'])
        ->and($saved->check->message)->toContain('data centre');
});

it('reports a Zoho connection declared in the aFina config as an error', function () {
    $connection = azohoConnections()->upsert(new ConnectionChange('zoho', 'accounting', 'live', 'from-afina-config', 'pending_auth', ['data_centre' => 'eu'], null, 'from-afina-config'));

    $check = $this->manager->test($connection->id())->check;

    expect($check->status)->toBe('error')
        ->and($check->message)->toContain('cms.settings.aZoho.connections');
});

it('refuses a kernel delete while Zoho references or a grant exist', function () {
    $pending = ($this->kernelCreate)('pending')->connection->id();
    $id = ($this->kernelCreate)()->connection->id();
    ($this->connect)($id);
    (new ExternalReferenceRepository())->attach(new ReferenceBinding(new ReferenceQuery('zoho', 'zoho.books.contact', 'evo.web_user', '15', $id, 'live'), '4600001'));

    $this->manager->delete($pending);
    $refused = azohoCatch(fn () => $this->manager->delete($id));

    expect(DB::table('afina_connections')->where('id', $pending)->exists())->toBeFalse()
        ->and($refused)->toBeInstanceOf(ConnectionRefused::class)
        ->and($refused->reason)->toBe(ConnectionRefused::IN_USE)
        ->and($refused->details[array_key_last($refused->details)])->toContain('disconnect it in aZoho first');
});

it('lets the config path and the kernel path meet without duplicates', function () {
    ($this->kernelCreate)('made-in-afina');
    $declared = ['made-in-afina' => ['data_centre' => 'eu'], 'kit' => ['data_centre' => 'eu', 'label' => 'Kit']];

    $first = $this->services['connections']->syncFromConfig($declared);
    $second = $this->services['connections']->syncFromConfig($declared);
    $kernel = (new ConnectionConfigSync(azohoConnections(), $this->manager, fn () => null))->sync([]);

    expect($first)->toBe(['made-in-afina' => 'skipped: the key belongs to a connection managed in the UI', 'kit' => 'created'])
        ->and($second['kit'])->toBe('unchanged')
        ->and(array_map(fn ($c) => $c->accountKey(), azohoConnections()->list('zoho')))->toEqualCanonicalizing(['shop-eu', 'made-in-afina', 'kit'])
        ->and($kernel['disabled'])->toBe([])
        ->and($this->services['connections']->findByKey('kit')->status())->toBe('pending_auth');
});

it('degrades instead of failing while Zoho is unavailable', function () {
    $id = ($this->kernelCreate)()->connection->id();
    ($this->connect)($id);
    $this->fake->inject(\Elcreator\aZoho\Testing\Fault::serverError(503), 'GET', '/books/v3/organizations/*');

    $saved = $this->manager->test($id);

    expect([$saved->check->status, $saved->connection->status()])->toBe(['degraded', 'degraded']);
});

it('leaves a paused or disabled connection alone and calls no Zoho', function (string $status) {
    $id = ($this->kernelCreate)()->connection->id();
    ($this->connect)($id);
    azohoConnections()->transitionStatus($id, $status);
    $this->fake->clearJournal();

    $tested = $this->manager->test($id);
    $saved = $this->manager->update($id, azohoConnections()->get($id)->configRevision(), ['label' => 'Renamed', 'data_centre' => 'eu']);

    expect([$tested->connection->status(), $tested->check->checked, $saved->connection->status()])->toBe([$status, false, $status])
        ->and($tested->check->message)->toContain("is {$status}")
        ->and($this->fake->calls())->toBe([]);
})->with(['paused', 'disabled']);

it('lets a test bring a connection back from error or pending_auth after a read', function (string $status) {
    $id = ($this->kernelCreate)()->connection->id();
    ($this->connect)($id);
    azohoConnections()->transitionStatus($id, $status);

    $tested = $this->manager->test($id);

    expect([$tested->check->status, $tested->connection->status()])->toBe(['active', 'active'])
        ->and($this->fake->lastCall()->path)->toBe('/books/v3/organizations/' . FakeZohoBooks::ORGANIZATION_ID);
})->with(['error', 'pending_auth']);

it('declares accounts-server, so aFina\'s public callback bounce passes it on', function () {
    if (!interface_exists(\Elcreator\aFina\Connections\OAuth\GrantVerifyingConnectionSource::class)) {
        $this->markTestSkipped('This aFina has no Connect that picks the token endpoint (K75).');
    }

    $sources = new ConnectionSources();
    $sources->add(\Elcreator\aZoho\Connections\ZohoConnectionSource::make(azohoConnections(), fn () => $this->services['clients']));
    $profile = $sources->oauthProfile(azohoPendingConnection('declared-shop'));

    expect($sources->redirectParams())->toBe(['accounts-server'])
        ->and($profile->tokenEndpoint->param)->toBe('accounts-server');
});
