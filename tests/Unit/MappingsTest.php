<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Mappings\MappingChange;
use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aZoho\Console\ConnectionsSyncCommand;
use Elcreator\aZoho\Console\MappingsExportCommand;
use Elcreator\aZoho\Console\MappingsImportCommand;
use Elcreator\aZoho\Exceptions\ValidationException;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Mappings\Mappings;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Console\OutputStyle;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(function () {
    azohoBoot();
    // Laravel's DatabaseServiceProvider (booted by EVO) gives the connection one; the importer's transaction needs it.
    DB::connection()->setTransactionManager(new Illuminate\Database\DatabaseTransactionsManager());
    $this->fake = FakeZohoBooks::seeded();
    $this->services = azohoServices($this->fake, azohoHttp($this->fake));
    $this->resolvers = azohoResolvers($this->services);
    $this->mappings = $this->resolvers['mappings'];
    $this->sk = azohoConnections()->replaceCredentials($GLOBALS['azohoConnectionId'], 0, ['client_secret' => 'sk-secret-value', 'refresh_token' => '1000.refresh-secret']);
    $this->cz = azohoConnection('shop-cz');
    $this->run = function (object $command, array $input, object ...$services): array {
        $output = new BufferedOutput();
        $args = new ArrayInput($input, $command->getDefinition());
        $command->setInput($args);
        $command->setOutput(new OutputStyle($args, $output));

        return [$command->handle(...$services), str_replace("\r\n", "\n", trim($output->fetch()))];
    };
    $this->file = fn (array $mappings, ?string $connection = 'shop-eu') => ['version' => 1, 'connection' => $connection, 'mappings' => $mappings];
});

it('resolves exact, then wildcard, then the default scope, never another environment', function () {
    azohoMapping(MappingDomains::LANGUAGE, 'de', 'de', $this->sk->id());
    azohoMapping(MappingDomains::LANGUAGE, '*', 'en_gb', $this->sk->id());
    azohoMapping(MappingDomains::LANGUAGE, 'fr', 'fr');
    azohoMapping(MappingDomains::CURRENCY, 'EUR', '9000000000101');
    azohoMapping(MappingDomains::CURRENCY, 'USD', 'test-usd', '', 'test');
    azohoMapping(MappingDomains::CURRENCY, '*', 'wild');

    expect($this->mappings->resolve(MappingDomains::LANGUAGE, 'de', $this->sk))->toBe('de')
        ->and($this->mappings->resolve(MappingDomains::LANGUAGE, 'fr', $this->sk))->toBe('en_gb')
        ->and($this->mappings->resolve(MappingDomains::LANGUAGE, 'fr', $this->cz))->toBe('fr')
        ->and($this->mappings->resolve(MappingDomains::CURRENCY, 'EUR', $this->cz))->toBe('9000000000101')
        ->and($this->mappings->resolve(MappingDomains::CURRENCY, 'USD', $this->cz))->toBe('wild')
        ->and($this->mappings->exact(MappingDomains::CURRENCY, 'USD', $this->cz->id(), 'live'))->toBeNull()
        ->and($this->mappings->exact(MappingDomains::CURRENCY, 'USD', '', 'test'))->toBe('test-usd');
});

it('skips a deleted mapping', function () {
    azohoMapping(MappingDomains::ROUTE, 'default', 'shop-eu');
    $row = (new MappingRepository())->getExact(new MappingQuery(MappingDomains::ROUTE, 'default', '', 'live'));
    (new MappingRepository())->delete('', 'live', MappingDomains::ROUTE, 'default', $row->revision, '1', 'gone');

    expect($this->mappings->exact(MappingDomains::ROUTE, 'default', '', 'live'))->toBeNull()
        ->and($this->mappings->anyIn(MappingDomains::ROUTE, '', 'live'))->toBeFalse();
});

