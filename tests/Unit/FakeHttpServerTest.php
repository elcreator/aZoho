<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aZoho\Testing\FakeHttpServer;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;

beforeEach(function () {
    $this->stateFile = AZOHO_TEST_ROOT . '/fake-zoho-' . bin2hex(random_bytes(4)) . '.json';
    $this->server = fn () => new FakeHttpServer($this->stateFile, 'eu', 'http://fake-zoho.test:8099');
    $this->json = fn ($r) => json_decode($r->body, true);
});

function azohoServerToken(FakeHttpServer $server): array
{
    $code = json_decode($server->respond('POST', '/__fake/self-client-code', [], json_encode(['scopes' => ['ZohoBooks.fullaccess.all']]), 'fake-zoho.test')->body, true)['code'];
    $body = http_build_query(['grant_type' => 'authorization_code', 'client_id' => FakeZohoBooks::CLIENT_ID, 'client_secret' => FakeZohoBooks::CLIENT_SECRET, 'code' => $code]);

    return json_decode($server->respond('POST', '/oauth/v2/token', ['Content-Type' => 'application/x-www-form-urlencoded'], $body, 'fake-zoho.test:8099')->body, true);
}

it('keeps state in its file across requests and server instances', function () {
    $tokens = azohoServerToken(($this->server)());

    $created = ($this->server)()->respond('POST', '/books/v3/contacts?organization_id=' . FakeZohoBooks::ORGANIZATION_ID, [
        'Authorization' => 'Zoho-oauthtoken ' . $tokens['access_token'], 'Content-Type' => 'application/json',
    ], json_encode(['contact_name' => 'Jana Example']), 'fake-zoho.test:8099');
    $records = ($this->json)(($this->server)()->respond('GET', '/__fake/records/contacts', [], '', 'fake-zoho.test'));

    expect($tokens['api_domain'])->toBe('http://fake-zoho.test:8099')
        ->and($created->status)->toBe(201)
        ->and(array_column($records['records'], 'contact_name'))->toBe(['Jana Example'])
        ->and(is_file($this->stateFile))->toBeTrue();
});

it('drives faults, the clock, tokens and the journal through /__fake', function () {
    $server = ($this->server)();
    $tokens = azohoServerToken($server);
    $auth = ['Authorization' => 'Zoho-oauthtoken ' . $tokens['access_token']];
    $list = fn () => $server->respond('GET', '/books/v3/contacts?organization_id=' . FakeZohoBooks::ORGANIZATION_ID, $auth, '', 'fake-zoho.test');

    $server->respond('POST', '/__fake/faults', [], json_encode(['kind' => 'rate_limited', 'retry_after' => 9, 'method' => 'GET', 'path' => 'contacts']), 'fake-zoho.test');
    $limited = $list();
    $ok = $list();
    $server->respond('POST', '/__fake/expire-tokens', [], '', 'fake-zoho.test');
    $expired = $list();
    $clock = ($this->json)($server->respond('POST', '/__fake/clock', [], json_encode(['freeze' => '2026-12-07T10:00:00Z', 'advance' => 30]), 'fake-zoho.test'));
    $journal = ($this->json)($server->respond('GET', '/__fake/journal', [], '', 'fake-zoho.test'))['calls'];

    expect($limited->status)->toBe(429)
        ->and($limited->headers['Retry-After'])->toBe('9')
        ->and($ok->status)->toBe(200)
        ->and($expired->status)->toBe(401)
        ->and($clock['now'])->toBe('2026-12-07T10:00:30+00:00')
        ->and(array_column($journal, 'status'))->toBe([200, 429, 200, 401])
        ->and(array_column($journal, 'host'))->toBe(['fake-zoho.test', 'fake-zoho.test', 'fake-zoho.test', 'fake-zoho.test']);

    $server->respond('DELETE', '/__fake/journal', [], '', 'fake-zoho.test');
    $server->respond('POST', '/__fake/faults', [], json_encode(['kind' => 'server_error', 'times' => 5]), 'fake-zoho.test');
    $server->respond('DELETE', '/__fake/faults', [], '', 'fake-zoho.test');

    expect(($this->json)($server->respond('GET', '/__fake/journal', [], '', 'fake-zoho.test'))['calls'])->toBe([])
        ->and($server->respond('GET', '/oauth/serverinfo', [], '', 'fake-zoho.test')->status)->toBe(200);
});

