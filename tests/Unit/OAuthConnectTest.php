<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\ConfigurationException;
use Elcreator\aZoho\Exceptions\OAuthException;
use Elcreator\aZoho\OAuth\DataCentre;
use Elcreator\aZoho\OAuth\OAuthService;
use Elcreator\aZoho\OAuth\Scopes;
use Elcreator\aZoho\Support\SoftEvents;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-07T10:00:00Z');
    $this->http = azohoHttp($this->fake);
    $this->services = azohoServices($this->fake, $this->http);
    $this->oauth = $this->services['oauth'];
    $this->connection = azohoPendingConnection();
    $this->fired = &azohoEvents(SoftEvents::WEBHOOK_REJECTED);
});

it('builds the authorize URL of every data centre with a one-time hashed state', function (string $dc) {
    $url = $this->oauth->start($this->connection->id(), 7, $dc);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $row = DB::table('azoho_oauth_states')->first();

    expect(strtok($url, '?'))->toBe('https://' . DataCentre::from($dc)->accountsHost() . '/oauth/v2/auth')
        ->and($query)->toMatchArray([
            'scope' => Scopes::scopeString(),
            'client_id' => FakeZohoBooks::CLIENT_ID,
            'response_type' => 'code',
            'access_type' => 'offline',
            'prompt' => 'consent',
            'redirect_uri' => 'https://shop.example.test/azoho/oauth/callback',
        ])
        ->and($query['state'])->toMatch('~^[A-Za-z0-9_-]{43}$~')
        ->and($query['scope'])->not->toContain('DELETE')
        ->and($row->state_hash)->toBe(hash('sha256', $query['state']))
        ->and([$row->connection_id, (int) $row->user_id, $row->data_centre, $row->expires_at])
        ->toBe([$this->connection->id(), 7, $dc, '2026-12-07 10:10:00'])
        ->and(DB::table('azoho_oauth_states')->where('state_hash', $query['state'])->exists())->toBeFalse();
})->with(array_map(fn (DataCentre $dc) => $dc->value, DataCentre::cases()));

it('connects through the consent screen: tokens encrypted, connection active, DC recorded', function () {
    $query = azohoConsent($this->http, $this->oauth->start($this->connection->id(), 7));

    $outcome = $this->oauth->callback($query, 7);
    $connection = azohoConnections()->get($this->connection->id());
    $credentials = azohoConnections()->credentials($connection->id());
    $raw = (string) DB::table('afina_connections')->where('id', $connection->id())->value('credentials');

    expect($outcome)->toBe(['connection_id' => $connection->id(), 'error' => null])
        ->and($connection->status())->toBe('active')
        ->and($connection->config())->toMatchArray(['data_centre' => 'eu', 'accounts_server' => 'https://accounts.zoho.eu', 'api_domain' => 'https://www.zohoapis.eu'])
        ->and($credentials)->toHaveKeys(['refresh_token', 'access_token', 'expires_at', 'oauth_issued_at', 'oauth_scope', 'oauth_claims', 'grant_client', 'client_id', 'client_secret'])
        ->and($credentials)->not->toHaveKeys(['access_token_expires_at', 'api_domain', 'granted_scopes'])
        ->and($credentials['expires_at'])->toBe((string) strtotime('2026-12-07T11:00:00Z'))
        ->and(json_decode($credentials['oauth_claims'], true))->toBe(['api_domain' => 'https://www.zohoapis.eu'])
        ->and($credentials['grant_client'])->toBe(\Elcreator\aFina\Connections\OAuth\OAuthCredentials::clientHash(FakeZohoBooks::CLIENT_ID))
        ->and($raw)->toStartWith('afn1:')->not->toContain($credentials['refresh_token'])
        ->and(json_encode($connection->config()))->not->toContain($credentials['access_token'])
        ->and($this->fake->calls('POST', '/oauth/v2/token'))->toHaveCount(1)
        ->and($this->fake->calls('POST', '/oauth/v2/token')[0]->body['redirect_uri'])->toBe('https://shop.example.test/azoho/oauth/callback')
        ->and($this->fired)->toBe([]);
});

it('accepts a callback without manager session, refuses another manager', function () {
    $anonymous = $this->oauth->callback(azohoConsent($this->http, $this->oauth->start($this->connection->id(), 7)), 0);
    $other = $this->oauth->callback(azohoConsent($this->http, $this->oauth->start($this->connection->id(), 7)), 8);

    expect($anonymous['error'])->toBeNull()
        ->and($other['error'])->toBe(OAuthException::USER_MISMATCH)
        ->and($this->fired[0]['reason'])->toBe('user_mismatch');
});