it('checks keys and targets of each domain', function (string $domain, string $key, mixed $target, ?string $error, ?string $warning) {
    $snapshot = ['currencies' => [['currency_id' => '9000000000101']], 'taxes' => [['tax_id' => 't-23']], 'accounts' => [], 'unavailable' => ['templates' => 'x']];

    $check = MappingDomains::check($domain, $key, $target, $snapshot, ['shop-eu']);

    expect($check['error'] === null ? null : 'error')->toBe($error)
        ->and($check['warning'] === null ? null : 'warning')->toBe($warning);
})->with([
    'currency' => [MappingDomains::CURRENCY, 'EUR', '9000000000101', null, null],
    'unknown currency id' => [MappingDomains::CURRENCY, 'EUR', '42', null, 'warning'],
    'currency key' => [MappingDomains::CURRENCY, 'euro', '9000000000101', 'error', null],
    'unknown domain' => ['dolibarr.product', 'x', 'y', 'error', null],
    'route' => [MappingDomains::ROUTE, 'currency:CZK', 'shop-eu', null, null],
    'route to nowhere' => [MappingDomains::ROUTE, 'default', 'shop-xx', null, 'warning'],
    'route key' => [MappingDomains::ROUTE, 'weekday:monday', 'shop-eu', 'error', null],
    'tax object' => [MappingDomains::TAX, 'SK|standard|b2c|product', ['tax_id' => 't-23'], null, null],
    'tax key line kind' => [MappingDomains::TAX, 'SK|standard|b2c|goods', ['tax_id' => 't-23'], 'error', null],
    'tax key customer kind' => [MappingDomains::TAX, 'SK|*|b2b|*', ['tax_id' => 't-23'], 'error', null],
    'tax document key' => [MappingDomains::TAX, '*|*|b2b_eu|document', ['document' => ['vat_treatment' => 'eu_vat_registered']], null, null],
    'tax rate key' => [MappingDomains::TAX_RATE, 'SK|23.00', ['tax_id' => 't-23'], null, null],
    'tax key no lookup reaches' => [MappingDomains::TAX, 'SK|*|*|shipping', ['tax_id' => 't-23'], null, 'warning'],
    'tax document key with a class' => [MappingDomains::TAX, 'SK|standard|b2c|document', ['tax_id' => 't-23'], null, 'warning'],
    'tax catch-all key' => [MappingDomains::TAX, '*|*|*|*', ['tax_id' => 't-23'], null, null],
    'tax rate key without decimals' => [MappingDomains::TAX_RATE, 'SK|23', ['tax_id' => 't-23'], 'error', null],
    'tax unknown id' => [MappingDomains::TAX, 'SK|*|b2c|*', ['tax_id' => 't-99'], null, 'warning'],
    'tax not an object' => [MappingDomains::TAX, 'SK|*|b2c|*', 't-23', 'error', null],
    'trigger' => [MappingDomains::TRIGGER, 'default', 'on_payment', null, null],
    'trigger value' => [MappingDomains::TRIGGER, 'default', 'whenever', 'error', null],
    'country' => [MappingDomains::COUNTRY, 'slovensko', 'SK', null, null],
    'country value' => [MappingDomains::COUNTRY, 'slovensko', 'XX', 'error', null],
    'account purpose' => [MappingDomains::ACCOUNT, 'coffee', '1', 'error', null],
    'template without snapshot' => [MappingDomains::TEMPLATE, 'sk', '123', null, null],
    'item key' => [MappingDomains::ITEM, 'WF-RO-500', '1', 'error', null],
    'empty target' => [MappingDomains::DEPOSIT_ACCOUNT, 'card', ' ', 'error', null],
]);

