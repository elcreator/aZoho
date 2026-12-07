<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aZoho\Testing\Fault;
use Elcreator\aZoho\Testing\FakeErrors;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Http\Client\ConnectionException;

beforeEach(function () {
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-07T10:00:00.250Z');
    $this->http = azohoHttp($this->fake);
    $this->token = azohoTokens($this->http, $this->fake)['access_token'];
    $this->fake->clearJournal();
    $this->api = fn () => azohoBooks($this->http, $this->token);
    $this->org = '?organization_id=' . FakeZohoBooks::ORGANIZATION_ID;
});

it('journals method, host, path, query, body, headers, status and fake-clock time', function () {
    ($this->api)()->post('/contacts' . $this->org, ['contact_name' => 'Jana Example']);
    $this->fake->advance(5);
    ($this->api)()->get('/contacts', azohoOrg() + ['email' => 'jana@example.test']);

    [$post, $get] = $this->fake->calls();

    expect($post)->toMatchObject([
        'method' => 'POST', 'host' => 'www.zohoapis.eu', 'path' => '/books/v3/contacts',
        'query' => ['organization_id' => FakeZohoBooks::ORGANIZATION_ID], 'body' => ['contact_name' => 'Jana Example'],
        'status' => 201, 'fault' => null, 'dataCentre' => 'eu',
    ])
        ->and($post->headers['authorization'])->toBe('Zoho-oauthtoken ' . FakeZohoBooks::fingerprint($this->token))
        ->and($post->at)->toBe('2026-12-07T10:00:00.250+00:00')
        ->and($get->at()->getTimestamp() - $post->at()->getTimestamp())->toBe(5)
        ->and($get->query)->toBe(['organization_id' => FakeZohoBooks::ORGANIZATION_ID, 'email' => 'jana@example.test'])
        ->and($get->isWrite())->toBeFalse();
});

it('filters the journal by method and path glob and lists applied writes', function () {
    $id = ($this->api)()->post('/contacts' . $this->org, ['contact_name' => 'Jana Example'])->json('contact.contact_id');
    ($this->api)()->post('/contacts' . $this->org, ['contact_name' => '']);
    ($this->api)()->get("/contacts/{$id}", azohoOrg());
    ($this->api)()->put("/contacts/{$id}" . $this->org, ['notes' => 'VIP']);

    expect($this->fake->calls('GET'))->toHaveCount(1)
        ->and($this->fake->calls(null, 'contacts/*'))->toHaveCount(2)
        ->and($this->fake->calls('POST', '/books/v3/contacts'))->toHaveCount(2)
        ->and(array_map(fn ($c) => $c->method, $this->fake->writes()))->toBe(['POST', 'PUT'])
        ->and($this->fake->clearJournal()->calls())->toBe([]);
});

it('journals OAuth calls on the accounts host', function () {
    azohoTokens($this->http, $this->fake);

    $call = $this->fake->lastCall();

    expect($call->host)->toBe('accounts.zoho.eu')
        ->and($call->path)->toBe('/oauth/v2/token')
        ->and($call->body)->toMatchArray(['grant_type' => 'authorization_code'])
        ->and($this->fake->writes())->toBe([]);
});

it('injects a 429 with Retry-After and the Zoho limit code: :dataset', function (int $code) {
    $this->fake->inject(Fault::rateLimited(37, $code), 'GET', 'contacts');

    $limited = ($this->api)()->get('/contacts', azohoOrg());
    $next = ($this->api)()->get('/contacts', azohoOrg());

    expect($limited->status())->toBe(429)
        ->and($limited->header('Retry-After'))->toBe('37')
        ->and($limited->json('code'))->toBe($code)
        ->and($limited->json('message'))->toBe(FakeErrors::RATE_MESSAGES[$code])
        ->and($next->status())->toBe(200)
        ->and($this->fake->calls()[0]->fault)->toBe(Fault::RATE_LIMITED);
})->with([FakeErrors::RATE_PER_MINUTE, FakeErrors::RATE_PER_DAY, FakeErrors::RATE_CONCURRENCY]);

