<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Connections\ConnectionRefused;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\ConfigurationException;
use Elcreator\aZoho\Exceptions\ConnectionStateException;
use Elcreator\aZoho\OAuth\Scopes;
use Elcreator\aZoho\Organization\OrganizationClaims;
use Elcreator\aZoho\Support\SiteUrls;
use Elcreator\aZoho\Testing\Fault;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    if (!azohoOrganizationField()) {
        $this->markTestSkipped('This aFina lists no choices after connect, so aZoho has no organization field on its form.');
    }

    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-07T10:00:00Z');
    $this->http = azohoHttp($this->fake);
    $this->services = azohoServices($this->fake, $this->http);
    $this->manager = $this->services['manager'];
    azohoConnections()->transitionStatus($GLOBALS['azohoConnectionId'], 'disabled');
    // A connected connection that has not chosen its organization.
    $this->connectedWithoutOrganization = function (string $key = 'kernel-shop'): string {
        $id = $this->manager->create('zoho', '', 'live', $key, ['label' => 'Made in aFina', 'data_centre' => 'eu'],
            ['client_id' => FakeZohoBooks::CLIENT_ID, 'client_secret' => FakeZohoBooks::CLIENT_SECRET], '1')->connection->id();
        $this->services['oauth']->selfClient($id, 'eu', $this->fake->issueSelfClientCode(Scopes::required()));
        $this->manager->test($id);

        return $id;
    };
    // What aFina's form posts: the settings it shows, with the organization.
    $this->save = fn (string $id, ?string $organization) => $this->manager->update($id, azohoConnections()->get($id)->configRevision(),
        ['label' => 'Made in aFina', 'data_centre' => 'eu'] + ($organization === null ? [] : ['organization_id' => $organization]));
    // Another save of the settings while Zoho answers the next organization list.
    $this->meanwhile = function (string $id, callable $change): void {
        $done = false;
        $this->http->globalRequestMiddleware(function ($request) use (&$done, $id, $change) {
            if (!$done && str_ends_with($request->getUri()->getPath(), '/organizations')) {
                $done = true;
                $this->services['connections']->updateSettings(azohoConnections()->get($id), $change);
            }

            return $request;
        });
    };
    $this->settings = fn (string $id) => azohoConnections()->get($id)->config();
    $this->claimed = fn (string $id) => DB::table(OrganizationClaims::TABLE)->where('connection_id', $id)->pluck('organization_id')->all();
});

it('lists the organizations of the login as choices of the form field', function () {
    $id = ($this->connectedWithoutOrganization)();

    $choices = $this->manager->fieldChoices($id, 'organization_id');

    expect(array_column($choices, 'value'))->toBe([FakeZohoBooks::ORGANIZATION_ID, FakeZohoBooks::SECOND_ORGANIZATION_ID])
        ->and($choices[0]['label'])->toBe('Example Shop SK (SK, EUR)');
});

it('finishes an organization saved through aFina: claim, record, snapshot and an active connection', function () {
    $id = ($this->connectedWithoutOrganization)();

    $saved = ($this->save)($id, FakeZohoBooks::ORGANIZATION_ID);
    $settings = ($this->settings)($id);

    expect($saved->connection->status())->toBe('active')
        ->and($saved->check->message)->toBe('Connected to the Zoho organization Example Shop SK.')
        ->and($settings['organization_id'])->toBe(FakeZohoBooks::ORGANIZATION_ID)
        ->and($settings['organization'])->toMatchArray(['organization_id' => FakeZohoBooks::ORGANIZATION_ID, 'name' => 'Example Shop SK', 'time_zone' => 'Europe/Bratislava'])
        ->and($settings['org_snapshot']['fetched_at'])->toBe('2026-12-07T10:00:00+00:00')
        ->and(($this->claimed)($id))->toBe([FakeZohoBooks::ORGANIZATION_ID])
        ->and(ZohoConnections::organizationPending(azohoConnections()->get($id)))->toBeFalse();
});

it('refuses a value the login does not list, storing nothing', function () {
    $id = ($this->connectedWithoutOrganization)();

    $e = azohoCatch(fn () => ($this->save)($id, '999'));

    expect($e)->toBeInstanceOf(ConnectionRefused::class)
        ->and(($this->settings)($id)['organization_id'] ?? null)->toBeNull()
        ->and(($this->claimed)($id))->toBe([]);
});