it('exports one scope as the section 12.1 file, without other packages or secrets', function () {
    azohoMapping(MappingDomains::CURRENCY, 'EUR', '9000000000101', $this->sk->id());
    azohoMapping(MappingDomains::TAX, 'SK|*|b2c|*', ['tax_id' => 't-23', 'prices_include_tax' => true], $this->sk->id());
    azohoMapping(MappingDomains::PAYMENT_MODE, 'card', 'creditcard', $this->sk->id());
    azohoMapping('dolibarr.product', 'x', 'y', $this->sk->id());
    azohoMapping(MappingDomains::ROUTE, 'default', 'shop-eu');
    azohoMapping(MappingDomains::CURRENCY, 'EUR', 'other', $this->cz->id());

    $export = $this->resolvers['exporter']->export($this->sk);
    $global = $this->resolvers['exporter']->export(null);
    $json = $this->resolvers['exporter']->toJson($export);

    expect($export)->toBe(['version' => 1, 'connection' => 'shop-eu', 'mappings' => [
        'azoho.currency' => ['EUR' => '9000000000101'],
        'azoho.tax' => ['SK|*|b2c|*' => ['tax_id' => 't-23', 'prices_include_tax' => true]],
        'payment_mode' => ['card' => 'creditcard'],
    ]])
        ->and($global)->toBe(['version' => 1, 'connection' => null, 'mappings' => ['azoho.route' => ['default' => 'shop-eu']]])
        ->and($json)->not->toContain('sk-secret-value')->not->toContain('refresh-secret')->not->toContain('client_secret')
        ->and($this->resolvers['exporter']->toJson($this->resolvers['exporter']->export($this->cz, 'test')))->toContain('"azoho.currency"');
});

it('imports idempotently, and a dry run writes nothing', function () {
    $file = ($this->file)([
        'azoho.currency' => ['EUR' => '9000000000101', 'CZK' => '9000000000102'],
        'azoho.trigger' => ['default' => 'on_payment'],
    ]);

    $dry = $this->resolvers['importer']->import($file, null, 'live', true);
    $rowsAfterDry = DB::table('afina_mappings')->count();
    $real = $this->resolvers['importer']->import($file);
    $again = $this->resolvers['importer']->import($file);

    expect($dry)->toMatchArray(['connection' => 'shop-eu', 'applied' => false, 'dry_run' => true, 'created' => 3, 'updated' => 0, 'errors' => []])
        ->and($rowsAfterDry)->toBe(0)
        ->and($real)->toMatchArray(['applied' => true, 'created' => 3])
        ->and($again)->toMatchArray(['applied' => true, 'created' => 0, 'updated' => 0, 'unchanged' => 3])
        ->and($this->mappings->resolve(MappingDomains::CURRENCY, 'CZK', $this->sk))->toBe('9000000000102')
        ->and($this->mappings->resolve(MappingDomains::CURRENCY, 'CZK', $this->cz))->toBeNull();
});

it('writes nothing when one row is wrong, and treats warnings as errors with strict', function () {
    $this->services['connections']->updateSettings($this->sk, fn (array $s) => ['org_snapshot' => ['currencies' => [['currency_id' => '9000000000101']]]] + $s);
    $bad = ($this->file)(['azoho.currency' => ['EUR' => '9000000000101'], 'azoho.trigger' => ['default' => 'sometimes']]);
    $unknown = ($this->file)(['azoho.currency' => ['EUR' => '9000000000101', 'CZK' => '42']]);

    $refused = $this->resolvers['importer']->import($bad);
    $lenient = $this->resolvers['importer']->import($unknown, null, 'live', true);
    $strict = $this->resolvers['importer']->import($unknown, null, 'live', false, true);

    expect($refused['applied'])->toBeFalse()
        ->and($refused['errors'])->toBe(['azoho.trigger default: the target is one of on_order, on_payment, on_shipment, on_completion, manual'])
        ->and($lenient['errors'])->toBe([])
        ->and($lenient['warnings'])->toBe(['azoho.currency CZK: the organization snapshot lists no currency_id 42'])
        ->and($strict['errors'])->toHaveCount(1)
        ->and(DB::table('afina_mappings')->count())->toBe(0);
});

