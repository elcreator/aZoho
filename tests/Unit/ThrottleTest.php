<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aZoho\Exceptions\RateLimitException;
use Elcreator\aZoho\Http\RateWindowThrottleStore;
use Elcreator\aZoho\Http\ThrottleStore;
use Elcreator\aZoho\Support\Clock;
use Elcreator\aZoho\Testing\FakeAccessTokens;
use Elcreator\aZoho\Testing\Fault;
use Elcreator\aZoho\Testing\FakeZohoBooks;

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-07T10:00:00Z');
    $this->http = azohoHttp($this->fake);
    $this->tokens = FakeAccessTokens::fromFake($this->http, $this->fake);
    $this->fake->clearJournal();
    $this->store = new RateWindowThrottleStore(new Clock(fn () => $this->fake->now()));
});

it('throttles on code 45 until midnight, sends nothing but the health check meanwhile', function () {
    $client = azohoClient($this->fake, $this->http, tokens: $this->tokens);
    $this->fake->inject(Fault::rateLimited(null, 45), 'GET', 'contacts');

    $first = azohoCatch(fn () => $client->get('/contacts'));
    $read = azohoCatch(fn () => $client->get('/contacts'));
    $write = azohoCatch(fn () => $client->post('/contacts', ['contact_name' => 'Jana Example']));
    $other = azohoCatch(fn () => azohoClient($this->fake, $this->http, tokens: $this->tokens)->get('/invoices'));
    $health = $client->health();

    expect($first)->toBeInstanceOf(RateLimitException::class)
        ->and([$first->scope, $first->source])->toBe([RateLimitException::SCOPE_DAY, 'zoho'])
        ->and($first->retryAt->format(DATE_ATOM))->toBe('2026-12-08T00:00:00+00:00')
        ->and([$read->scope, $read->source, $read->retryAt->format(DATE_ATOM)])->toBe([RateLimitException::SCOPE_DAY, 'local', '2026-12-08T00:00:00+00:00'])
        ->and($write->scope)->toBe(RateLimitException::SCOPE_DAY)
        ->and($other->scope)->toBe(RateLimitException::SCOPE_DAY)
        ->and($health->status)->toBe(200)
        ->and(array_map(fn ($c) => $c->path, $this->fake->calls()))->toBe(['/books/v3/contacts', '/books/v3/organizations/' . FakeZohoBooks::ORGANIZATION_ID])
        ->and($this->store->throttledUntil('any', FakeZohoBooks::ORGANIZATION_ID)?->format(DATE_ATOM))->toBe('2026-12-08T00:00:00+00:00');
});

it('sends again after midnight', function () {
    $client = azohoClient($this->fake, $this->http, tokens: $this->tokens);
    $this->fake->inject(Fault::rateLimited(null, 45), 'GET', 'contacts');
    azohoCatch(fn () => $client->get('/contacts'));

    $this->fake->freeze('2026-12-08T00:00:01Z');

    expect($client->get('/contacts')->status)->toBe(200)
        ->and($this->store->throttledUntil('any', FakeZohoBooks::ORGANIZATION_ID))->toBeNull();
});

it('throttles until midnight of the organization time zone', function () {
    $client = azohoClient($this->fake, $this->http, azohoClientConfig(['organization' => ['time_zone' => 'Asia/Tokyo']]), $this->tokens);
    $this->fake->inject(Fault::rateLimited(null, 45), 'GET', 'contacts');

    $e = azohoCatch(fn () => $client->get('/contacts'));

    expect($e->retryAt->format(DATE_ATOM))->toBe('2026-12-07T15:00:00+00:00');
});

it('keeps the other organization unthrottled', function () {
    $this->fake->inject(Fault::rateLimited(null, 45), 'GET', 'contacts');
    azohoCatch(fn () => azohoClient($this->fake, $this->http, tokens: $this->tokens)->get('/contacts'));

    $second = azohoClient($this->fake, $this->http, azohoClientConfig(['organization_id' => FakeZohoBooks::SECOND_ORGANIZATION_ID]), $this->tokens);

    expect($second->get('/contacts')->status)->toBe(200);
});

it('never shortens a longer throttle', function () {
    $this->store->throttle('c', FakeZohoBooks::ORGANIZATION_ID, new DateTimeImmutable('2026-12-08T00:00:00Z'), 'Zoho code 45');
    $this->store->throttle('c', FakeZohoBooks::ORGANIZATION_ID, new DateTimeImmutable('2026-12-07T10:10:00Z'), 'Zoho code 45');
    $this->store->throttle('c', FakeZohoBooks::ORGANIZATION_ID, new DateTimeImmutable('2026-12-08T00:00:00Z'), 'again');

    expect($this->store->throttledUntil('c', FakeZohoBooks::ORGANIZATION_ID)?->format(DATE_ATOM))->toBe('2026-12-08T00:00:00+00:00');
});

it('goes through the ThrottleStore port the provider binds', function () {
    $calls = [];
    $store = new class ($calls) implements ThrottleStore {
        public function __construct(public array &$calls)
        {
        }

        public function throttledUntil(string $connectionId, string $organizationId): ?DateTimeImmutable
        {
            $this->calls[] = ['read', $connectionId, $organizationId];

            return null;
        }

        public function throttle(string $connectionId, string $organizationId, DateTimeImmutable $until, string $reason): void
        {
            $this->calls[] = ['throttle', $connectionId, $organizationId, $until->format(DATE_ATOM), $reason];
        }
    };
    $client = azohoClient($this->fake, $this->http, tokens: $this->tokens, options: ['throttle' => $store]);
    $this->fake->inject(Fault::rateLimited(null, 45), 'GET', 'contacts');

    azohoCatch(fn () => $client->get('/contacts'));

    $connectionId = azohoClientConfig()->connectionId;

    expect($calls)->toBe([
        ['read', $connectionId, FakeZohoBooks::ORGANIZATION_ID],
        ['throttle', $connectionId, FakeZohoBooks::ORGANIZATION_ID, '2026-12-08T00:00:00+00:00', 'Zoho code 45'],
    ]);

    $app = new Illuminate\Container\Container();
    $app->instance('config', new Illuminate\Config\Repository());
    (new Elcreator\aZoho\aZohoServiceProvider($app))->register();

    expect($app->make(ThrottleStore::class))->toBeInstanceOf(RateWindowThrottleStore::class);
});
