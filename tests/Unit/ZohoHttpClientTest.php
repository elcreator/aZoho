<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aZoho\Exceptions\InDoubtException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Exceptions\ValidationException;
use Elcreator\aZoho\Exceptions\ZohoAuthException;
use Elcreator\aZoho\Http\ZohoErrorMap;
use Elcreator\aZoho\Testing\FakeAccessTokens;
use Elcreator\aZoho\Testing\Fault;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Http\Client\Factory;

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-07T10:00:00Z');
    $this->http = azohoHttp($this->fake);
    $this->tokens = FakeAccessTokens::fromFake($this->http, $this->fake);
    $this->client = azohoClient($this->fake, $this->http, tokens: $this->tokens);
    $this->fake->clearJournal();
});

it('sends the token header and organization_id, and reads the answer', function () {
    $created = $this->client->post('/contacts', ['contact_name' => 'Jana Example']);
    $read = $this->client->get('/contacts/' . $created->json('contact.contact_id'), ['organization_id' => 'someone-else']);

    [$post, $get] = $this->fake->calls();

    expect($created->status)->toBe(201)
        ->and($created->requestId)->toMatch('/^[0-9a-f]{16}$/')
        ->and($read->json('contact.contact_name'))->toBe('Jana Example')
        ->and($post->host)->toBe('www.zohoapis.eu')
        ->and($post->path)->toBe('/books/v3/contacts')
        ->and($post->headers['authorization'])->toBe('Zoho-oauthtoken ' . FakeZohoBooks::fingerprint($this->tokens->accessToken()))
        ->and($post->query)->toBe(['organization_id' => FakeZohoBooks::ORGANIZATION_ID])
        ->and($get->query)->toBe(['organization_id' => FakeZohoBooks::ORGANIZATION_ID]);
});

it('sends no organization_id to /organizations, and the health check reads the own organization', function () {
    $this->client->get('/organizations');
    $health = $this->client->health();

    expect(array_map(fn ($c) => [$c->path, $c->query], $this->fake->calls()))->toBe([
        ['/books/v3/organizations', []],
        ['/books/v3/organizations/' . FakeZohoBooks::ORGANIZATION_ID, []],
    ])->and($health->json('organization.organization_id'))->toBe(FakeZohoBooks::ORGANIZATION_ID);
});

it('applies http.timeout and a separate connect timeout', function () {
    $seen = [];
    $http = new Factory();
    $http->fake(function ($request, array $options) use (&$seen) {
        $seen[] = $options;

        return null;
    });
    $this->fake->install($http);
    $client = azohoClient($this->fake, $http, azohoClientConfig([], ['http' => ['timeout' => 12, 'connect_timeout' => 4]]), $this->tokens);

    $client->get('/organizations');
    $default = azohoClient($this->fake, $http, tokens: $this->tokens);
    $default->get('/organizations');

    expect([$seen[0]['timeout'], $seen[0]['connect_timeout']])->toEqual([12, 4])
        ->and([$seen[1]['timeout'], $seen[1]['connect_timeout']])->toEqual([30, 10])
        ->and($seen[0]['allow_redirects'])->toBeFalse();
});

it('refreshes the token once on 401 and sends the request again', function () {
    $this->fake->expireAccessTokens();

    $response = $this->client->get('/contacts');

    $calls = $this->fake->calls(null, '/books/v3/**');

    expect($response->status)->toBe(200)
        ->and($this->tokens->refreshes)->toBe(1)
        ->and(array_map(fn ($c) => $c->status, $calls))->toBe([401, 200])
        ->and($calls[0]->headers['authorization'])->not->toBe($calls[1]->headers['authorization']);
});

it('raises ZohoAuthException when the refreshed token is refused too', function () {
    $tokens = new FakeAccessTokens('1000.' . str_repeat('a', 32) . '.' . str_repeat('b', 32), fn () => 'still-wrong');
    $client = azohoClient($this->fake, $this->http, tokens: $tokens);

    $e = azohoCatch(fn () => $client->get('/contacts'));

    expect($e)->toBeInstanceOf(ZohoAuthException::class)
        ->and($e->errorCode)->toBe(ZohoAuthException::TOKEN_REJECTED)
        ->and($e->context)->toMatchArray(['http_status' => 401])
        ->and($tokens->refreshes)->toBe(1)
        ->and($this->fake->calls())->toHaveCount(2);
});

it('treats a timeout after a write as in doubt and never sends the write again', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'contacts');

    $e = azohoCatch(fn () => $this->client->post('/contacts', ['contact_name' => 'Jana Example']));

    expect($e)->toBeInstanceOf(InDoubtException::class)
        ->and($e)->not->toBeInstanceOf(TransientException::class)
        ->and($e->errorCode)->toBe(InDoubtException::CODE)
        ->and($this->fake->calls('POST'))->toHaveCount(1)
        ->and($this->fake->writes())->toHaveCount(1)
        ->and($this->fake->records('contacts'))->toHaveCount(1);
});