it('updates changed rows, skips rows another manager owns and lets a chosen target override the file', function () {
    (new MappingRepository())->put(new MappingChange(MappingDomains::CURRENCY, 'EUR', 'old', $this->sk->id(), 'live'));
    (new MappingRepository())->put(new MappingChange(MappingDomains::CURRENCY, 'CZK', 'config-held', $this->sk->id(), 'live', '', null, 'config'));

    $report = $this->resolvers['importer']->import(($this->file)(['azoho.currency' => ['EUR' => 'new', 'CZK' => 'mine']]));
    $copied = $this->resolvers['importer']->import(($this->file)(['azoho.currency' => ['PLN' => 'zl']], 'shop-cz'), $this->sk);
    $version = azohoCatch(fn () => $this->resolvers['importer']->import(['version' => 2, 'connection' => null, 'mappings' => []]));

    expect($report)->toMatchArray(['updated' => 1, 'skipped' => ['azoho.currency CZK: managed by config']])
        ->and($this->mappings->resolve(MappingDomains::CURRENCY, 'EUR', $this->sk))->toBe('new')
        ->and($this->mappings->resolve(MappingDomains::CURRENCY, 'CZK', $this->sk))->toBe('config-held')
        ->and($copied)->toMatchArray(['connection' => 'shop-eu', 'file_connection' => 'shop-cz', 'created' => 1])
        ->and($report['file_connection'])->toBeNull()
        ->and($this->mappings->resolve(MappingDomains::CURRENCY, 'PLN', $this->sk))->toBe('zl')
        ->and($this->mappings->resolve(MappingDomains::CURRENCY, 'PLN', $this->cz))->toBeNull()
        ->and($version->errorCode)->toBe(ValidationException::MAPPINGS_FILE);
});

