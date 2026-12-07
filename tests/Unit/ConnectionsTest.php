<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aZoho\Console\ConnectionsSyncCommand;
use Elcreator\aZoho\Console\MetadataCommand;
use Elcreator\aZoho\Exceptions\ConfigurationException;
use Elcreator\aZoho\Exceptions\ConnectionStateException;
use Elcreator\aZoho\OAuth\Scopes;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-07T10:00:00Z');
    $this->http = azohoHttp($this->fake);
    $this->services = azohoServices($this->fake, $this->http);
    $this->connections = $this->services['connections'];
    $this->run = function (object $command, array $input, object ...$services): array {
        $output = new BufferedOutput();
        $args = new ArrayInput($input, $command->getDefinition());
        $command->setInput($args);
        $command->setOutput(new OutputStyle($args, $output));

        return [$command->handle(...$services), trim($output->fetch())];
    };
});

it('creates a pending connection through the kernel ConnectionManager with the client encrypted', function () {
    $connection = $this->connections->create(['key' => 'idodomu-sk', 'label' => 'iDodomu SK', 'data_centre' => 'EU', 'client_type' => 'self', 'client_id' => ' 1000.ABC ', 'client_secret' => 's3cret']);
    $row = DB::table('afina_connections')->where('id', $connection->id())->first();
    $test = $this->connections->create(['key' => 'idodomu-test', 'data_centre' => 'eu', 'environment' => 'test']);

    expect([$connection->provider(), $connection->type(), $connection->environment(), $connection->accountKey(), $connection->status(), $connection->managedBy()])
        ->toBe(['zoho', 'accounting', 'live', 'idodomu-sk', 'pending_auth', 'ui'])
        ->and($connection->config())->toEqual(['key' => 'idodomu-sk', 'label' => 'iDodomu SK', 'services' => ['books'], 'data_centre' => 'eu', 'export_enabled' => false])
        ->and(azohoConnections()->credentials($connection->id()))->toEqual(['client_type' => 'self', 'client_id' => '1000.ABC', 'client_secret' => 's3cret'])
        ->and($this->services['manager']->lastCheck($connection->id()))->toMatchArray(['status' => 'pending_auth', 'checked' => true])
        ->and($test->environment())->toBe('test')
        ->and((string) $row->credentials)->not->toContain('s3cret')
        ->and((string) $row->config)->not->toContain('s3cret');
});

it('refuses an invalid or duplicate connection', function (array $input, string $code, ?string $field) {
    $this->connections->create(['key' => 'taken', 'data_centre' => 'eu']);

    $e = azohoCatch(fn () => $this->connections->create($input + ['key' => 'fresh', 'data_centre' => 'eu']));

    expect($e->errorCode)->toBe($code)
        ->and($e->context['field'] ?? null)->toBe($field);
})->with([
    'bad key' => [['key' => 'Bad Key'], ConnectionStateException::INVALID, 'key'],
    'client type' => [['client_type' => 'managed'], ConnectionStateException::INVALID, 'client_type'],
    'data centre' => [['data_centre' => 'mars'], ConfigurationException::DATA_CENTRE, null],
    'duplicate' => [['key' => 'taken'], ConnectionStateException::DUPLICATE_KEY, null],
    'duplicate in another environment' => [['key' => 'taken', 'environment' => 'test'], ConnectionStateException::DUPLICATE_KEY, null],
    'environment' => [['environment' => 'staging'], ConnectionStateException::INVALID, 'environment'],
]);