it('can answer a 429 without Retry-After', function () {
    $this->fake->inject(Fault::rateLimited(null));

    expect(($this->api)()->get('/contacts', azohoOrg())->header('Retry-After'))->toBe('');
});

it('injects 5xx answers for a number of matching requests without applying them', function () {
    $this->fake->inject(Fault::serverError(503), 'POST', 'contacts', times: 2);

    $first = ($this->api)()->post('/contacts' . $this->org, ['contact_name' => 'A']);
    $second = ($this->api)()->post('/contacts' . $this->org, ['contact_name' => 'A']);
    $third = ($this->api)()->post('/contacts' . $this->org, ['contact_name' => 'A']);

    expect([$first->status(), $second->status(), $third->status()])->toBe([503, 503, 201])
        ->and($this->fake->records('contacts'))->toHaveCount(1)
        ->and($this->fake->writes())->toHaveCount(1);
});

it('matches faults by method and path only', function () {
    $this->fake->inject(Fault::serverError(), 'POST', 'invoices/*/status/sent');

    expect(($this->api)()->post('/contacts' . $this->org, ['contact_name' => 'A'])->status())->toBe(201)
        ->and(($this->api)()->get('/invoices', azohoOrg())->status())->toBe(200)
        ->and(($this->api)()->post('/invoices/1/status/sent' . $this->org)->status())->toBe(500);
});

it('times out before Zoho sees the request: a connection error and nothing applied', function () {
    $this->fake->inject(Fault::timeout(), 'POST', 'contacts');

    expect(fn () => ($this->api)()->post('/contacts' . $this->org, ['contact_name' => 'Jana Example']))->toThrow(ConnectionException::class)
        ->and($this->fake->records('contacts'))->toBe([])
        ->and($this->fake->lastCall())->toMatchObject(['fault' => Fault::TIMEOUT, 'status' => 0])
        ->and($this->fake->writes())->toBe([]);
});

it('times out after the write: the client sees a connection error, Zoho kept the invoice', function () {
    $contact = ($this->api)()->post('/contacts' . $this->org, ['contact_name' => 'Jana Example'])->json('contact.contact_id');
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', 'invoices');

    $sent = fn () => ($this->api)()->post('/invoices' . $this->org, [
        'customer_id' => $contact, 'reference_number' => 'ORD-77', 'line_items' => [['name' => 'Kettle', 'rate' => 10]],
    ]);

    expect($sent)->toThrow(ConnectionException::class);

    // The in-doubt write is findable by its reference, as the recovery lookup will do.
    $found = ($this->api)()->get('/invoices', azohoOrg() + ['reference_number' => 'ORD-77'])->json('invoices');
    $write = $this->fake->writes('invoices')[0];

    expect($found)->toHaveCount(1)
        ->and($write->fault)->toBe(Fault::TIMEOUT_AFTER_WRITE)
        ->and($write->status)->toBe(201)
        ->and($write->applied())->toBeTrue();
});

it('round-trips faults and refuses nonsense', function () {
    foreach ([Fault::rateLimited(10, 45), Fault::rateLimited(null), Fault::serverError(502), Fault::timeout(2.5), Fault::timeoutAfterWrite(0.5)] as $fault) {
        expect(Fault::fromArray($fault->toArray()))->toEqual($fault);
    }

    expect(fn () => Fault::serverError(404))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Fault::fromArray(['kind' => 'gremlins']))->toThrow(InvalidArgumentException::class);
});