it('refuses an organization another connection holds, from the local check, without asking Zoho', function () {
    $id = ($this->connectedWithoutOrganization)();
    azohoConnection('other-shop');
    $this->fake->clearJournal();

    $e = azohoCatch(fn () => ($this->save)($id, FakeZohoBooks::ORGANIZATION_ID));

    expect($e)->toBeInstanceOf(ConnectionRefused::class)
        ->and($e->getMessage())->toContain('organization_id: Another Zoho connection uses this organization already.')
        ->and($this->fake->calls())->toBe([])
        ->and(($this->settings)($id)['organization_id'] ?? null)->toBeNull();
});

it('does not count a disabled connection or another data centre as a duplicate', function () {
    $id = ($this->connectedWithoutOrganization)();
    azohoConnection('old-shop', [], 'disabled');

    ($this->save)($id, FakeZohoBooks::ORGANIZATION_ID);

    expect(($this->claimed)($id))->toBe([FakeZohoBooks::ORGANIZATION_ID]);
});

it('puts back the recorded organization when a concurrent choice won the claim', function () {
    $id = ($this->connectedWithoutOrganization)();
    ($this->save)($id, FakeZohoBooks::ORGANIZATION_ID);
    azohoConnection('rival', ['organization_id' => FakeZohoBooks::SECOND_ORGANIZATION_ID]);
    // aFina's write after a local check that passed a moment before the rival's choice.
    $this->services['connections']->updateSettings(azohoConnections()->get($id), fn (array $s) => ['organization_id' => FakeZohoBooks::SECOND_ORGANIZATION_ID] + $s);

    $tested = $this->manager->test($id);

    expect($tested->check->status)->toBe('degraded')
        ->and($tested->check->message)->toContain('Another Zoho connection uses this organization already.')
        ->and($tested->check->message)->toContain('previous organization stays')
        ->and(($this->settings)($id)['organization_id'])->toBe(FakeZohoBooks::ORGANIZATION_ID)
        ->and(($this->claimed)($id))->toBe([FakeZohoBooks::ORGANIZATION_ID]);
});

it('clears the choice when a concurrent choice won the claim and there was no organization before', function () {
    $id = ($this->connectedWithoutOrganization)();
    azohoConnection('rival', ['organization_id' => FakeZohoBooks::SECOND_ORGANIZATION_ID]);
    $this->services['connections']->updateSettings(azohoConnections()->get($id), fn (array $s) => ['organization_id' => FakeZohoBooks::SECOND_ORGANIZATION_ID] + $s);

    $tested = $this->manager->test($id);

    expect($tested->check->message)->toContain('choice was cleared')
        ->and(($this->settings)($id)['organization_id'])->toBeNull()
        ->and(($this->settings)($id))->not->toHaveKey('organization')
        ->and(($this->claimed)($id))->toBe([]);
});

it('stores nothing when Zoho is down while the form chooses', function () {
    $id = ($this->connectedWithoutOrganization)();
    $this->fake->inject(Fault::serverError(503), 'GET', 'organizations', 8);

    $e = azohoCatch(fn () => ($this->save)($id, FakeZohoBooks::ORGANIZATION_ID));

    expect($e)->toBeInstanceOf(ConnectionRefused::class)
        ->and(($this->settings)($id)['organization_id'] ?? null)->toBeNull()
        ->and(($this->claimed)($id))->toBe([]);
});

it('leaves a choice to the next check when Zoho goes down while it is finished, and exports nothing meanwhile', function () {
    $id = ($this->connectedWithoutOrganization)();
    $this->services['connections']->updateSettings(azohoConnections()->get($id), fn (array $s) => ['organization_id' => FakeZohoBooks::ORGANIZATION_ID] + $s);
    $this->fake->inject(Fault::serverError(503), 'GET', 'organizations', 8);

    $down = $this->manager->test($id);
    $this->fake->clearJournal();
    $e = azohoCatch(fn () => $this->services['clients']->forConnection(azohoConnections()->get($id)));

    expect($down->check->status)->toBe('degraded')
        ->and(($this->claimed)($id))->toBe([])
        ->and($e)->toBeInstanceOf(ConfigurationException::class)
        ->and($this->fake->calls())->toBe([]);

    $this->fake->clearFaults();
    $up = $this->manager->test($id);

    expect($up->check->status)->toBe('active')
        ->and(($this->claimed)($id))->toBe([FakeZohoBooks::ORGANIZATION_ID])
        ->and(($this->settings)($id)['organization']['name'])->toBe('Example Shop SK');
});

