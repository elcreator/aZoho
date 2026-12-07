<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Http\OutcomeMapper;
use Elcreator\aZoho\Support\Redactor;
use Elcreator\aZoho\Testing\FakeAccessTokens;
use Elcreator\aZoho\Testing\Fault;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Http\Client\Factory;

/** §30.2: no token or secret survives in logs, exceptions or the fake's journal. */
beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-07T10:00:00Z');
    $this->http = azohoHttp($this->fake);
});

it('keeps tokens and OAuth secrets out of logs, exceptions and the fake journal', function () {
    $code = $this->fake->issueSelfClientCode(['ZohoBooks.fullaccess.all']);
    $grant = $this->http->asForm()->post('https://accounts.zoho.eu/oauth/v2/token', [
        'grant_type' => 'authorization_code', 'client_id' => FakeZohoBooks::CLIENT_ID,
        'client_secret' => FakeZohoBooks::CLIENT_SECRET, 'code' => $code,
    ])->json();
    $refreshed = [];
    $tokens = new FakeAccessTokens($grant['access_token'], function () use ($grant, &$refreshed) {
        return $refreshed[] = $this->http->asForm()->post('https://accounts.zoho.eu/oauth/v2/token', [
            'grant_type' => 'refresh_token', 'client_id' => FakeZohoBooks::CLIENT_ID,
            'client_secret' => FakeZohoBooks::CLIENT_SECRET, 'refresh_token' => $grant['refresh_token'],
        ])->json('access_token');
    });
    $logger = azohoLogger();
    $client = azohoClient($this->fake, $this->http, azohoClientConfig(['azoho' => ['log.reads' => true]]), $tokens, options: ['logger' => $logger]);
    $errors = [];

    $this->fake->expireAccessTokens();
    $client->post('/contacts', ['contact_name' => 'Jana Example', 'email' => 'jana@example.test']);
    $client->get('/contacts', ['email' => 'jana@example.test']);

    foreach ([Fault::serverError(500), Fault::rateLimited(5, 44), Fault::timeoutAfterWrite(), Fault::invalidJson()] as $fault) {
        $this->fake->inject($fault, '*', 'contacts');
        $errors[] = azohoCatch(fn () => $client->post('/contacts', ['contact_name' => 'X']));
        $this->fake->advance(120);
    }

    $errors[] = azohoCatch(fn () => azohoClient($this->fake, $this->http, tokens: new FakeAccessTokens($grant['access_token'], fn () => $grant['refresh_token']))->get('/contacts'));
    $this->http->post('https://accounts.zoho.eu/oauth/v2/token/revoke?token=' . $grant['refresh_token']);

    $secrets = [$grant['access_token'], $grant['refresh_token'], $refreshed[0], $code, FakeZohoBooks::CLIENT_SECRET];
    $haystacks = [
        'log' => json_encode($logger->records),
        'exceptions' => implode("\n", array_map(fn (Throwable $e) => (string) $e . json_encode($e->context), $errors)),
        'outcomes' => json_encode(array_map(fn (Throwable $e) => (array) (new OutcomeMapper())->map($e, 1), $errors)),
        'journal' => json_encode(array_map(fn ($c) => $c->toArray(), $this->fake->calls())),
    ];

    expect($errors)->each->toBeInstanceOf(AZohoException::class)
        ->and($refreshed)->toHaveCount(1)
        ->and($this->fake->calls())->not->toBe([]);

    foreach ($haystacks as $where => $text) {
        foreach ($secrets as $secret) {
            expect(str_contains($text, $secret))->toBeFalse("a secret leaked into the {$where}");
        }

        expect($text)->not->toMatch('/1000\.[0-9a-f]{32}\.[0-9a-f]{32}/i');

        // The journal records the request body as sent; logs and errors carry no email.
        if ($where !== 'journal') {
            expect($text)->not->toContain('jana@example.test');
        }
    }

    $oauth = $this->fake->calls(null, '/oauth/v2/token');

    expect($oauth[0]->body)->toMatchArray(['grant_type' => 'authorization_code', 'client_id' => FakeZohoBooks::CLIENT_ID, 'client_secret' => Redactor::MASK, 'code' => Redactor::MASK])
        ->and($oauth[1]->body)->toMatchArray(['refresh_token' => Redactor::MASK])
        ->and($this->fake->lastCall()->query)->toBe(['token' => Redactor::MASK]);
});

it('does not chain the transport exception, which carries the request', function () {
    $http = new Factory();
    $http->fake(fn () => Factory::failedConnection('cURL error 56: reset while sending to https://www.zohoapis.eu/books/v3/contacts?organization_id=1&email=jana@example.test'));

    $e = azohoCatch(fn () => azohoClient($this->fake, $http, tokens: new FakeAccessTokens('1000.' . str_repeat('c', 32) . '.' . str_repeat('d', 32)))->get('/contacts'));

    expect($e)->toBeInstanceOf(TransientException::class)
        ->and($e->getPrevious())->toBeNull()
        ->and((string) $e)->not->toContain('jana@example.test')
        ->and((string) $e)->not->toContain(str_repeat('c', 32));
});

it('masks the Zoho secrets in free text, URLs, structures and headers', function () {
    $token = '1000.' . str_repeat('0123456789abcdef', 2) . '.' . str_repeat('fedcba9876543210', 2);

    expect(Redactor::text("Authorization: Zoho-oauthtoken {$token} failed"))->not->toContain($token)
        ->and(Redactor::text('Header Zoho-oauthtoken abc123 refused'))->toBe('Header Zoho-oauthtoken ' . Redactor::MASK . ' refused')
        ->and(Redactor::text('see https://accounts.zoho.eu/oauth/v2/token?code=1000.abc&state=s1 and https://x.test/c?email=jana%40example.test'))
        ->toBe('see https://accounts.zoho.eu/oauth/v2/token?code=' . Redactor::MASK . '&state=s1 and https://x.test/c?email=' . Redactor::MASK)
        ->and(Redactor::url('/contacts?email=jana@example.test&page=2'))->toBe('/contacts?email=' . Redactor::MASK . '&page=2')
        ->and(Redactor::tree(['client_secret' => 's3', 'nested' => ['refresh_token' => 'r', 'code' => 'c', 'note' => "tok {$token}"], 'zoho_code' => 44, 'code_verifier' => 'v', 'webhook_secret' => 'w']))
        ->toBe(['client_secret' => Redactor::MASK, 'nested' => ['refresh_token' => Redactor::MASK, 'code' => Redactor::MASK, 'note' => 'tok ' . Redactor::MASK], 'zoho_code' => 44, 'code_verifier' => Redactor::MASK, 'webhook_secret' => Redactor::MASK])
        ->and(Redactor::headers(['Authorization' => 'Zoho-oauthtoken x', 'X-Zoho-Webhook-Signature' => 'sig', 'Accept' => 'application/json']))
        ->toBe(['Authorization' => Redactor::MASK, 'X-Zoho-Webhook-Signature' => Redactor::MASK, 'Accept' => 'application/json']);
});

it('redacts the message and context of every aZoho exception on construction', function () {
    $e = new TransientException(TransientException::UNKNOWN, 'Zoho said: bad token 1000.' . str_repeat('a', 32) . '.' . str_repeat('b', 32), 400, null, ['refresh_token' => 'r1', 'zoho_message' => 'see https://x.test/?email=a@b.test']);

    expect($e->getMessage())->not->toContain(str_repeat('a', 32))
        ->and($e->context['refresh_token'])->toBe(Redactor::MASK)
        ->and($e->context['zoho_message'])->not->toContain('a@b.test');
});
