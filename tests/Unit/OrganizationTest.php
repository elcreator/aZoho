<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aZoho\Exceptions\ConfigurationException;
use Elcreator\aZoho\Exceptions\ConnectionStateException;
use Elcreator\aZoho\Exceptions\RateLimitException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Http\RateLimiter;
use Elcreator\aZoho\Http\ZohoClientConfig;
use Elcreator\aZoho\OAuth\Scopes;
use Elcreator\aZoho\Organization\OrganizationService;
use Elcreator\aZoho\Testing\Fault;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-07T10:00:00Z');
    $this->http = azohoHttp($this->fake);
    $this->services = azohoServices($this->fake, $this->http);
    $this->orgs = $this->services['organizations'];
    // The suite's default connection holds the first organization; it would count as a duplicate.
    azohoConnections()->transitionStatus($GLOBALS['azohoConnectionId'], 'disabled');
    $this->connect = fn (string $key = 'shop-new', string $dc = 'eu') => $this->services['oauth']
        ->selfClient(azohoPendingConnection($key, $dc)->id(), $dc, $this->fake->issueSelfClientCode(Scopes::required(), $dc))->id();
    $this->id = ($this->connect)();
    $this->fake->clearJournal();
});

it('lists the organizations of the Zoho login without an organization id or a budget slot', function () {
    $list = $this->orgs->organizations($this->id);
    $call = $this->fake->lastCall();

    expect(array_column($list['organizations'], 'organization_id'))->toBe([FakeZohoBooks::ORGANIZATION_ID, FakeZohoBooks::SECOND_ORGANIZATION_ID])
        ->and($list['organizations'][0])->toBe([
            'organization_id' => FakeZohoBooks::ORGANIZATION_ID,
            'name' => 'Example Shop SK',
            'is_default_org' => true,
            'fiscal_year_start_month' => 0,
            'time_zone' => 'Europe/Bratislava',
            'currency_code' => 'EUR',
            'country' => 'Slovakia',
            'country_code' => 'SK',
            'edition' => 'global',
        ])
        ->and($list['selected'])->toBeNull()
        ->and($call->path)->toBe('/books/v3/organizations')
        ->and($call->query)->toBe([])
        ->and(DB::table('azoho_rate_windows')->count())->toBe(0);
});

it('lists only the organizations of the connection data centre', function () {
    $this->fake->addOrganization(['organization_id' => '30000000001', 'name' => 'Example US', 'time_zone' => 'America/New_York', 'currency_code' => 'USD', 'country_code' => 'US', 'version' => 'us'], 'us');
    $us = ($this->connect)('shop-us', 'us');

    expect(array_column($this->orgs->organizations($us)['organizations'], 'organization_id'))->toBe(['30000000001']);
});

it('keeps the organization-less client to the organization list', function () {
    $client = $this->services['clients']->forAccount(azohoConnections()->get($this->id));

    $e = azohoCatch(fn () => $client->get('/contacts'));

    expect($e)->toBeInstanceOf(ConfigurationException::class)
        ->and($e->errorCode)->toBe(ConfigurationException::ORGANIZATION)
        ->and($this->fake->calls())->toBe([]);
});

it('selects an organization and stores its details and the metadata snapshot', function () {
    $result = $this->orgs->select($this->id, FakeZohoBooks::ORGANIZATION_ID);
    $settings = $result['connection']->config();
    $snapshot = $settings['org_snapshot'];

    expect($result['metadata_error'])->toBeNull()
        ->and($settings['organization_id'])->toBe(FakeZohoBooks::ORGANIZATION_ID)
        ->and($settings['organization'])->toMatchArray(['name' => 'Example Shop SK', 'country_code' => 'SK', 'currency_code' => 'EUR', 'time_zone' => 'Europe/Bratislava', 'edition' => 'global', 'fetched_at' => '2026-12-07T10:00:00+00:00'])
        ->and($snapshot['fetched_at'])->toBe('2026-12-07T10:00:00+00:00')
        ->and(array_column($snapshot['taxes'], 'tax_name'))->toContain('VAT 23%')
        ->and(array_column($snapshot['currencies'], 'currency_code'))->toContain('EUR')
        ->and(array_column($snapshot['accounts'], 'account_type'))->toEqualCanonicalizing(['bank', 'cash', 'income', 'other_current_liability'])
        ->and(array_column($snapshot['templates'], 'template_id'))->toBe(['9000000000951', '9000000000952'])
        ->and($snapshot['payment_modes'])->toBe(OrganizationService::PAYMENT_MODES)
        ->and($snapshot['tax_exemptions'])->toBe([])
        ->and(array_keys($snapshot['unavailable']))->toBe(['tax_exemptions'])
        ->and(array_column($this->fake->calls(), 'path'))->toContain('/books/v3/settings/taxes', '/books/v3/chartofaccounts', '/books/v3/invoices/templates');
});