it('round-trips its whole state, so a second instance continues where the first stopped', function () {
    $contact = ($this->api)()->post('/contacts' . $this->org, ['contact_name' => 'Jana Example'])->json('contact.contact_id');
    $this->fake->inject(Fault::serverError(), 'GET');

    $copy = FakeZohoBooks::fromArray(json_decode(json_encode($this->fake->toArray()), true));
    $http = azohoHttp($copy);

    expect(azohoBooks($http, $this->token)->get("/contacts/{$contact}", azohoOrg())->status())->toBe(500)
        ->and(azohoBooks($http, $this->token)->get("/contacts/{$contact}", azohoOrg())->json('contact.contact_name'))->toBe('Jana Example')
        ->and($copy->calls())->toHaveCount(3)
        ->and($copy->now()->format('H:i:s'))->toBe('10:00:00');
});

it('advances an unfrozen clock by an offset', function () {
    $fake = FakeZohoBooks::seeded();
    $before = $fake->now()->getTimestamp();

    $fake->advance(3600);

    expect($fake->now()->getTimestamp() - $before)->toBeGreaterThanOrEqual(3600)->toBeLessThan(3610);
});

it('matches path globs with one-segment and any-depth wildcards', function (string $pattern, string $path, bool $matches) {
    expect(FakeZohoBooks::pathMatches($pattern, $path))->toBe($matches);
})->with([
    ['**', '/oauth/v2/token', true],
    ['invoices', '/books/v3/invoices', true],
    ['invoices', '/books/v3/invoices/1', false],
    ['invoices/*', '/books/v3/invoices/1', true],
    ['invoices/*', '/books/v3/invoices/1/status/sent', false],
    ['invoices/**', '/books/v3/invoices/1/status/sent', true],
    ['/oauth/v2/token', '/oauth/v2/token', true],
    ['/oauth/v2/*', '/oauth/v2/token/revoke', false],
]);

it('answers a body that is not JSON, applying the write only with a 2xx status', function () {
    $this->fake->inject(Fault::invalidJson(), 'POST', 'contacts');
    $this->fake->inject(Fault::invalidJson(502), 'POST', 'contacts');

    $applied = ($this->api)()->post('/contacts' . $this->org, ['contact_name' => 'Applied']);
    $refused = ($this->api)()->post('/contacts' . $this->org, ['contact_name' => 'Refused']);

    expect([$applied->status(), $refused->status()])->toBe([201, 502])
        ->and(json_decode($applied->body(), true))->toBeNull()
        ->and(array_column($this->fake->records('contacts'), 'contact_name'))->toBe(['Applied'])
        ->and(array_map(fn ($c) => $c->applied(), $this->fake->calls()))->toBe([true, false])
        ->and($this->fake->writes())->toHaveCount(1);
});

it('sends Retry-After with an injected server error and round-trips the new faults', function () {
    $this->fake->inject(Fault::serverError(503, 45), 'GET', 'contacts');

    $response = ($this->api)()->get('/contacts', azohoOrg());

    expect($response->status())->toBe(503)
        ->and($response->header('Retry-After'))->toBe('45')
        ->and(Fault::fromArray(Fault::serverError(503, 45)->toArray()))->toEqual(Fault::serverError(503, 45))
        ->and(Fault::fromArray(Fault::invalidJson(400)->toArray()))->toEqual(Fault::invalidJson(400))
        ->and(fn () => Fault::invalidJson(99))->toThrow(InvalidArgumentException::class);
});

it('keeps tokens and OAuth secrets out of the journal', function () {
    ($this->api)()->get('/contacts', azohoOrg());
    $tokens = azohoTokens($this->http, $this->fake);

    $journal = json_encode(array_map(fn ($c) => $c->toArray(), $this->fake->calls()));

    expect($journal)->not->toContain($this->token)
        ->and($journal)->not->toContain($tokens['refresh_token'])
        ->and($journal)->not->toContain(FakeZohoBooks::CLIENT_SECRET)
        ->and($journal)->toContain(FakeZohoBooks::fingerprint($this->token))
        ->and($this->fake->lastCall()->body)->toMatchArray(['client_secret' => FakeZohoBooks::MASK, 'code' => FakeZohoBooks::MASK]);
});