it('mirrors config-declared connections without secrets and without overwriting UI changes', function () {
    $declared = [
        'idodomu-sk' => ['label' => 'iDodomu (SK)', 'data_centre' => 'eu', 'organization_id' => '20000000001', 'settings' => ['invoice' => ['trigger' => 'on_order']], 'client_secret' => 'never-stored'],
        'Bad Key' => ['data_centre' => 'eu'],
        'shop-eu' => ['data_centre' => 'eu'],
        'nowhere' => ['data_centre' => 'mars'],
    ];

    $first = $this->connections->syncFromConfig($declared);
    $created = $this->connections->findByKey('idodomu-sk');
    $this->connections->updateSettings($created, fn (array $s) => ['label' => 'Renamed in the UI'] + $s);
    $second = $this->connections->syncFromConfig($declared);
    $kept = $this->connections->findByKey('idodomu-sk')->config()['label'];
    $forced = $this->connections->syncFromConfig($declared, true);

    expect($first['idodomu-sk'])->toBe('created')
        ->and($first['Bad Key'])->toStartWith('skipped')
        ->and($first['shop-eu'])->toBe('skipped: the key belongs to a connection managed in the UI')
        ->and($first['nowhere'])->toStartWith('skipped')
        ->and([$created->status(), $created->managedBy(), $created->configKey(), $created->environment()])->toBe(['pending_auth', 'ui', null, 'live'])
        ->and($created->config())->toMatchArray(['label' => 'iDodomu (SK)', 'organization_id' => '20000000001', 'azoho' => ['invoice' => ['trigger' => 'on_order']], 'config_declared' => true])
        ->and(azohoConnections()->list('zoho'))->toHaveCount(2)
        ->and($created->hasCredentials())->toBeFalse()
        ->and(json_encode($created->config()))->not->toContain('never-stored')
        ->and($second['idodomu-sk'])->toBe('unchanged')
        ->and($kept)->toBe('Renamed in the UI')
        ->and($forced['idodomu-sk'])->toBe('updated')
        ->and($this->connections->findByKey('idodomu-sk')->config()['label'])->toBe('iDodomu (SK)');
});

it('runs azoho:connections:sync from the package config', function () {
    Illuminate\Container\Container::getInstance()->make('config')->set('cms.settings.aZoho.connections', ['kit-shop' => ['data_centre' => 'us']]);

    [$code, $out] = ($this->run)(new ConnectionsSyncCommand(), [], $this->connections);

    expect($code)->toBe(0)
        ->and($out)->toBe('[azoho:connections:sync] kit-shop: created')
        ->and($this->connections->findByKey('kit-shop')->config()['data_centre'])->toBe('us');
});

it('refreshes metadata from azoho:metadata by key', function () {
    $id = $this->services['oauth']->selfClient(azohoPendingConnection()->id(), 'eu', $this->fake->issueSelfClientCode(Scopes::required()))->id();
    azohoConnections()->transitionStatus($GLOBALS['azohoConnectionId'], 'disabled');
    $this->services['organizations']->select($id, FakeZohoBooks::ORGANIZATION_ID);
    $this->fake->advance(600);

    [$code, $out] = ($this->run)(new MetadataCommand(), ['connection' => 'shop-new'], $this->connections, $this->services['organizations']);
    [$missingCode, $missingOut] = ($this->run)(new MetadataCommand(), ['connection' => 'nope'], $this->connections, $this->services['organizations']);

    expect($code)->toBe(0)
        ->and($out)->toBe('[azoho:metadata] shop-new: refreshed (unavailable: tax_exemptions)')
        ->and(azohoConnections()->get($id)->config()['org_snapshot']['fetched_at'])->toBe('2026-12-07T10:10:00+00:00')
        ->and($missingCode)->toBe(1)
        ->and($missingOut)->toBe('[azoho:metadata] no matching connection.');
});

it('never moves a connected account to another data centre or organization on a forced sync', function () {
    $this->connections->syncFromConfig(['kit' => ['data_centre' => 'eu', 'organization_id' => '20000000001']]);
    $kit = $this->connections->findByKey('kit');
    azohoConnections()->replaceCredentials($kit->id(), $kit->credentialsRevision(), ['refresh_token' => 'stored']);

    $report = $this->connections->syncFromConfig(['kit' => ['label' => 'Kit', 'data_centre' => 'us', 'organization_id' => '30000000001']], true);

    expect($report['kit'])->toBe('updated (kept data_centre, organization_id: set by connecting)')
        ->and($this->connections->findByKey('kit')->config())->toMatchArray(['label' => 'Kit', 'data_centre' => 'eu', 'organization_id' => '20000000001']);
});