it('loads tax exemptions where the edition has them', function () {
    $this->fake->addOrganization(['organization_id' => '30000000001', 'name' => 'Example US', 'time_zone' => 'America/New_York', 'currency_code' => 'USD', 'country_code' => 'US', 'version' => 'us'], 'us');
    $this->fake->state()->organizations['30000000001']['tax_exemptions'] = [['tax_exemption_id' => '9000000000971', 'tax_exemption_code' => 'RESALE', 'description' => 'Resale', 'type' => 'customer']];
    $us = ($this->connect)('shop-us', 'us');

    $snapshot = $this->orgs->select($us, '30000000001')['connection']->config()['org_snapshot'];

    expect($snapshot['unavailable'])->toBe([])
        ->and(array_column($snapshot['tax_exemptions'], 'tax_exemption_code'))->toBe(['RESALE']);
});

it('refuses an organization outside the list, or one another connection uses', function () {
    $unknown = azohoCatch(fn () => $this->orgs->select($this->id, '99999999999'));
    $other = ($this->connect)('shop-other');
    $this->orgs->select($other, FakeZohoBooks::SECOND_ORGANIZATION_ID);
    $duplicate = azohoCatch(fn () => $this->orgs->select($this->id, FakeZohoBooks::SECOND_ORGANIZATION_ID));

    azohoConnections()->transitionStatus($other, 'disabled');

    expect($unknown->errorCode)->toBe(ConnectionStateException::ORG_UNKNOWN)
        ->and($duplicate->errorCode)->toBe(ConnectionStateException::DUPLICATE_ORG)
        ->and($this->orgs->select($this->id, FakeZohoBooks::SECOND_ORGANIZATION_ID)['connection']->config()['organization_id'])->toBe(FakeZohoBooks::SECOND_ORGANIZATION_ID);
});

it('refuses an organization a concurrent choice claimed after the settings scan', function () {
    $other = ($this->connect)('shop-other');
    $armed = true;
    // The other manager commits its choice right after this one scanned the connections. On the
    // single SQLite connection that write joins this transaction and is rolled back with it.
    DB::listen(function ($query) use (&$armed, $other) {
        if (!$armed || !str_contains($query->sql, '"afina_connections"') || !str_contains($query->sql, '"provider" = ?')) {
            return;
        }

        $armed = false;
        $connection = azohoConnections()->get($other);
        $this->services['connections']->updateSettings($connection, fn (array $s) => ['organization_id' => FakeZohoBooks::SECOND_ORGANIZATION_ID] + $s);
        DB::table('azoho_organization_claims')->insert(['data_centre' => 'eu', 'organization_id' => FakeZohoBooks::SECOND_ORGANIZATION_ID, 'connection_id' => $other, 'claimed_at' => '2026-12-07 10:00:00']);
    });

    $e = azohoCatch(fn () => $this->orgs->select($this->id, FakeZohoBooks::SECOND_ORGANIZATION_ID));

    expect($armed)->toBeFalse()
        ->and($e)->toBeInstanceOf(ConnectionStateException::class)
        ->and($e->errorCode)->toBe(ConnectionStateException::DUPLICATE_ORG)
        ->and(azohoConnections()->get($this->id)->config()['organization_id'])->toBeNull();
});

it('keeps one claim per connection and takes over a stale one', function () {
    $other = ($this->connect)('shop-other');
    $claims = fn () => DB::table('azoho_organization_claims')->orderBy('organization_id')->get()
        ->map(fn ($r) => [$r->data_centre, $r->organization_id, $r->connection_id])->all();

    $this->orgs->select($other, FakeZohoBooks::SECOND_ORGANIZATION_ID);
    $this->orgs->select($other, FakeZohoBooks::ORGANIZATION_ID);
    $this->orgs->select($this->id, FakeZohoBooks::SECOND_ORGANIZATION_ID);
    $moved = $claims();
    // A claim left behind by a connection that no longer names the pair is stale.
    DB::table('azoho_organization_claims')->where('connection_id', $this->id)->update(['connection_id' => $other]);
    $this->orgs->select($this->id, FakeZohoBooks::SECOND_ORGANIZATION_ID);

    expect($moved)->toBe([
        ['eu', FakeZohoBooks::ORGANIZATION_ID, $other],
        ['eu', FakeZohoBooks::SECOND_ORGANIZATION_ID, $this->id],
    ])->and($claims())->toBe($moved);
});

