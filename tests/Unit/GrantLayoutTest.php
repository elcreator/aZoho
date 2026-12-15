<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Connections\OAuth\OAuthCredentials;
use Elcreator\aZoho\OAuth\Scopes;
use Elcreator\aZoho\OAuth\ZohoGrant;
use Elcreator\aZoho\Testing\FakeZohoBooks;

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-07T10:00:00Z');
    $this->http = azohoHttp($this->fake);
    $this->services = azohoServices($this->fake, $this->http);
    azohoConnections()->transitionStatus($GLOBALS['azohoConnectionId'], 'disabled');
    // A connection as aZoho 0.1.7 left it: organization chosen, the grant under its own keys.
    $this->legacyOn = function (string $dc, string $key) {
        $tokens = azohoTokens($this->http, $this->fake, Scopes::required(), $dc);
        $this->legacy = [
            'client_id' => FakeZohoBooks::CLIENT_ID,
            'client_secret' => FakeZohoBooks::CLIENT_SECRET,
            'refresh_token' => $tokens['refresh_token'],
            'access_token' => $tokens['access_token'],
            'access_token_expires_at' => '2026-12-07T11:00:00+00:00',
            'api_domain' => $tokens['api_domain'],
            'granted_scopes' => Scopes::scopeString(),
        ];
        $this->fake->clearJournal();

        return azohoConnection($key, [
            'data_centre' => $dc,
            'accounts_server' => 'https://' . FakeZohoBooks::DATA_CENTRES[$dc]['accounts'],
            'api_domain' => $tokens['api_domain'],
            'organization_id' => FakeZohoBooks::ORGANIZATION_ID,
        ], 'active', $this->legacy);
    };
    // In the US data centre, where the fake keeps no organization: only the token calls are looked at.
    $this->connection = ($this->legacyOn)('us', 'shop-us');
    $this->fake->clearJournal();
});

it('adopts an aZoho 0.1.7 grant on the next refresh: same refresh token, its data centre, api_domain kept', function () {
    $this->fake->advance(3600);

    $token = $this->services['clients']->tokens($this->connection->id())->accessToken();
    $stored = azohoConnections()->credentials($this->connection->id());
    $refreshes = $this->fake->calls('POST', '/oauth/v2/token');

    expect($refreshes)->toHaveCount(1)
        ->and($refreshes[0]->host)->toBe('accounts.zoho.com')
        ->and($stored['access_token'])->toBe($token)
        ->and($stored['refresh_token'])->toBe($this->legacy['refresh_token'])
        ->and($stored)->not->toHaveKeys(ZohoGrant::LEGACY)
        ->and(ZohoGrant::apiDomain($stored))->toBe('https://www.zohoapis.com')
        ->and(ZohoGrant::scopes($stored))->toBe(Scopes::required())
        ->and($stored['grant_client'])->toBe(OAuthCredentials::clientHash(FakeZohoBooks::CLIENT_ID))
        ->and(azohoConnections()->get($this->connection->id())->status())->toBe('active');
});

it('adopts a grant whose access token is still valid without calling Zoho', function () {
    $token = $this->services['clients']->tokens($this->connection->id())->accessToken();
    $stored = azohoConnections()->credentials($this->connection->id());

    expect($token)->toBe($this->legacy['access_token'])
        ->and($this->fake->calls())->toBe([])
        ->and($stored['expires_at'])->toBe((string) strtotime('2026-12-07T11:00:00Z'))
        ->and(ZohoGrant::apiDomain($stored))->toBe($this->legacy['api_domain'])
        ->and(ZohoGrant::scopes($stored))->toBe(Scopes::required())
        ->and(azohoConnections()->get($this->connection->id())->config()['api_domain'])->toBe($this->legacy['api_domain'])
        ->and($stored)->not->toHaveKeys(ZohoGrant::LEGACY);
});

it('adopts the grant on a check, which reads the organization with it', function () {
    azohoConnections()->transitionStatus($this->connection->id(), 'disabled');
    $this->connection = ($this->legacyOn)('eu', 'shop-eu-legacy');
    $saved = $this->services['manager']->test($this->connection->id(), 'test');
    $stored = azohoConnections()->credentials($this->connection->id());

    expect([$saved->check->status, $saved->check->checks['connected'] ?? null])->toBe(['active', true])
        ->and($stored)->not->toHaveKeys(ZohoGrant::LEGACY)
        ->and($stored['refresh_token'])->toBe($this->legacy['refresh_token']);
});

it('leaves a grant in the current layout as it is', function () {
    expect(ZohoGrant::adoption(['refresh_token' => 'r', 'access_token' => 'a', 'expires_at' => '1'], 'client'))->toBeNull()
        ->and(ZohoGrant::adoption(['refresh_token' => 'r', 'access_token_expires_at' => 'not a date'], ''))
        ->toBe(['access_token_expires_at' => null, 'api_domain' => null, 'granted_scopes' => null]);
});

it('wipes the grant in either layout on disconnect, the client stays', function () {
    $this->services['oauth']->disconnect($this->connection->id());
    $stored = azohoConnections()->credentials($this->connection->id());

    expect(array_keys($stored))->toBe(['client_id', 'client_secret']);
});