it('refuses a forged, replayed or expired state without a token call and reports it', function () {
    $start = fn () => azohoConsent($this->http, $this->oauth->start($this->connection->id(), 7));
    $forged = ['state' => str_repeat('A', 43), 'code' => 'x'];
    $malformed = ['state' => '<script>', 'code' => 'x'];

    $good = $start();
    $this->oauth->callback($good, 7);
    $this->fake->clearJournal();
    $replayed = $this->oauth->callback($good, 7);

    $late = $start();
    $this->fake->advance(601);
    $expired = $this->oauth->callback($late, 7);

    expect($this->oauth->callback($forged, 7)['error'])->toBe(OAuthException::STATE_INVALID)
        ->and($this->oauth->callback($malformed, 7)['error'])->toBe(OAuthException::STATE_INVALID)
        ->and($replayed)->toBe(['connection_id' => null, 'error' => OAuthException::STATE_CONSUMED])
        ->and($expired['error'])->toBe(OAuthException::STATE_EXPIRED)
        ->and($this->fake->calls('POST', '/oauth/v2/token'))->toBe([])
        ->and(array_column($this->fired, 'reason'))->toBe(['state_consumed', 'state_expired', 'state_invalid', 'state_invalid'])
        ->and($this->fired[0])->toHaveKeys(['route', 'reason', 'ip', 'at'])
        ->and($this->fired[0]['route'])->toBe('azoho/oauth/callback');
});

it('refuses an accounts-server outside the allowlist and never calls it', function (string $server) {
    $query = ['accounts-server' => $server] + azohoConsent($this->http, $this->oauth->start($this->connection->id(), 7));

    expect($this->oauth->callback($query, 7)['error'])->toBe(OAuthException::ACCOUNTS_HOST)
        ->and($this->fake->calls('POST', '/oauth/v2/token'))->toBe([])
        ->and($this->fired[0]['reason'])->toBe('accounts_host')
        ->and(azohoConnections()->get($this->connection->id())->status())->toBe('pending_auth');
})->with([
    'foreign host' => 'https://accounts.evil.example',
    'look-alike' => 'https://accounts.zoho.eu.evil.example',
    'plain http' => 'http://accounts.zoho.eu',
    'with path' => 'https://accounts.zoho.eu/oauth',
    'with port' => 'https://accounts.zoho.eu:8443',
]);

it('exchanges the code at the data centre the callback names and records it', function () {
    $url = $this->oauth->start($this->connection->id(), 7, 'eu');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $code = $this->fake->issueSelfClientCode(Scopes::required(), 'us');

    $outcome = $this->oauth->callback(['state' => $query['state'], 'code' => $code, 'location' => 'us', 'accounts-server' => 'https://accounts.zoho.com'], 7);

    expect($outcome['error'])->toBeNull()
        ->and($this->fake->calls('POST', '/oauth/v2/token')[0]->host)->toBe('accounts.zoho.com')
        ->and(azohoConnections()->get($this->connection->id())->config())->toMatchArray(['data_centre' => 'us', 'api_domain' => 'https://www.zohoapis.com']);
});

it('refuses a token response whose api_domain is not a Zoho host', function () {
    $this->fake->serveAnyHost('eu', 'https://www.zohoapis.evil.example');
    $query = azohoConsent($this->http, $this->oauth->start($this->connection->id(), 7));
    $query['accounts-server'] = 'https://accounts.zoho.eu';

    $outcome = $this->oauth->callback($query, 7);

    expect($outcome['error'])->toBe(ConfigurationException::API_DOMAIN)
        ->and(azohoConnections()->get($this->connection->id())->status())->toBe('pending_auth')
        ->and(azohoConnections()->credentials($this->connection->id()))->not->toHaveKey('refresh_token');
});

it('returns the Zoho consent refusal as access_denied without echoing it', function () {
    $query = azohoConsent($this->http, $this->oauth->start($this->connection->id(), 7));

    $outcome = $this->oauth->callback(['state' => $query['state'], 'error' => '<b>access_denied</b>'], 7);

    expect($outcome['error'])->toBe(OAuthException::ACCESS_DENIED)
        ->and($this->fake->calls('POST', '/oauth/v2/token'))->toBe([]);
});

it('exchanges a self-client code without redirect URI', function () {
    $code = $this->fake->issueSelfClientCode(Scopes::required(), 'in');

    $connection = $this->oauth->selfClient($this->connection->id(), 'in', $code);
    $call = $this->fake->calls('POST', '/oauth/v2/token')[0];

    expect($connection->status())->toBe('active')
        ->and($connection->config())->toMatchArray(['data_centre' => 'in', 'accounts_server' => 'https://accounts.zoho.in', 'api_domain' => 'https://www.zohoapis.in'])
        ->and($call->host)->toBe('accounts.zoho.in')
        ->and($call->body)->not->toHaveKey('redirect_uri')
        ->and($connection->configRevision())->toBe($this->connection->configRevision() + 1);
});