it('resets to the seed and answers unknown or malformed control calls', function () {
    $server = ($this->server)();
    azohoServerToken($server);

    $reset = $server->respond('POST', '/__fake/reset', [], '', 'fake-zoho.test');
    $badFault = $server->respond('POST', '/__fake/faults', [], json_encode(['kind' => 'gremlins']), 'fake-zoho.test');
    $unknown = $server->respond('GET', '/__fake/nothing', [], '', 'fake-zoho.test');
    $state = json_decode((string) file_get_contents($this->stateFile), true);

    expect($reset->status)->toBe(200)
        ->and($state['accessTokens'])->toBe([])
        ->and($state['journal'])->toBe([])
        ->and($badFault->status)->toBe(400)
        ->and($unknown->status)->toBe(404)
        ->and(($this->json)($server->respond('GET', '/__fake/health', [], '', 'fake-zoho.test')))->toBe(['ok' => true, 'dc' => 'eu']);
});

it('lets a real Zoho host name in the Host header pick its own data centre', function () {
    $server = ($this->server)();
    $tokens = azohoServerToken($server);

    $us = $server->respond('GET', '/books/v3/organizations', ['Authorization' => 'Zoho-oauthtoken ' . $tokens['access_token']], '', 'www.zohoapis.com');
    $eu = $server->respond('GET', '/books/v3/organizations', ['Authorization' => 'Zoho-oauthtoken ' . $tokens['access_token']], '', 'www.zohoapis.eu');

    expect($us->status)->toBe(401)
        ->and($eu->status)->toBe(200);
});

it('serves the whole flow over real HTTP from php -S, including a lost answer after a write', function () {
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);
    $base = "http://127.0.0.1:{$port}";
    $log = AZOHO_TEST_ROOT . "/fake-zoho-{$port}.log";

    $process = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:{$port}", azohoPath('src/Testing/fake-zoho-router.php')],
        [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
        $pipes,
        null,
        getenv() + ['AZOHO_FAKE_STATE' => $this->stateFile, 'AZOHO_FAKE_DC' => 'eu', 'AZOHO_FAKE_PUBLIC_URL' => $base],
    );

    try {
        $http = new Factory();
        $ready = false;

        for ($i = 0; $i < 100 && !$ready; $i++) {
            try {
                $ready = $http->timeout(1)->get("{$base}/__fake/health")->json('ok') === true;
            } catch (ConnectionException) {
                usleep(100_000);
            }
        }

        expect($ready)->toBeTrue();

        $code = $http->post("{$base}/__fake/self-client-code", ['scopes' => ['ZohoBooks.fullaccess.all']])->json('code');
        $tokens = $http->asForm()->post("{$base}/oauth/v2/token", [
            'grant_type' => 'authorization_code', 'client_id' => FakeZohoBooks::CLIENT_ID, 'client_secret' => FakeZohoBooks::CLIENT_SECRET, 'code' => $code,
        ])->json();
        $api = fn () => $http->baseUrl($tokens['api_domain'] . '/books/v3')->withHeaders(['Authorization' => 'Zoho-oauthtoken ' . $tokens['access_token']]);
        $contact = $api()->post('/contacts?organization_id=' . FakeZohoBooks::ORGANIZATION_ID, ['contact_name' => 'Jana Example']);

        $http->post("{$base}/__fake/faults", ['kind' => 'timeout_after_write', 'delay' => 2, 'method' => 'POST', 'path' => 'invoices']);
        $lost = null;

        try {
            $api()->timeout(1)->post('/invoices?organization_id=' . FakeZohoBooks::ORGANIZATION_ID, [
                'customer_id' => $contact->json('contact.contact_id'), 'reference_number' => 'ORD-9', 'line_items' => [['name' => 'Kettle', 'rate' => 10]],
            ]);
        } catch (ConnectionException $e) {
            $lost = $e;
        }

        $found = $api()->get('/invoices', ['organization_id' => FakeZohoBooks::ORGANIZATION_ID, 'reference_number' => 'ORD-9'])->json('invoices');
        $journal = $http->get("{$base}/__fake/journal")->json('calls');

        expect($tokens['api_domain'])->toBe($base)
            ->and($contact->status())->toBe(201)
            ->and($lost)->toBeInstanceOf(ConnectionException::class)
            ->and($found)->toHaveCount(1)
            ->and(array_column($journal, 'fault'))->toContain('timeout_after_write')
            ->and(array_column($journal, 'path'))->toContain('/oauth/v2/token', '/books/v3/contacts', '/books/v3/invoices');
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
});