it('round-trips a file through the console commands', function () {
    azohoMapping(MappingDomains::CURRENCY, 'EUR', '9000000000101', $this->sk->id());
    $path = AZOHO_TEST_ROOT . '/mappings.json';

    [$exportCode] = ($this->run)(new MappingsExportCommand(), ['connection' => 'shop-eu', '--output' => $path], $this->services['connections'], $this->resolvers['exporter']);
    $exported = json_decode((string) file_get_contents($path), true);
    [$dryCode, $dryOut] = ($this->run)(new MappingsImportCommand(), ['file' => $path, '--connection' => 'shop-cz', '--dry-run' => true], $this->services['connections'], $this->resolvers['importer']);
    [$code, $out] = ($this->run)(new MappingsImportCommand(), ['file' => $path, '--connection' => 'shop-cz'], $this->services['connections'], $this->resolvers['importer']);

    $override = '[azoho:mappings:import] the file is for shop-eu; importing into shop-cz as asked.';

    expect([$exportCode, $dryCode, $code])->toBe([0, 0, 0])
        ->and($exported['connection'])->toBe('shop-eu')
        ->and($dryOut)->toBe($override . "
[azoho:mappings:import] shop-cz (live): dry run, 1 new, 0 changed, 0 unchanged.")
        ->and($out)->toBe($override . "
[azoho:mappings:import] shop-cz (live): imported, 1 new, 0 changed, 0 unchanged.")
        ->and($this->mappings->resolve(MappingDomains::CURRENCY, 'EUR', $this->cz))->toBe('9000000000101');
});

it('refuses to export a scope larger than one kernel list', function () {
    $now = now();
    $rows = [];

    for ($i = 0; $i <= Mappings::LIST_LIMIT; $i++) {
        $rows[] = ['id' => sprintf('00000000-0000-4000-8000-%012d', $i), 'domain' => MappingDomains::ITEM, 'source_key' => 'sku:' . $i, 'target_value' => '"1"',
            'connection_id' => $this->sk->id(), 'environment' => 'live', 'created_at' => $now, 'updated_at' => $now];
    }

    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('afina_mappings')->insert($chunk);
    }

    $e = azohoCatch(fn () => $this->resolvers['exporter']->export($this->sk));

    expect($e)->toBeInstanceOf(ValidationException::class)
        ->and($e->errorCode)->toBe(ValidationException::TOO_MANY_MAPPINGS);
});

it('imports a declared mappings file on azoho:connections:sync once per content', function () {
    $path = AZOHO_TEST_ROOT . '/kit.mappings.json';
    file_put_contents($path, json_encode(['version' => 1, 'connection' => 'template', 'mappings' => ['azoho.currency' => ['EUR' => '9000000000101']]]));
    Container::getInstance()->make('config')->set('cms.settings.aZoho.connections', ['kit' => ['data_centre' => 'eu', 'mappings_file' => $path]]);

    [$code, $out] = ($this->run)(new ConnectionsSyncCommand(), [], $this->services['connections'], $this->resolvers['importer']);
    [, $again] = ($this->run)(new ConnectionsSyncCommand(), [], $this->services['connections'], $this->resolvers['importer']);
    $kit = $this->services['connections']->findByKey('kit');

    expect($code)->toBe(0)
        ->and($out)->toBe("[azoho:connections:sync] kit: created\n[azoho:connections:sync] kit: mappings file imported (1 new, 0 changed, 0 unchanged, written for template)")
        ->and($again)->toBe("[azoho:connections:sync] kit: unchanged\n[azoho:connections:sync] kit: mappings file unchanged")
        ->and($this->mappings->resolve(MappingDomains::CURRENCY, 'EUR', $kit))->toBe('9000000000101')
        ->and($kit->config()['mappings_file_sha256'])->toBe(hash_file('sha256', $path));
});

it('leaves a new or other gift card treatment to a person in azoho:mappings:import', function () {
    $domain = MappingDomains::VOUCHER_TREATMENT;
    azohoMapping($domain, 'pay-same', 'promotional', $this->sk->id());
    azohoMapping($domain, 'pay-other', 'multi_purpose', $this->sk->id());
    $path = AZOHO_TEST_ROOT . '/treatments.json';
    file_put_contents($path, json_encode(($this->file)([
        $domain => ['pay-same' => 'promotional', 'pay-other' => 'single_purpose', 'pay-new' => 'customer_credit'],
        'azoho.currency' => ['EUR' => '9000000000101'],
    ])));
    $run = fn (array $options) => ($this->run)(new MappingsImportCommand(), ['file' => $path] + $options, $this->services['connections'], $this->resolvers['importer']);

    [$dryCode, $dry] = $run(['--dry-run' => true]);
    [$code, $out] = $run([]);

    $skipped = "[azoho:mappings:import] skipped: {$domain} pay-other: not imported, a person decides this in aFina's Reviews\n"
        . "[azoho:mappings:import] skipped: {$domain} pay-new: not imported, a person decides this in aFina's Reviews\n"
        . '[azoho:mappings:import] shop-eu (live): ';

    expect([$dryCode, $code])->toBe([0, 0])
        ->and($dry)->toBe($skipped . 'dry run, 1 new, 0 changed, 1 unchanged.')
        ->and($out)->toBe($skipped . 'imported, 1 new, 0 changed, 1 unchanged.')
        ->and($this->mappings->resolve($domain, 'pay-other', $this->sk))->toBe('multi_purpose')
        ->and($this->mappings->resolve($domain, 'pay-new', $this->sk))->toBeNull()
        ->and($this->mappings->resolve(MappingDomains::CURRENCY, 'EUR', $this->sk))->toBe('9000000000101');
});

it('leaves a gift card treatment of a declared mappings file to a person on azoho:connections:sync', function () {
    $path = AZOHO_TEST_ROOT . '/kit.treatments.json';
    file_put_contents($path, json_encode(['version' => 1, 'connection' => null, 'mappings' => [
        MappingDomains::VOUCHER_TREATMENT => ['pay-new' => 'promotional'], 'azoho.currency' => ['EUR' => '9000000000101']]]));
    Container::getInstance()->make('config')->set('cms.settings.aZoho.connections', ['kit' => ['data_centre' => 'eu', 'mappings_file' => $path]]);

    [$code, $out] = ($this->run)(new ConnectionsSyncCommand(), [], $this->services['connections'], $this->resolvers['importer']);
    $kit = $this->services['connections']->findByKey('kit');

    expect($code)->toBe(0)
        ->and($out)->toBe("[azoho:connections:sync] kit: created\n[azoho:connections:sync] kit: mappings file imported (1 new, 0 changed, 0 unchanged)\n"
            . "[azoho:connections:sync] kit: skipped: azoho.voucher_treatment pay-new: not imported, a person decides this in aFina's Reviews")
        ->and($this->mappings->resolve(MappingDomains::VOUCHER_TREATMENT, 'pay-new', $kit))->toBeNull()
        ->and($this->mappings->resolve(MappingDomains::CURRENCY, 'EUR', $kit))->toBe('9000000000101');
});