it('takes a snapshot that failed again with the next check, and says so meanwhile', function (Fault $fault) {
    $id = ($this->connectedWithoutOrganization)();
    $this->fake->inject($fault, 'GET', 'settings/taxes', 8);

    $saved = ($this->save)($id, FakeZohoBooks::ORGANIZATION_ID);
    $settings = ($this->settings)($id);

    expect($saved->check->status)->toBe('degraded')
        ->and($saved->check->message)->toContain('taxes and accounts could not be read')
        ->and($settings['organization']['organization_id'])->toBe(FakeZohoBooks::ORGANIZATION_ID)
        ->and($settings)->not->toHaveKey('org_snapshot')
        ->and(($this->claimed)($id))->toBe([FakeZohoBooks::ORGANIZATION_ID]);

    $this->fake->clearFaults();

    expect($this->manager->test($id)->check->status)->toBe('active')
        ->and(($this->settings)($id)['org_snapshot']['taxes'])->not->toBe([]);
})->with(['Zoho down' => [fn () => Fault::serverError(503)], 'refused' => [fn () => Fault::invalidJson(400)]]);

it('refuses to change, clear or drop the organization of a connection with documents', function (?string $organization) {
    $id = ($this->connectedWithoutOrganization)();
    ($this->save)($id, FakeZohoBooks::ORGANIZATION_ID);
    (new ExternalReferenceRepository())->attach(new ReferenceBinding(new ReferenceQuery('zoho', 'zoho.books.invoice', 'scommerce.order', '813', $id), '460000000000001'));

    $e = azohoCatch(fn () => ($this->save)($id, $organization));

    expect($e)->toBeInstanceOf(ConnectionRefused::class)
        ->and($e->getMessage())->toContain('organization_id: The connection has Zoho documents of its organization')
        ->and(($this->settings)($id)['organization_id'])->toBe(FakeZohoBooks::ORGANIZATION_ID)
        ->and(($this->claimed)($id))->toBe([FakeZohoBooks::ORGANIZATION_ID]);
})->with([[FakeZohoBooks::SECOND_ORGANIZATION_ID], [''], [null]]);

it('puts the organization back when a document was made after the form allowed to clear or change it', function (?string $organization, bool $taken) {
    $id = ($this->connectedWithoutOrganization)();
    ($this->save)($id, FakeZohoBooks::ORGANIZATION_ID);
    $this->services['connections']->updateSettings(azohoConnections()->get($id), fn (array $s) => ['organization_id' => $organization] + $s);
    (new ExternalReferenceRepository())->attach(new ReferenceBinding(new ReferenceQuery('zoho', 'zoho.books.invoice', 'scommerce.order', '813', $id), '460000000000001'));
    $rival = $taken ? azohoConnection('rival') : null;

    $tested = $this->manager->test($id);

    expect($tested->check->status)->toBe('degraded')
        ->and($tested->check->message)->toContain('has Zoho documents of its organization');

    if ($rival !== null) {
        // Another connection took it meanwhile: none is used, and no other can be chosen.
        expect(($this->settings)($id)['organization_id'])->toBeNull()
            ->and(azohoCatch(fn () => $this->services['organizations']->finishChoice($this->services['connections']->updateSettings(azohoConnections()->get($id),
                fn (array $s) => ['organization_id' => FakeZohoBooks::SECOND_ORGANIZATION_ID] + $s)->id()))->errorCode)->toBe(ConnectionStateException::ORG_CHANGE_FORBIDDEN);
        azohoConnections()->transitionStatus($rival->id(), 'disabled');
        $this->manager->test($id);
    }

    expect(($this->settings)($id)['organization_id'])->toBe(FakeZohoBooks::ORGANIZATION_ID)
        ->and(($this->settings)($id)['organization']['organization_id'])->toBe(FakeZohoBooks::ORGANIZATION_ID)
        ->and(($this->claimed)($id))->toBe([FakeZohoBooks::ORGANIZATION_ID]);
})->with(['cleared' => [null, false], 'changed' => [FakeZohoBooks::SECOND_ORGANIZATION_ID, false], 'cleared and taken' => [null, true]]);

