<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aZoho\Contacts\ContactIdentity;
use Elcreator\aZoho\Exceptions\InDoubtException;
use Elcreator\aZoho\Exceptions\MappingException;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Testing\Fault;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Support\Facades\DB;

const AZOHO_EUR = '9000000000101';
const AZOHO_CZK = '9000000000102';

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-07T10:00:00Z');
    $this->http = azohoHttp($this->fake);
    $this->services = azohoServices($this->fake, $this->http);
    $this->connection = azohoConnected($this->services, $this->fake);
    $this->resolvers = fn (array $package = []) => azohoResolvers($this->services, $package);
    $this->contacts = ($this->resolvers)()['contacts'];
    azohoMapping(MappingDomains::CURRENCY, 'EUR', AZOHO_EUR);
    azohoMapping(MappingDomains::CURRENCY, 'CZK', AZOHO_CZK, $this->connection->id());
    $this->zoho = fn () => $this->services['clients']->forConnection($this->connection);
    $this->ref = fn (string $type, string $id, string $role = 'currency:EUR') => (new ExternalReferenceRepository())->find(new ReferenceQuery('zoho', 'zoho.books.contact', $type, $id,
        $this->connection->id(), 'live', '', $role));
});

it('creates a person contact from the order snapshot and keeps the reference per currency', function () {
    $id = $this->contacts->resolve(azohoOrder(), $this->connection);
    $contact = $this->fake->record('contacts', $id);
    $post = $this->fake->writes('/books/v3/contacts')[0];
    $operation = DB::table('afina_operations')->first();

    expect($contact)->toMatchArray([
        'contact_name' => 'Jana Nováková (EUR)',
        'contact_type' => 'customer',
        'customer_sub_type' => 'individual',
        'currency_code' => 'EUR',
        'email' => 'jana@example.test',
        'notes' => 'EVO user #15',
        'language_code' => 'en',
    ])
        ->and($post->body['billing_address'])->toBe(['attention' => 'Jana Nováková', 'address' => 'Hlavná 1', 'city' => 'Bratislava', 'zip' => '81101', 'country' => 'SK'])
        ->and($post->body['contact_persons'])->toBe([['first_name' => 'Jana Nováková', 'email' => 'jana@example.test', 'phone' => '+421900000000', 'is_primary_contact' => true]])
        ->and($post->body)->not->toHaveKey('vat_reg_no')
        ->and(($this->ref)(ContactIdentity::WEB_USER, '15')->externalId)->toBe($id)
        ->and(($this->ref)(ContactIdentity::WEB_USER, '15')->metadata)->toMatchArray(['currency' => 'EUR'])
        ->and($operation->idempotency_key)->toBe('azoho/' . strtolower($this->connection->id()) . '/contact.create/user-15/eur')
        ->and([$operation->class, $operation->state])->toBe(['normal_write', 'succeeded']);
});

it('creates a company with its VAT id as a business contact', function () {
    $order = azohoOrder(['customer' => ['type' => 'company', 'name' => 'Peter Firma', 'company' => 'Acme s.r.o.', 'vatId' => 'SK2020202020', 'vatValidated' => true, 'email' => 'buy@acme.test']]);

    $contact = $this->fake->record('contacts', $this->contacts->resolve($order, $this->connection));

    expect($contact)->toMatchArray(['contact_name' => 'Acme s.r.o. (EUR)', 'company_name' => 'Acme s.r.o.', 'customer_sub_type' => 'business', 'vat_reg_no' => 'SK2020202020']);
});

it('keys a guest by the hash of the normalized email, never by the email', function () {
    $order = azohoOrder(['customerId' => null, 'customer' => ['type' => 'person', 'name' => 'Guest Buyer', 'email' => ' Guest@Example.TEST ']]);
    $hash = hash('sha256', 'guest@example.test');

    $id = $this->contacts->resolve($order, $this->connection);

    expect(($this->ref)(ContactIdentity::GUEST_EMAIL, $hash)->externalId)->toBe($id)
        ->and($this->fake->record('contacts', $id)['notes'])->toBe('EVO guest')
        ->and(DB::table('afina_operations')->value('idempotency_key'))->toEndWith('/contact.create/guest-' . substr($hash, 0, 32) . '/eur')
        ->and(json_encode(DB::table('afina_external_refs')->get()))->not->toContain('guest@example');
});

it('parks a guest order without an email before any request', function () {
    $e = azohoCatch(fn () => $this->contacts->resolve(azohoOrder(['customerId' => '0', 'customer' => ['type' => 'person', 'name' => 'Nobody']]), $this->connection));

    expect($e)->toBeInstanceOf(MappingException::class)
        ->and($e->errorCode)->toBe(MappingException::CONTACT_IDENTITY)
        ->and($this->fake->calls())->toBe([]);
});

