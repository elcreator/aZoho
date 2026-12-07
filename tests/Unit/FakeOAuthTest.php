<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aZoho\Testing\FakeZohoBooks;

beforeEach(function () {
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-07T10:00:00Z');
    $this->http = azohoHttp($this->fake);
});

function azohoTokenCall(array $fields, string $dc = 'eu'): array
{
    return test()->http->asForm()->post('https://' . FakeZohoBooks::DATA_CENTRES[$dc]['accounts'] . '/oauth/v2/token', $fields + [
        'client_id' => FakeZohoBooks::CLIENT_ID,
        'client_secret' => FakeZohoBooks::CLIENT_SECRET,
    ])->json();
}

it('exchanges a self-client code for tokens with the verified fields', function () {
    $tokens = azohoTokens($this->http, $this->fake);

    expect($tokens)->toHaveKeys(['access_token', 'refresh_token', 'api_domain', 'token_type', 'expires_in'])
        ->and($tokens['api_domain'])->toBe('https://www.zohoapis.eu')
        ->and($tokens['expires_in'])->toBe(3600)
        ->and($tokens['access_token'])->toStartWith('1000.')
        ->and($tokens['refresh_token'])->not->toBe($tokens['access_token']);
});

it('runs the server-based flow: authorize redirects back with code, state, location and accounts-server', function () {
    $response = $this->http->withoutRedirecting()->get('https://accounts.zoho.eu/oauth/v2/auth', [
        'scope' => 'ZohoBooks.invoices.CREATE,ZohoBooks.settings.READ',
        'client_id' => FakeZohoBooks::CLIENT_ID,
        'response_type' => 'code',
        'redirect_uri' => 'https://shop.example.test/azoho/oauth/callback',
        'access_type' => 'offline',
        'prompt' => 'consent',
        'state' => 'opaque-state',
    ]);

    parse_str((string) parse_url($response->header('Location'), PHP_URL_QUERY), $callback);

    expect($response->status())->toBe(302)
        ->and($response->header('Location'))->toStartWith('https://shop.example.test/azoho/oauth/callback?')
        ->and($callback)->toMatchArray(['state' => 'opaque-state', 'location' => 'eu', 'accounts-server' => 'https://accounts.zoho.eu']);

    $wrongRedirect = azohoTokenCall(['grant_type' => 'authorization_code', 'code' => $callback['code'], 'redirect_uri' => 'https://evil.example.test/cb']);
    $tokens = azohoTokenCall(['grant_type' => 'authorization_code', 'code' => $callback['code'], 'redirect_uri' => 'https://shop.example.test/azoho/oauth/callback']);

    expect($wrongRedirect)->toBe(['error' => 'invalid_redirect_uri'])
        ->and($tokens)->toHaveKey('refresh_token');
});

it('refuses an authorize request from an unknown client', function () {
    $response = $this->http->withoutRedirecting()->get('https://accounts.zoho.eu/oauth/v2/auth', [
        'scope' => 'ZohoBooks.invoices.CREATE', 'client_id' => 'unknown', 'response_type' => 'code', 'redirect_uri' => 'https://shop.example.test/cb',
    ]);

    expect($response->status())->toBe(400);
});

it('rejects a used, expired, foreign or other-DC code with invalid_code', function () {
    $used = $this->fake->issueSelfClientCode(['ZohoBooks.fullaccess.all']);
    azohoTokenCall(['grant_type' => 'authorization_code', 'code' => $used]);

    $expired = $this->fake->issueSelfClientCode(['ZohoBooks.fullaccess.all']);
    $otherDc = $this->fake->issueSelfClientCode(['ZohoBooks.fullaccess.all'], 'us');
    $this->fake->registerClient('1000.OTHERCLIENT', 'other-secret');
    $foreign = $this->fake->issueSelfClientCode(['ZohoBooks.fullaccess.all'], 'eu', '1000.OTHERCLIENT');
    $this->fake->advance(FakeZohoBooks::CODE_TTL + 1);

    expect(azohoTokenCall(['grant_type' => 'authorization_code', 'code' => $used]))->toBe(['error' => 'invalid_code'])
        ->and(azohoTokenCall(['grant_type' => 'authorization_code', 'code' => $expired]))->toBe(['error' => 'invalid_code'])
        ->and(azohoTokenCall(['grant_type' => 'authorization_code', 'code' => $otherDc]))->toBe(['error' => 'invalid_code'])
        ->and(azohoTokenCall(['grant_type' => 'authorization_code', 'code' => $foreign]))->toBe(['error' => 'invalid_code'])
        ->and(azohoTokenCall(['grant_type' => 'authorization_code', 'code' => 'nonsense']))->toBe(['error' => 'invalid_code']);
});