it('keeps the organization of a connection with documents when the form saves it unchanged', function () {
    $id = ($this->connectedWithoutOrganization)();
    ($this->save)($id, FakeZohoBooks::ORGANIZATION_ID);
    (new ExternalReferenceRepository())->attach(new ReferenceBinding(new ReferenceQuery('zoho', 'zoho.books.invoice', 'scommerce.order', '813', $id), '460000000000001'));

    $saved = ($this->save)($id, FakeZohoBooks::ORGANIZATION_ID);

    expect($saved->connection->status())->toBe('active')
        ->and(($this->settings)($id)['organization_id'])->toBe(FakeZohoBooks::ORGANIZATION_ID);
});

it('releases the claim and drops the record and snapshot when the organization is cleared without documents', function () {
    $id = ($this->connectedWithoutOrganization)();
    ($this->save)($id, FakeZohoBooks::ORGANIZATION_ID);

    $saved = ($this->save)($id, null);
    $settings = ($this->settings)($id);

    expect($settings)->not->toHaveKeys(['organization_id', 'organization', 'org_snapshot'])
        ->and(($this->claimed)($id))->toBe([])
        ->and($saved->check->message)->toContain('Choose the Zoho organization on this connection')
        ->and($saved->connection->status())->toBe('active');

    // Free again for another connection.
    $other = ($this->connectedWithoutOrganization)('second-shop');
    ($this->save)($other, FakeZohoBooks::ORGANIZATION_ID);

    expect(($this->claimed)($other))->toBe([FakeZohoBooks::ORGANIZATION_ID]);
});

it('makes no extra request or write when a finished choice is checked again', function () {
    $id = ($this->connectedWithoutOrganization)();
    ($this->save)($id, FakeZohoBooks::ORGANIZATION_ID);
    $before = azohoConnections()->get($id);
    $this->fake->clearJournal();
    $this->manager->test($id);

    $after = azohoConnections()->get($id);

    expect(array_map(fn ($c) => $c->path, $this->fake->calls()))->toBe(['/books/v3/organizations/' . FakeZohoBooks::ORGANIZATION_ID])
        ->and($after->configRevision())->toBe($before->configRevision())
        ->and($after->config())->toBe($before->config());
});

it('does not hold back a connection whose organization comes from config', function () {
    $declared = ['config-shop' => ['data_centre' => 'eu', 'organization_id' => FakeZohoBooks::ORGANIZATION_ID]];
    Container::getInstance()->make('config')->set('cms.settings.aZoho.connections', $declared);
    $this->services['connections']->syncFromConfig($declared);
    $connection = $this->services['connections']->findByKey('config-shop');

    expect(ZohoConnections::organizationPending($connection))->toBeFalse()
        ->and($this->services['clients']->forConnection($connection))->not->toBeNull()
        ->and(($this->claimed)($connection->id()))->toBe([]);
});

it('keeps an organization from config usable when its entry changes or goes, also one synced before the sync noted it', function () {
    $declared = ['config-shop' => ['data_centre' => 'eu', 'organization_id' => FakeZohoBooks::ORGANIZATION_ID]];
    $config = Container::getInstance()->make('config');
    $this->services['connections']->syncFromConfig($declared);
    $connection = $this->services['connections']->findByKey('config-shop');
    $gone = ZohoConnections::organizationPending($connection);

    // As an earlier version stored it.
    $older = $this->services['connections']->updateSettings($connection, fn (array $s) => array_diff_key($s, [ZohoConnections::ORGANIZATION_DECLARED => 1]));
    $config->set('cms.settings.aZoho.connections', $declared);
    $known = ZohoConnections::organizationPending($older);
    $report = $this->services['connections']->syncFromConfig($declared);
    $config->set('cms.settings.aZoho.connections', ['config-shop' => ['data_centre' => 'eu', 'organization_id' => FakeZohoBooks::SECOND_ORGANIZATION_ID]]);

    expect($gone)->toBeFalse()
        ->and($known)->toBeFalse()
        ->and($report)->toBe(['config-shop' => 'updated'])
        ->and($this->services['connections']->syncFromConfig($declared))->toBe(['config-shop' => 'unchanged'])
        ->and(ZohoConnections::organizationPending($this->services['connections']->findByKey('config-shop')))->toBeFalse();
});