it('reuses the contact for the next order of the same customer', function () {
    $first = $this->contacts->resolve(azohoOrder(), $this->connection);
    $this->fake->clearJournal();

    $second = $this->contacts->resolve(azohoOrder(['localId' => '814']), $this->connection);

    expect($second)->toBe($first)
        ->and($this->fake->calls())->toBe([])
        ->and($this->fake->records('contacts'))->toHaveCount(1);
});

it('creates a second contact for a second currency with per_currency', function () {
    $eur = $this->contacts->resolve(azohoOrder(), $this->connection);
    $czk = $this->contacts->resolve(azohoOrder(['localId' => '900', 'currency' => 'CZK']), $this->connection);

    expect($czk)->not->toBe($eur)
        ->and($this->fake->record('contacts', $czk))->toMatchArray(['contact_name' => 'Jana Nováková (CZK)', 'currency_code' => 'CZK'])
        ->and(($this->ref)(ContactIdentity::WEB_USER, '15', 'currency:CZK')->externalId)->toBe($czk);
});

it('keeps one contact without the currency qualifier when per_currency is off', function () {
    $contacts = ($this->resolvers)(['contacts' => ['per_currency' => false]])['contacts'];

    $eur = $contacts->resolve(azohoOrder(), $this->connection);
    $czk = $contacts->resolve(azohoOrder(['localId' => '900', 'currency' => 'CZK']), $this->connection);

    expect($czk)->toBe($eur)
        ->and($this->fake->record('contacts', $eur)['contact_name'])->toBe('Jana Nováková')
        ->and(($this->ref)(ContactIdentity::WEB_USER, '15', '')->externalId)->toBe($eur);
});

it('adopts the one active Zoho customer with the email and currency', function () {
    $existing = ($this->zoho)()->post('/contacts', ['contact_name' => 'Jana N.', 'currency_id' => AZOHO_EUR,
        'contact_persons' => [['email' => 'jana@example.test', 'is_primary_contact' => true]]])->json('contact.contact_id');
    ($this->zoho)()->post('/contacts', ['contact_name' => 'Jana CZK', 'currency_id' => AZOHO_CZK, 'contact_persons' => [['email' => 'jana@example.test', 'is_primary_contact' => true]]]);
    $this->fake->clearJournal();

    $id = $this->contacts->resolve(azohoOrder(), $this->connection);

    expect($id)->toBe($existing)
        ->and($this->fake->writes())->toBe([])
        ->and(($this->ref)(ContactIdentity::WEB_USER, '15')->metadata)->toBe(['currency' => 'EUR', 'adopted' => true]);
});

it('follows contacts.on_ambiguous when several customers have the email', function (string $policy) {
    $ids = [];

    foreach (['Jana One', 'Jana Two'] as $i => $name) {
        $this->fake->advance(60);
        $ids[] = ($this->zoho)()->post('/contacts', ['contact_name' => $name, 'currency_id' => AZOHO_EUR,
            'contact_persons' => [['email' => 'jana@example.test', 'is_primary_contact' => true]]])->json('contact.contact_id');
    }

    $contacts = ($this->resolvers)(['contacts' => ['on_ambiguous' => $policy]])['contacts'];
    try {
        $result = $contacts->resolve(azohoOrder(), $this->connection);
    } catch (MappingException $e) {
        $result = $e;
    }

    match ($policy) {
        'park' => expect($result)->toBeInstanceOf(MappingException::class)
            ->and($result->errorCode)->toBe(MappingException::CONTACT_AMBIGUOUS)
            ->and($result->context['candidates'])->toEqualCanonicalizing($ids),
        'oldest' => expect($result)->toBe($ids[0]),
        'create_new' => expect($result)->not->toBeIn($ids)->and($this->fake->records('contacts'))->toHaveCount(3),
    };
})->with(['park', 'oldest', 'create_new']);

it('creates the parked contact later even when the order data changed meanwhile', function () {
    foreach (['Jana One', 'Jana Two'] as $name) {
        ($this->zoho)()->post('/contacts', ['contact_name' => $name, 'currency_id' => AZOHO_EUR,
            'contact_persons' => [['email' => 'jana@example.test', 'is_primary_contact' => true]]]);
    }

    $parked = azohoCatch(fn () => $this->contacts->resolve(azohoOrder(), $this->connection));
    $moved = azohoOrder(['billing' => ['name' => 'Jana Nováková', 'line1' => 'Nová 9', 'city' => 'Košice', 'postcode' => '04001', 'country' => 'SK']]);
    $id = ($this->resolvers)(['contacts' => ['on_ambiguous' => 'create_new']])['contacts']->resolve($moved, $this->connection);

    expect($parked->errorCode)->toBe(MappingException::CONTACT_AMBIGUOUS)
        ->and($this->fake->record('contacts', $id)['billing_address']['city'])->toBe('Košice')
        ->and(DB::table('afina_operations')->pluck('state')->all())->toBe(['succeeded']);
});