it('treats a timeout on a read as transient', function () {
    $this->fake->inject(Fault::timeout(), 'GET', 'contacts');

    expect(azohoCatch(fn () => $this->client->get('/contacts')))
        ->toBeInstanceOf(TransientException::class)
        ->errorCode->toBe(TransientException::TIMEOUT);
});

it('tells a failure before sending from a lost answer', function (string $message, string $method, string $class, string $code) {
    $http = new Factory();
    $http->fake(fn () => Factory::failedConnection($message));
    $client = azohoClient($this->fake, $http, tokens: new FakeAccessTokens('t'));

    $e = azohoCatch(fn () => $client->send($method, '/contacts', json: $method === 'GET' ? null : ['contact_name' => 'X']));

    expect($e)->toBeInstanceOf($class)->errorCode->toBe($code)
        ->and($e->getMessage())->not->toContain('zohoapis');
})->with([
    'dns, write' => ['cURL error 6: Could not resolve host: www.zohoapis.eu', 'POST', TransientException::class, TransientException::NETWORK],
    'refused, write' => ['cURL error 7: Failed to connect to www.zohoapis.eu port 443: Connection refused', 'PUT', TransientException::class, TransientException::NETWORK],
    'connect timeout, write' => ['cURL error 28: Connection timed out after 10001 milliseconds', 'POST', TransientException::class, TransientException::NETWORK],
    'reset, write' => ['cURL error 56: Recv failure: Connection reset by peer', 'POST', InDoubtException::class, InDoubtException::CODE],
    'recv timed out, write' => ['cURL error 56: Recv failure: Connection timed out', 'POST', InDoubtException::class, InDoubtException::CODE],
    'send failed, write' => ['cURL error 55: Send failure: Connection timed out', 'PUT', InDoubtException::class, InDoubtException::CODE],
    'no number, refused' => ['Connection refused', 'POST', TransientException::class, TransientException::NETWORK],
    'no number, timeout, write' => ['Operation timed out', 'POST', InDoubtException::class, InDoubtException::CODE],
    'no number, timeout, read' => ['Operation timed out', 'GET', TransientException::class, TransientException::TIMEOUT],
    'reset, read' => ['cURL error 56: Recv failure: Connection reset by peer', 'GET', TransientException::class, TransientException::NETWORK],
    'timeout, read' => ['cURL error 28: Operation timed out after 30000 milliseconds with 0 bytes received', 'GET', TransientException::class, TransientException::TIMEOUT],
]);

it('handles an answer that is not JSON', function () {
    $this->fake->inject(Fault::invalidJson(), 'GET', 'contacts');
    $read = azohoCatch(fn () => $this->client->get('/contacts'));

    $this->fake->inject(Fault::invalidJson(), 'POST', 'contacts');
    $write = azohoCatch(fn () => $this->client->post('/contacts', ['contact_name' => 'Jana Example']));

    $this->fake->inject(Fault::invalidJson(502), 'GET', 'contacts');
    $gateway = azohoCatch(fn () => $this->client->get('/contacts'));

    $this->fake->inject(Fault::invalidJson(400), 'GET', 'contacts');
    $badRequest = azohoCatch(fn () => $this->client->get('/contacts'));

    expect($read)->toBeInstanceOf(TransientException::class)->errorCode->toBe(TransientException::INVALID_RESPONSE)
        ->and($write)->toBeInstanceOf(InDoubtException::class)
        ->and($this->fake->records('contacts'))->toHaveCount(1)
        ->and($gateway)->toBeInstanceOf(TransientException::class)->errorCode->toBe(TransientException::SERVER)
        ->and($badRequest)->toBeInstanceOf(TransientException::class)->errorCode->toBe(TransientException::UNKNOWN);
});

it('parses the Zoho error envelope; an unknown code is transient, a mapped one permanent', function () {
    $unknown = azohoCatch(fn () => $this->client->post('/contacts', ['contact_name' => '']));

    $mapped = azohoClient($this->fake, $this->http, tokens: $this->tokens, options: ['errors' => new ZohoErrorMap([4 => ZohoErrorMap::VALIDATION])]);
    $validation = azohoCatch(fn () => $mapped->post('/contacts', ['contact_name' => '']));

    expect($unknown)->toBeInstanceOf(TransientException::class)
        ->and($unknown->errorCode)->toBe(TransientException::UNKNOWN)
        ->and($unknown->retryable)->toBeTrue()
        ->and($unknown->context)->toMatchArray(['http_status' => 400, 'zoho_code' => 4])
        ->and($unknown->context['zoho_message'])->toContain('contact_name')
        ->and($validation)->toBeInstanceOf(ValidationException::class)
        ->and($validation->errorCode)->toBe(ValidationException::ZOHO)
        ->and($validation->retryable)->toBeFalse();
});