it('finishes an organization chosen on the form of a connection declared in config without one', function () {
    $this->services['connections']->syncFromConfig(['config-shop' => ['data_centre' => 'eu', 'label' => 'Made in aFina']]);
    $id = $this->services['connections']->findByKey('config-shop')->id();
    azohoConnections()->replaceCredentials($id, 0, ['client_id' => FakeZohoBooks::CLIENT_ID, 'client_secret' => FakeZohoBooks::CLIENT_SECRET]);
    $this->services['oauth']->selfClient($id, 'eu', $this->fake->issueSelfClientCode(Scopes::required()));

    ($this->save)($id, FakeZohoBooks::ORGANIZATION_ID);
    $settings = ($this->settings)($id);

    expect(($this->claimed)($id))->toBe([FakeZohoBooks::ORGANIZATION_ID])
        ->and($settings['organization']['name'])->toBe('Example Shop SK')
        ->and($settings)->toHaveKey('org_snapshot')
        ->and($settings['config_declared'])->toBeTrue();
});

it('holds back and clears a form choice on a connection declared in config when its claim is lost', function () {
    $declared = ['config-shop' => ['data_centre' => 'eu']];
    Container::getInstance()->make('config')->set('cms.settings.aZoho.connections', $declared);
    $this->services['connections']->syncFromConfig($declared);
    $id = $this->services['connections']->findByKey('config-shop')->id();
    azohoConnections()->replaceCredentials($id, 0, ['client_id' => FakeZohoBooks::CLIENT_ID, 'client_secret' => FakeZohoBooks::CLIENT_SECRET]);
    $this->services['oauth']->selfClient($id, 'eu', $this->fake->issueSelfClientCode(Scopes::required()));
    azohoConnection('rival');
    $stored = $this->services['connections']->updateSettings(azohoConnections()->get($id), fn (array $s) => ['organization_id' => FakeZohoBooks::ORGANIZATION_ID] + $s);

    expect(azohoCatch(fn () => $this->services['clients']->forConnection($stored)))->toBeInstanceOf(ConfigurationException::class)
        ->and($this->manager->test($id)->check->message)->toContain('choice was cleared')
        ->and(($this->settings)($id)['organization_id'])->toBeNull();
});

it('finishes the newer choice when the organization is changed while Zoho is asked', function () {
    $id = ($this->connectedWithoutOrganization)();
    $this->services['connections']->updateSettings(azohoConnections()->get($id), fn (array $s) => ['organization_id' => FakeZohoBooks::ORGANIZATION_ID] + $s);
    ($this->meanwhile)($id, fn (array $s) => ['organization_id' => FakeZohoBooks::SECOND_ORGANIZATION_ID] + $s);

    $tested = $this->manager->test($id);

    expect($tested->check->status)->toBe('active')
        ->and(($this->settings)($id)['organization_id'])->toBe(FakeZohoBooks::SECOND_ORGANIZATION_ID)
        ->and(($this->settings)($id)['organization']['organization_id'])->toBe(FakeZohoBooks::SECOND_ORGANIZATION_ID)
        ->and(($this->claimed)($id))->toBe([FakeZohoBooks::SECOND_ORGANIZATION_ID]);
});

it('leaves the organization cleared when it is cleared while Zoho is asked', function () {
    $id = ($this->connectedWithoutOrganization)();
    $this->services['connections']->updateSettings(azohoConnections()->get($id), fn (array $s) => ['organization_id' => FakeZohoBooks::ORGANIZATION_ID] + $s);
    ($this->meanwhile)($id, fn (array $s) => ['organization_id' => null] + $s);

    $tested = $this->manager->test($id);

    expect($tested->check->message)->toContain('Choose the Zoho organization')
        ->and(($this->settings)($id)['organization_id'])->toBeNull()
        ->and(($this->settings)($id))->not->toHaveKey('organization')
        ->and(($this->claimed)($id))->toBe([]);
});