it('needs an azoho.currency mapping and sends nothing without it', function () {
    $e = azohoCatch(fn () => $this->contacts->resolve(azohoOrder(['currency' => 'USD']), $this->connection));

    expect($e->errorCode)->toBe(MappingException::CURRENCY)
        ->and($this->fake->writes())->toBe([]);
});

it('turns a free-text country into ISO through azoho.country, else parks', function () {
    azohoMapping(MappingDomains::COUNTRY, 'slovensko', 'SK');
    $text = fn (string $country, string $id) => azohoOrder(['localId' => $id, 'customerId' => $id,
        'billing' => ['name' => 'Ján', 'line1' => 'Ulica 2', 'city' => 'Košice', 'countryText' => $country]]);

    $id = $this->contacts->resolve($text(' Slovensko ', '20'), $this->connection);
    $e = azohoCatch(fn () => $this->contacts->resolve($text('Absurdistan', '21'), $this->connection));

    expect($this->fake->record('contacts', $id)['billing_address']['country'])->toBe('SK')
        ->and($e->errorCode)->toBe(MappingException::COUNTRY)
        ->and($e->context['country'])->toBe('absurdistan');
});

it('pushes a changed billing address before the next invoice, only for contacts it created', function () {
    $id = $this->contacts->resolve(azohoOrder(), $this->connection);
    $moved = azohoOrder(['localId' => '814', 'billing' => ['name' => 'Jana Nováková', 'line1' => 'Nová 5', 'city' => 'Trnava', 'country' => 'SK']]);
    $this->fake->clearJournal();

    $this->contacts->resolve($moved, $this->connection);
    $puts = $this->fake->writes('/books/v3/contacts/' . $id);
    $this->fake->clearJournal();
    $this->contacts->resolve($moved, $this->connection);

    expect($puts)->toHaveCount(1)
        ->and($puts[0]->body)->toBe(['billing_address' => ['attention' => 'Jana Nováková', 'address' => 'Nová 5', 'city' => 'Trnava', 'country' => 'SK']])
        ->and($this->fake->writes())->toBe([]);
});

it('pushes every address change, also back to an address it pushed before', function () {
    $id = $this->contacts->resolve(azohoOrder(), $this->connection);
    $home = azohoOrder(['billing' => ['name' => 'Jana Nováková', 'line1' => 'Hlavná 1', 'city' => 'Bratislava', 'postcode' => '81101', 'country' => 'SK']]);
    $work = azohoOrder(['billing' => ['name' => 'Jana Nováková', 'line1' => 'Nová 5', 'city' => 'Trnava', 'country' => 'SK']]);

    foreach ([$work, $home, $work] as $order) {
        $this->contacts->resolve($order, $this->connection);
    }

    expect($this->fake->writes('/books/v3/contacts/' . $id))->toHaveCount(3)
        ->and($this->fake->record('contacts', $id)['billing_address']['city'])->toBe('Trnava');
});

it('tells two customers of the same name apart', function () {
    ($this->zoho)()->post('/contacts', ['contact_name' => 'Jana Nováková (EUR)', 'currency_id' => AZOHO_EUR,
        'contact_persons' => [['email' => 'other@example.test', 'is_primary_contact' => true]]]);
    $this->fake->clearJournal();

    $id = $this->contacts->resolve(azohoOrder(), $this->connection);

    expect($this->fake->record('contacts', $id)['contact_name'])->toBe('Jana Nováková (EVO #15) (EUR)');
});

it('looks a contact up after a lost answer instead of creating it twice', function (bool $dedupe) {
    $contacts = ($this->resolvers)(['contacts' => ['dedupe_by_email' => $dedupe]])['contacts'];
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'contacts');

    $e = azohoCatch(fn () => $contacts->resolve(azohoOrder(), $this->connection));
    $id = $contacts->resolve(azohoOrder(), $this->connection);

    expect($e)->toBeInstanceOf(InDoubtException::class)
        ->and(array_column($this->fake->records('contacts'), 'contact_id'))->toBe([$id])
        ->and($this->fake->writes('/books/v3/contacts'))->toHaveCount(1)
        // The kernel recovery finds aZoho's own contact by name before the email check could adopt it.
        ->and(DB::table('afina_operations')->value('state'))->toBe('succeeded')
        ->and(($this->ref)(ContactIdentity::WEB_USER, '15')->metadata)->toHaveKey('address_hash');
})->with(['recovered by name' => false, 'adopted by email' => true]);