it('refuses another organization once the connection has Zoho documents', function () {
    $this->orgs->select($this->id, FakeZohoBooks::ORGANIZATION_ID);
    (new ExternalReferenceRepository())->attach(new ReferenceBinding(new ReferenceQuery('zoho', 'zoho.books.invoice', 'scommerce.order', '813', $this->id), '460000000000001'));

    $e = azohoCatch(fn () => $this->orgs->select($this->id, FakeZohoBooks::SECOND_ORGANIZATION_ID));

    expect($e->errorCode)->toBe(ConnectionStateException::ORG_CHANGE_FORBIDDEN)
        ->and(azohoConnections()->get($this->id)->config()['organization_id'])->toBe(FakeZohoBooks::ORGANIZATION_ID)
        ->and(DB::table('azoho_organization_claims')->pluck('organization_id', 'connection_id')->all())->toBe([$this->id => FakeZohoBooks::ORGANIZATION_ID])
        ->and($this->orgs->select($this->id, FakeZohoBooks::ORGANIZATION_ID)['metadata_error'])->toBeNull();
});

it('drops the old snapshot when the organization changes', function () {
    $this->orgs->select($this->id, FakeZohoBooks::ORGANIZATION_ID);
    $this->fake->inject(Fault::serverError(500), 'GET', 'organizations/' . FakeZohoBooks::SECOND_ORGANIZATION_ID);

    $result = $this->orgs->select($this->id, FakeZohoBooks::SECOND_ORGANIZATION_ID);

    expect($result['metadata_error'])->toBe(TransientException::SERVER)
        ->and($result['connection']->config()['organization_id'])->toBe(FakeZohoBooks::SECOND_ORGANIZATION_ID)
        ->and($result['connection']->config())->not->toHaveKey('org_snapshot');
});

it('keeps the selection when the snapshot fails, and refreshes it later', function () {
    $this->fake->inject(Fault::serverError(503), 'GET', 'settings/taxes');

    $result = $this->orgs->select($this->id, FakeZohoBooks::ORGANIZATION_ID);
    $this->fake->advance(3600);
    $refreshed = $this->orgs->refreshMetadata($this->id)->config();

    expect($result['metadata_error'])->toBe(TransientException::SERVER)
        ->and($result['connection']->config()['organization_id'])->toBe(FakeZohoBooks::ORGANIZATION_ID)
        ->and($result['connection']->config())->not->toHaveKey('org_snapshot')
        ->and($refreshed['org_snapshot']['fetched_at'])->toBe('2026-12-07T11:00:00+00:00')
        ->and($refreshed['organization']['fetched_at'])->toBe('2026-12-07T11:00:00+00:00');
});

it('marks optional sections unavailable but stops on rate limits', function () {
    $this->orgs->select($this->id, FakeZohoBooks::ORGANIZATION_ID);
    $this->fake->inject(Fault::serverError(500), 'GET', 'invoices/templates');

    $snapshot = $this->orgs->refreshMetadata($this->id)->config()['org_snapshot'];
    $this->fake->inject(Fault::rateLimited(30, 44), 'GET', 'chartofaccounts');
    $limited = azohoCatch(fn () => $this->orgs->refreshMetadata($this->id));

    expect($snapshot['unavailable'])->toBe(['templates' => TransientException::SERVER, 'tax_exemptions' => TransientException::UNKNOWN])
        ->and($snapshot['templates'])->toBe([])
        ->and($limited)->toBeInstanceOf(RateLimitException::class);
});

it('picks up a changed organization time zone, which the rate limiter then counts in', function () {
    $this->orgs->select($this->id, FakeZohoBooks::ORGANIZATION_ID);
    $this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['organization']['time_zone'] = 'Asia/Tokyo';

    $connection = $this->orgs->refreshMetadata($this->id);
    $config = ZohoClientConfig::fromConnection($connection);
    DB::table('azoho_rate_windows')->delete();
    $this->services['clients']->forConnection($connection)->get('/contacts');

    expect($connection->config()['organization']['time_zone'])->toBe('Asia/Tokyo')
        ->and($config->timeZone->getName())->toBe('Asia/Tokyo')
        ->and(DB::table('azoho_rate_windows')->where('organization_id', FakeZohoBooks::ORGANIZATION_ID)->where('window_kind', RateLimiter::DAY)->pluck('window_start')->all())
        ->toBe(['2026-12-06 15:00:00']);
});