it('rejects a wrong client secret with invalid_client and an unknown grant type', function () {
    $code = $this->fake->issueSelfClientCode(['ZohoBooks.fullaccess.all']);

    expect(azohoTokenCall(['grant_type' => 'authorization_code', 'code' => $code, 'client_secret' => 'wrong']))->toBe(['error' => 'invalid_client'])
        ->and(azohoTokenCall(['grant_type' => 'password']))->toBe(['error' => 'unsupported_grant_type']);
});

it('refreshes without handing out a new refresh token, and the new token works', function () {
    $tokens = azohoTokens($this->http, $this->fake);
    $this->fake->advance(FakeZohoBooks::TOKEN_TTL + 1);

    $expired = azohoBooks($this->http, $tokens['access_token'])->get('/contacts', azohoOrg());
    $refreshed = azohoTokenCall(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']]);
    $fresh = azohoBooks($this->http, $refreshed['access_token'])->get('/contacts', azohoOrg());

    expect($expired->status())->toBe(401)
        ->and($refreshed)->toHaveKeys(['access_token', 'api_domain', 'token_type', 'expires_in'])
        ->and($refreshed)->not->toHaveKey('refresh_token')
        ->and($refreshed['access_token'])->not->toBe($tokens['access_token'])
        ->and($fresh->status())->toBe(200);
});

it('limits how many access tokens one refresh token mints per 10 minutes', function () {
    $tokens = azohoTokens($this->http, $this->fake);
    $this->fake->refreshLimit = 3;
    $refresh = fn () => azohoTokenCall(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']]);

    $refresh();
    $refresh();
    $refresh();
    $denied = $refresh();
    $this->fake->advance(601);

    expect($denied['error'])->toBe('Access Denied')
        ->and($refresh())->toHaveKey('access_token');
});

it('revokes a refresh token together with its access tokens', function () {
    $tokens = azohoTokens($this->http, $this->fake);

    $revoke = $this->http->post('https://accounts.zoho.eu/oauth/v2/token/revoke?token=' . urlencode($tokens['refresh_token']));

    expect($revoke->json())->toBe(['status' => 'success'])
        ->and(azohoTokenCall(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']]))->toBe(['error' => 'invalid_code'])
        ->and(azohoBooks($this->http, $tokens['access_token'])->get('/contacts', azohoOrg())->status())->toBe(401);
});

it('issues tokens in every data centre, bound to that data centre: :dataset', function (string $dc) {
    $this->fake->addOrganization(['organization_id' => "3000000{$dc}", 'name' => "Org {$dc}"], $dc, [], [['currency_id' => '1', 'currency_code' => 'USD', 'is_base_currency' => true]]);
    $tokens = azohoTokens($this->http, $this->fake, ['ZohoBooks.fullaccess.all'], $dc);
    $other = $dc === 'eu' ? 'us' : 'eu';

    expect($tokens['api_domain'])->toBe('https://' . FakeZohoBooks::DATA_CENTRES[$dc]['api'])
        ->and(azohoBooks($this->http, $tokens['access_token'], $dc)->get('/organizations')->json('organizations.*.organization_id'))->toContain("3000000{$dc}")
        ->and(azohoBooks($this->http, $tokens['access_token'], $other)->get('/organizations')->status())->toBe(401);
})->with(array_keys(FakeZohoBooks::DATA_CENTRES));

it('serves the accounts-server list with the zohocloud host for Canada', function () {
    $info = $this->http->get('https://accounts.zoho.com/oauth/serverinfo')->json();

    expect($info['result'])->toBe('success')
        ->and($info['locations'])->toHaveCount(10)
        ->and($info['locations']['ca'])->toBe('https://accounts.zohocloud.ca')
        ->and($info['locations']['eu'])->toBe('https://accounts.zoho.eu');
});

it('leaves non-Zoho hosts to the other fakes of the factory', function () {
    expect($this->fake->recognises('https://accounts.zoho.eu/oauth/v2/token'))->toBeTrue()
        ->and($this->fake->recognises('https://accounts.zoho.evil.test/oauth/v2/token'))->toBeFalse()
        ->and(fn () => $this->http->get('https://shop.example.test/'))->toThrow(\Illuminate\Http\Client\StrayRequestException::class);
});