it('does not release an organization chosen since it was seen cleared', function () {
    $id = ($this->connectedWithoutOrganization)();
    ($this->save)($id, FakeZohoBooks::ORGANIZATION_ID);
    $before = ($this->settings)($id);

    $this->services['organizations']->releaseChoice($id);

    expect(($this->settings)($id))->toBe($before)
        ->and(($this->claimed)($id))->toBe([FakeZohoBooks::ORGANIZATION_ID]);
});

it('keeps an organization declared in config when another connection holds it too', function () {
    $declared = ['config-shop' => ['data_centre' => 'eu', 'organization_id' => FakeZohoBooks::ORGANIZATION_ID]];
    Container::getInstance()->make('config')->set('cms.settings.aZoho.connections', $declared);
    $this->services['connections']->syncFromConfig($declared);
    $id = $this->services['connections']->findByKey('config-shop')->id();
    azohoConnections()->replaceCredentials($id, 0, ['client_id' => FakeZohoBooks::CLIENT_ID, 'client_secret' => FakeZohoBooks::CLIENT_SECRET]);
    $this->services['oauth']->selfClient($id, 'eu', $this->fake->issueSelfClientCode(Scopes::required()));
    azohoConnection('rival');

    $tested = $this->manager->test($id);

    expect($tested->check->status)->toBe('active')
        ->and(($this->settings)($id)['organization_id'])->toBe(FakeZohoBooks::ORGANIZATION_ID);
});

it('clears the choice when the recorded organization was taken while the choice was open', function () {
    $id = ($this->connectedWithoutOrganization)();
    ($this->save)($id, FakeZohoBooks::ORGANIZATION_ID);
    $this->services['connections']->updateSettings(azohoConnections()->get($id), fn (array $s) => ['organization_id' => FakeZohoBooks::SECOND_ORGANIZATION_ID] + $s);
    azohoConnection('rival-new', ['organization_id' => FakeZohoBooks::SECOND_ORGANIZATION_ID]);
    azohoConnection('rival-old');

    $tested = $this->manager->test($id);
    $settings = ($this->settings)($id);

    expect($tested->check->message)->toContain('choice was cleared')
        ->and($settings['organization_id'])->toBeNull()
        ->and($settings)->not->toHaveKeys(['organization', 'org_snapshot'])
        ->and(($this->claimed)($id))->toBe([]);
});

it('holds back a connection whose stored organization is not the recorded one', function () {
    $connection = azohoConnection('half', ['organization' => ['organization_id' => FakeZohoBooks::SECOND_ORGANIZATION_ID]]);
    $bare = azohoConnection('bare', ['organization' => null, 'organization_id' => '2', 'data_centre' => 'us']);

    expect(ZohoConnections::organizationPending($connection))->toBeTrue()
        ->and(ZohoConnections::organizationPending($bare))->toBeTrue()
        ->and(azohoCatch(fn () => $this->services['clients']->forConnection($connection)))->toBeInstanceOf(ConfigurationException::class);
});

it('keeps the JSON steps working over the shared code', function () {
    $id = ($this->connectedWithoutOrganization)();

    $list = $this->services['organizations']->organizations($id);
    $result = $this->services['organizations']->select($id, FakeZohoBooks::ORGANIZATION_ID);

    expect($list['organizations'])->toHaveCount(2)
        ->and($result['metadata_error'])->toBeNull()
        ->and(($this->settings)($id)['organization']['organization_id'])->toBe(FakeZohoBooks::ORGANIZATION_ID)
        ->and(($this->claimed)($id))->toBe([FakeZohoBooks::ORGANIZATION_ID])
        ->and(ZohoConnections::organizationPending(azohoConnections()->get($id)))->toBeFalse();
});

it('points the module page to aFina\'s connections screen', function () {
    expect((new SiteUrls('https://shop.example.test/', 'https://shop.example.test/manager/'))->afinaModule())
        ->toBe('https://shop.example.test/manager/modules/' . md5('aFina') . '?tab=connections');
});