it('refuses a self-client code that is expired, used, empty or from another data centre', function (callable $code, string $dc) {
    $e = azohoCatch(fn () => $this->oauth->selfClient($this->connection->id(), $dc, $code($this)));

    expect($e)->toBeInstanceOf(OAuthException::class)
        ->and($e->errorCode)->toBe(OAuthException::CODE_REJECTED)
        ->and(azohoConnections()->get($this->connection->id())->status())->toBe('pending_auth');
})->with([
    'expired' => [function ($t) {
        $code = $t->fake->issueSelfClientCode(Scopes::required());
        $t->fake->advance(121);

        return $code;
    }, 'eu'],
    'used' => [function ($t) {
        $code = $t->fake->issueSelfClientCode(Scopes::required());
        $t->oauth->selfClient(azohoPendingConnection('other')->id(), 'eu', $code);

        return $code;
    }, 'eu'],
    'empty' => [fn () => '  ', 'eu'],
    'other DC' => [fn ($t) => $t->fake->issueSelfClientCode(Scopes::required(), 'eu'), 'us'],
]);

it('leaves the connection in needs_reauth when Zoho grants fewer scopes than required', function () {
    $this->fake->echoScope = true;
    $code = $this->fake->issueSelfClientCode(['ZohoBooks.settings.READ', 'ZohoBooks.invoices.ALL']);

    $connection = $this->oauth->selfClient($this->connection->id(), 'eu', $code);

    expect($connection->status())->toBe('needs_reauth')
        ->and($connection->statusReason())->toBe(OAuthService::SCOPE_REASON)
        ->and(Scopes::missing(['ZohoBooks.settings.READ', 'ZohoBooks.invoices.ALL']))->toContain('ZohoBooks.contacts.CREATE')->not->toContain('ZohoBooks.invoices.UPDATE')
        ->and(Scopes::missing(['ZohoBooks.fullaccess.all']))->toBe([]);
});

it('takes the OAuth client from the environment when the connection has none', function () {
    $connection = azohoConnection('env-client', ['organization_id' => null], 'pending_auth', ['client_type' => 'self']);

    $missing = azohoCatch(fn () => $this->oauth->start($connection->id(), 7));

    putenv('AZOHO_CLIENT_ID=' . FakeZohoBooks::CLIENT_ID);
    putenv('AZOHO_CLIENT_SECRET=' . FakeZohoBooks::CLIENT_SECRET);

    try {
        $active = $this->oauth->selfClient($connection->id(), 'eu', $this->fake->issueSelfClientCode(Scopes::required()));
        $stored = azohoConnections()->credentials($connection->id());
    } finally {
        putenv('AZOHO_CLIENT_ID');
        putenv('AZOHO_CLIENT_SECRET');
    }

    expect($missing)->toBeInstanceOf(AZohoException::class)
        ->and($missing->errorCode)->toBe(OAuthException::CLIENT_MISSING)
        ->and($active->status())->toBe('active')
        ->and($stored)->not->toHaveKeys(['client_id', 'client_secret']);
});

it('reconnects a connection that needs reauth', function () {
    $this->oauth->selfClient($this->connection->id(), 'eu', $this->fake->issueSelfClientCode(Scopes::required()));
    azohoConnections()->transitionStatus($this->connection->id(), 'needs_reauth', 'AZOHO_REAUTH');

    $outcome = $this->oauth->callback(azohoConsent($this->http, $this->oauth->start($this->connection->id(), 7)), 7);
    $connection = azohoConnections()->get($this->connection->id());

    expect($outcome['error'])->toBeNull()
        ->and([$connection->status(), $connection->statusReason()])->toBe(['active', null]);
});

it('checks the connection again after a new grant, so the card no longer shows the check from before it', function () {
    $this->services['manager']->test($this->connection->id(), 'test');
    expect($this->services['manager']->lastCheck($this->connection->id())['checks']['connected'] ?? null)->toBeFalse();

    $this->oauth->callback(azohoConsent($this->http, $this->oauth->start($this->connection->id(), 7)), 7);
    $check = $this->services['manager']->lastCheck($this->connection->id());

    expect($check['status'])->toBe('active')
        ->and($check['checks']['connected'] ?? null)->toBeTrue()
        ->and(azohoConnections()->get($this->connection->id())->status())->toBe('active');
});