it('maps a 5xx to a transient error and keeps its Retry-After', function () {
    $this->fake->inject(Fault::serverError(503, 120), 'GET', 'contacts');

    $e = azohoCatch(fn () => $this->client->get('/contacts'));

    expect($e)->toBeInstanceOf(TransientException::class)
        ->and($e->errorCode)->toBe(TransientException::SERVER)
        ->and($e->httpStatus)->toBe(503)
        ->and($e->retryAt?->format(DATE_ATOM))->toBe('2026-12-07T10:02:00+00:00');
});

it('treats a 5xx on a write as in doubt and keeps its Retry-After', function (string $method, int $status) {
    $this->fake->inject(Fault::serverError($status, 120), $method, 'contacts');

    $e = azohoCatch(fn () => $this->client->send($method, '/contacts', json: ['contact_name' => 'Jana Example']));

    expect($e)->toBeInstanceOf(InDoubtException::class)
        ->and($e->errorCode)->toBe(InDoubtException::CODE)
        ->and($e->httpStatus)->toBe($status)
        ->and($e->retryAt?->format(DATE_ATOM))->toBe('2026-12-07T10:02:00+00:00')
        ->and($e->context)->toMatchArray(['http_status' => $status]);
})->with([
    'POST 502' => ['POST', 502],
    'PUT 500' => ['PUT', 500],
    'DELETE 504' => ['DELETE', 504],
]);

it('refuses unknown error kinds in a custom map', function () {
    expect(fn () => new ZohoErrorMap([1 => 'nonsense']))->toThrow(InvalidArgumentException::class);
});

it('logs one line per write and per failure, reads only with log.reads', function () {
    $logger = azohoLogger();
    $client = azohoClient($this->fake, $this->http, tokens: $this->tokens, options: ['logger' => $logger]);

    $client->post('/contacts', ['contact_name' => 'Jana Example']);
    $client->get('/contacts', ['email' => 'jana@example.test']);
    $this->fake->inject(Fault::serverError(500), 'GET', 'contacts');
    azohoCatch(fn () => $client->get('/contacts'));

    $verbose = azohoLogger();
    azohoClient($this->fake, $this->http, azohoClientConfig(['azoho' => ['log.reads' => true]]), $this->tokens, options: ['logger' => $verbose])->get('/contacts');

    [$write, $failure] = $logger->records;

    expect($logger->records)->toHaveCount(2)
        ->and($write['message'])->toBe('azoho.http')
        ->and($write['context'])->toMatchArray(['method' => 'POST', 'path' => '/contacts', 'status' => 201, 'organization_id' => FakeZohoBooks::ORGANIZATION_ID])
        ->and($write['context'])->toHaveKeys(['duration_ms', 'request_id', 'connection_id'])
        ->and($failure['level'])->toBe('warning')
        ->and($failure['context'])->toMatchArray(['method' => 'GET', 'status' => 500, 'error_code' => TransientException::SERVER])
        ->and($verbose->records)->toHaveCount(1)
        ->and(json_encode($logger->records))->not->toContain('example.test');
});

it('reads a PDF through the token refresh, and refuses what is none or too large', function () {
    $fake = Elcreator\aZoho\Testing\FakeZohoBooks::seeded();
    azohoBoot();
    $services = azohoServices($fake, azohoHttp($fake));
    $connection = azohoConnected($services, $fake);
    azohoInvoiceMappings($connection);
    $id = azohoInvoices($services, $shop = azohoShop([azohoSimpleOrder()]))['exporter']->export($shop->orders['813'], $connection, 'on_order')['invoice_id'];
    $client = $services['clients']->forConnection($connection);
    $fake->expireAccessTokens();
    $pdf = $client->pdf("/invoices/{$id}", 1000);

    expect($pdf)->toStartWith('%PDF-')
        ->and($fake->lastCall()->query)->toMatchArray(['accept' => 'pdf', 'organization_id' => Elcreator\aZoho\Testing\FakeZohoBooks::ORGANIZATION_ID])
        ->and($client->pdf("/invoices/{$id}", 10))->toBeNull()
        ->and(azohoCatch(fn () => $client->pdf('/organizations/' . Elcreator\aZoho\Testing\FakeZohoBooks::ORGANIZATION_ID, 1000000))->errorCode)->toBe('azoho.http.invalid_response')
        ->and(azohoCatch(fn () => $client->pdf('/invoices/1', 1000))->context['http_status'])->toBe(404);
});
