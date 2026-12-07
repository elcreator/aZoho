<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Operations\DatabaseOperationRunner;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aZoho\Contacts\Countries;
use Elcreator\aZoho\Exceptions\ConflictException;
use Elcreator\aZoho\Exceptions\MappingException;
use Elcreator\aZoho\Exceptions\ValidationException;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Mappings\Mappings;
use Elcreator\aZoho\Operations\ZohoOperations;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    azohoBoot();
    $this->connection = azohoConnections()->get($GLOBALS['azohoConnectionId']);
    $this->operations = new ZohoOperations(new DatabaseOperationRunner());
    $this->absent = fn () => Recovery::absent();
});

it('builds section 21.1 keys and hashes a subject that would make them too long', function () {
    $long = ZohoOperations::key('c-1', 'item.create', 'sku-' . str_repeat('X', 300));

    expect(ZohoOperations::key('C-1', 'contact.create', 'user-15', 'EUR'))->toBe('azoho/c-1/contact.create/user-15/eur')
        ->and(ZohoOperations::key('c-1', 'item.create', 'sku-wf-ro-500'))->toBe('azoho/c-1/item.create/sku-wf-ro-500')
        ->and(ZohoOperations::key('c-1', 'item.create', 'sku-WF RO/500'))->toBe('azoho/c-1/item.create/sku-wf-ro-500-' . substr(hash('sha256', 'sku-WF RO/500'), 0, 8))
        ->and(ZohoOperations::key('c-1', 'contact.update', 'user-15', 'eur/ABCDEF'))->toBe('azoho/c-1/contact.update/user-15/eur/abcdef')
        ->and($long)->toBe('azoho/c-1/item.create/h-' . substr(hash('sha256', 'sku-' . str_repeat('X', 300)), 0, 32))
        ->and(strlen($long))->toBeLessThanOrEqual(191);
});

it('leaves a write Zoho refused pending and rethrows the refusal', function () {
    $calls = 0;
    $refuse = function () use (&$calls) {
        $calls++;

        throw new ValidationException(ValidationException::ZOHO, 'Zoho refused the data.');
    };

    $first = azohoCatch(fn () => $this->operations->write($this->connection, 'item.create', 'azoho/x/item.create/sku-a', ['sku' => 'A'], $refuse, $this->absent));
    $second = azohoCatch(fn () => $this->operations->write($this->connection, 'item.create', 'azoho/x/item.create/sku-a', ['sku' => 'A'], $refuse, $this->absent));

    expect($first)->toBeInstanceOf(ValidationException::class)
        ->and($second)->toBeInstanceOf(ValidationException::class)
        ->and($calls)->toBe(2)
        ->and(DB::table('afina_operations')->value('state'))->toBe('pending');
});

it('refuses another request under the same key', function () {
    $this->operations->write($this->connection, 'item.create', 'azoho/x/item.create/sku-b', ['sku' => 'B'], fn () => ['zoho_id' => '1'], $this->absent);
    $replay = $this->operations->write($this->connection, 'item.create', 'azoho/x/item.create/sku-b', ['sku' => 'B'], fn () => ['zoho_id' => '2'], $this->absent);

    $e = azohoCatch(fn () => $this->operations->write($this->connection, 'item.create', 'azoho/x/item.create/sku-b', ['sku' => 'B', 'name' => 'changed'], fn () => [], $this->absent));

    expect($replay)->toBe(['zoho_id' => '1'])
        ->and($e)->toBeInstanceOf(ConflictException::class)
        ->and($e->errorCode)->toBe(ConflictException::REQUEST_CHANGED);
});

it('normalizes countries: ISO first, then azoho.country, then the fallback strategy', function () {
    $mappings = new Mappings(new \Elcreator\aFina\Mappings\MappingRepository());
    azohoMapping(MappingDomains::COUNTRY, 'česko', 'CZ');
    azohoMapping(MappingDomains::COUNTRY, 'domain:cz-shop', 'CZ');
    azohoMapping(MappingDomains::COUNTRY, 'lang:pl', 'PL', $this->connection->id());
    $fail = new Countries($mappings);

    expect(Countries::isIso2('SK'))->toBeTrue()
        ->and(Countries::isIso2('XX'))->toBeFalse()
        ->and($fail->resolve(null, ' sk ', $this->connection))->toBe('SK')
        ->and($fail->resolve(null, 'Česko', $this->connection))->toBe('CZ')
        ->and($fail->resolve(null, null, $this->connection))->toBeNull()
        ->and((new Countries($mappings, 'domain'))->resolve(null, 'Bohemia', $this->connection, 'cz-shop'))->toBe('CZ')
        ->and((new Countries($mappings, 'lang'))->resolve(null, '', $this->connection, null, 'pl'))->toBe('PL')
        ->and(azohoCatch(fn () => $fail->resolve(null, 'Bohemia', $this->connection))->errorCode)->toBe(MappingException::COUNTRY);
});
