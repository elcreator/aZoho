<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Connections\OAuth\Hybrid\HybridOAuthClient;
use Elcreator\aFina\Connections\OAuth\OAuthConnect;
use Elcreator\aFina\Connections\OAuth\GrantVerifyingConnectionSource;
use Elcreator\aFina\Connections\OAuth\OAuthGrant;
use Elcreator\aFina\Connections\OAuth\OAuthStates;
use Elcreator\aFina\Security\Crypt;
use Elcreator\aZoho\Connections\ZohoOAuthConnectionSource;
use Elcreator\aZoho\OAuth\Scopes;
use Elcreator\aZoho\OAuth\ZohoGrant;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Container\Container;

const AZOHO_KERNEL_REDIRECT = 'https://shop.example.test/afina/oauth/callback';

/** Loads hybridauth through aFina's own test loader, only where that loader finds it (it exits otherwise). */
function azohoKernelHybridauth(): bool
{
    if (class_exists(\Hybridauth\Adapter\OAuth2::class)) {
        return true;
    }

    $found = array_filter([(string) getenv('HYBRIDAUTH_PATH_TEST'), AZOHO_AFINA_PATH . '/vendor/elcreator/hybridauth'], static fn (string $d) => $d !== '' && is_dir($d));

    for ($dir = AZOHO_AFINA_PATH, $depth = 0; $found === [] && $depth < 5 && dirname($dir) !== $dir; $depth++) {
        $dir = dirname($dir);
        $found = glob($dir . '/*/vendor/elcreator/hybridauth', GLOB_ONLYDIR) ?: [];
    }

    if ($found === [] || !is_file(AZOHO_AFINA_PATH . '/tests/Support/hybridauth.php')) {
        return false;
    }

    require_once AZOHO_AFINA_PATH . '/tests/Support/hybridauth.php';

    return class_exists(\Hybridauth\Adapter\OAuth2::class);
}

beforeEach(function () {
    if (!interface_exists(GrantVerifyingConnectionSource::class)) {
        $this->markTestSkipped('This aFina has no Connect that picks the token endpoint and verifies the grant (K75).');
    }

    if (!azohoKernelHybridauth()) {
        $this->markTestSkipped('No elcreator/hybridauth found for aFina\'s OAuth client (set HYBRIDAUTH_PATH_TEST).');
    }

    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-07T10:00:00Z');
    // aFina times the grant it stores by Carbon, aZoho by the fake's clock.
    \Carbon\Carbon::setTestNow($this->fake->now());
    // `$this->intercept` sees every request first; a response it returns wins, null leaves the request to the fake.
    $this->intercept = null;
    $this->http = new \Illuminate\Http\Client\Factory();
    $this->http->fake(fn (\Illuminate\Http\Client\Request $request) => $this->intercept === null ? null : ($this->intercept)($request));
    $this->fake->install($this->http);
    $this->http->preventStrayRequests();
    $this->services = azohoServices($this->fake, $this->http);
    $this->manager = $this->services['manager'];
    $this->kernel = new OAuthConnect(azohoConnections(), $this->manager, new OAuthStates(Container::getInstance()->make(Crypt::class)), new HybridOAuthClient($this->http));
    azohoConnections()->transitionStatus($GLOBALS['azohoConnectionId'], 'disabled');
    $this->connection = azohoPendingConnection();
    // The Connect button, Zoho's consent screen and the redirect back; `$back` edits what Zoho sends back.
    $this->connect = function (string $id, ?callable $back = null) {
        $started = $this->kernel->start($id, 7, AZOHO_KERNEL_REDIRECT);
        expect($started->outcome)->toBe(OAuthConnect::REDIRECT);
        $query = azohoConsent($this->http, $started->url);

        return $this->kernel->complete($back === null ? $query : $back($query), 7, AZOHO_KERNEL_REDIRECT);
    };
    $this->tokenHosts = fn () => array_map(fn ($call) => $call->host, $this->fake->calls('POST', '/oauth/v2/token'));
});

it('connects through aFina to active, with Zoho\'s authorize form and the grant where aZoho reads it', function () {
    $started = $this->kernel->start($this->connection->id(), 7, AZOHO_KERNEL_REDIRECT);
    parse_str((string) parse_url($started->url, PHP_URL_QUERY), $authorize);
    $outcome = $this->kernel->complete(azohoConsent($this->http, $started->url), 7, AZOHO_KERNEL_REDIRECT);
    $id = $this->connection->id();
    $stored = azohoConnections()->credentials($id);

    expect(strtok($started->url, '?'))->toBe('https://accounts.zoho.eu/oauth/v2/auth')
        ->and($authorize)->toMatchArray([
            'scope' => Scopes::scopeString(),
            'access_type' => 'offline',
            'prompt' => 'consent',
            'client_id' => FakeZohoBooks::CLIENT_ID,
            'redirect_uri' => AZOHO_KERNEL_REDIRECT,
            'response_type' => 'code',
        ])
        ->and($authorize)->not->toHaveKey('code_challenge')
        ->and([$outcome->outcome, $outcome->status])->toBe([OAuthConnect::CONNECTED, 'active'])
        ->and($this->manager->lastCheck($id)['checks'])->toMatchArray(['connected' => true, 'organization' => false])
        ->and($this->manager->oauthConnected($id))->toBeTrue()
        ->and($stored['refresh_token'] ?? '')->not->toBe('')
        ->and($stored['oauth_token_url'])->toBe('https://accounts.zoho.eu/oauth/v2/token')
        ->and(ZohoGrant::apiDomain($stored))->toBe('https://www.zohoapis.eu')
        ->and(azohoConnections()->get($id)->config()['api_domain'])->toBe('https://www.zohoapis.eu');

    // aZoho's refresh serves the grant aFina stored.
    $this->fake->clearJournal();
    $this->fake->advance(3600);
    $token = $this->services['clients']->tokens($id)->accessToken();

    expect(($this->tokenHosts)())->toBe(['accounts.zoho.eu'])
        ->and(azohoConnections()->credentials($id)['access_token'])->toBe($token)
        ->and(azohoConnections()->credentials($id)['refresh_token'])->toBe($stored['refresh_token']);
});

it('starts a connect: aFina finds accounts-server declared for the token endpoint choice', function () {
    $started = $this->kernel->start($this->connection->id(), 7, AZOHO_KERNEL_REDIRECT);

    expect($this->manager->declaresTokenEndpoint($this->connection, 'accounts-server'))->toBeTrue()
        ->and($started->outcome)->toBe(OAuthConnect::REDIRECT);
});

it('takes the data centre from accounts-server: a login in the US connects a connection set to the EU', function () {
    $outcome = ($this->connect)($this->connection->id(), fn (array $q) => [
        'code' => $this->fake->issueSelfClientCode(Scopes::required(), 'us'),
        'accounts-server' => 'https://accounts.zoho.com',
    ] + $q);
    $connection = azohoConnections()->get($this->connection->id());

    expect($outcome->outcome)->toBe(OAuthConnect::CONNECTED)
        ->and(($this->tokenHosts)())->toBe(['accounts.zoho.com'])
        ->and($connection->config())->toMatchArray([
            'data_centre' => 'us',
            'accounts_server' => 'https://accounts.zoho.com',
            'api_domain' => 'https://www.zohoapis.com',
        ])
        ->and(azohoConnections()->credentials($connection->id())['oauth_token_url'])->toBe('https://accounts.zoho.com/oauth/v2/token');

    $this->fake->clearJournal();
    $this->fake->advance(3600);
    $this->services['clients']->tokens($connection->id())->accessToken();

    expect(($this->tokenHosts)())->toBe(['accounts.zoho.com']);
});

it('refuses an accounts-server off Zoho\'s list before the code goes anywhere', function (string $server) {
    $outcome = ($this->connect)($this->connection->id(), fn (array $q) => ['accounts-server' => $server] + $q);

    expect($outcome->outcome)->toBe(OAuthConnect::TOKEN_ENDPOINT_REFUSED)
        ->and(($this->tokenHosts)())->toBe([])
        ->and(azohoConnections()->get($this->connection->id())->status())->toBe('pending_auth')
        ->and(azohoConnections()->credentials($this->connection->id()))->not->toHaveKey('refresh_token');
})->with(['https://accounts.zoho.evil.com', 'https://accounts.zoho.com.evil.com', 'http://accounts.zoho.com', 'https://accounts.zoho.com:8443']);

it('refuses a grant of another data centre than the chosen organization, keeping the stored grant', function () {
    $connection = azohoConnected($this->services, $this->fake, 'shop-connected');
    $before = azohoConnections()->credentials($connection->id());

    $outcome = ($this->connect)($connection->id(), fn (array $q) => [
        'code' => $this->fake->issueSelfClientCode(Scopes::required(), 'us'),
        'accounts-server' => 'https://accounts.zoho.com',
    ] + $q);
    $after = azohoConnections()->get($connection->id());

    expect([$outcome->outcome, $outcome->detail])->toBe([OAuthConnect::GRANT_REFUSED, 'aZoho::global.oauth_grant_other_data_centre'])
        ->and(azohoConnections()->credentials($connection->id())['refresh_token'])->toBe($before['refresh_token'])
        ->and($after->config())->toMatchArray(['data_centre' => 'eu', 'organization_id' => FakeZohoBooks::ORGANIZATION_ID])
        ->and($after->status())->toBe('active');
});

it('keeps the stored grant when the new login cannot reach the chosen organization', function () {
    $connection = azohoConnected($this->services, $this->fake, 'shop-connected');
    // An organization the fake's login does not list.
    $connection = $this->services['connections']->updateSettings($connection, fn (array $s) => array_replace($s, ['organization_id' => '20000000009']));
    $before = azohoConnections()->credentials($connection->id());

    $outcome = ($this->connect)($connection->id());
    $after = azohoConnections()->get($connection->id());

    expect([$outcome->outcome, $outcome->detail])->toBe([OAuthConnect::GRANT_REFUSED, 'aZoho::global.oauth_grant_organization'])
        ->and(azohoConnections()->credentials($connection->id())['refresh_token'])->toBe($before['refresh_token'])
        ->and($after->config())->toBe($connection->config())
        ->and($after->status())->toBe('active')
        ->and($this->fake->calls('POST', '/oauth/v2/token/revoke'))->toHaveCount(1)
        ->and($this->fake->state()->refreshTokens[$before['refresh_token']]['revoked'] ?? false)->toBeFalse();
});

it('replaces the stored grant when the new login reaches the chosen organization, after asking Zoho with it', function () {
    $connection = azohoConnected($this->services, $this->fake, 'shop-connected');
    $before = azohoConnections()->credentials($connection->id());

    $outcome = ($this->connect)($connection->id());
    $stored = azohoConnections()->credentials($connection->id());
    $listings = array_values(array_filter($this->fake->calls('GET', '/books/v3/organizations'),
        fn ($call) => ($call->headers['authorization'] ?? '') === 'Zoho-oauthtoken ' . FakeZohoBooks::fingerprint($stored['access_token'])));

    expect($outcome->outcome)->toBe(OAuthConnect::CONNECTED)
        ->and($stored['refresh_token'])->not->toBe($before['refresh_token'])
        ->and(azohoConnections()->get($connection->id())->config()['organization_id'])->toBe(FakeZohoBooks::ORGANIZATION_ID)
        ->and($listings)->not->toBe([])
        ->and($listings[0]->host)->toBe('www.zohoapis.eu');
});

it('refuses a grant when the chosen organization changes while Zoho is asked about it', function () {
    $connection = azohoConnected($this->services, $this->fake, 'shop-connected');
    $before = azohoConnections()->credentials($connection->id());
    // A manager picks another organization while verifyGrant() lists the new login's organizations.
    $this->intercept = function ($request) use ($connection) {
        if (str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/organizations') && $this->intercept !== null) {
            $this->intercept = null;
            $this->services['connections']->updateSettings(azohoConnections()->get($connection->id()), fn (array $s) => array_replace($s, ['organization_id' => '20000000009']));
        }

        return null;
    };

    $outcome = ($this->connect)($connection->id());

    expect($outcome->outcome)->toBe(OAuthConnect::CONNECTION_CHANGED)
        ->and($this->fake->calls('GET', '/books/v3/organizations'))->not->toBe([])
        ->and(azohoConnections()->credentials($connection->id()))->toBe($before)
        ->and(azohoConnections()->get($connection->id())->config()['organization_id'])->toBe('20000000009')
        ->and($this->fake->calls('POST', '/oauth/v2/token/revoke'))->toHaveCount(1);
});

it('accepts a grant without asking Zoho when no organization is chosen or the grant is short of scopes', function () {
    $source = ZohoOAuthConnectionSource::make(azohoConnections(), fn () => $this->services['clients']);
    $connected = azohoConnected($this->services, $this->fake, 'shop-connected');
    $claims = ['api_domain' => 'https://www.zohoapis.eu'];

    expect($source->verifyGrant($this->connection, new OAuthGrant('token', 'refresh', claims: $claims), null))->toBeNull()
        ->and($source->verifyGrant($connected, new OAuthGrant('token', 'refresh', scope: 'ZohoBooks.contacts.READ', claims: $claims), null))->toBeNull()
        ->and($this->fake->calls('GET', '/books/v3/organizations'))->toBe([]);
});

it('refuses a grant without a refresh token before asking Zoho, keeping the stored grant', function (bool $organization) {
    $connection = $organization ? azohoConnected($this->services, $this->fake, 'shop-connected') : $this->connection;
    $before = azohoConnections()->credentials($connection->id());
    // Zoho answering the code exchange with an access token only.
    $this->intercept = fn ($request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/oauth/v2/token') && ($request->data()['grant_type'] ?? '') === 'authorization_code'
        ? \Illuminate\Http\Client\Factory::response(['access_token' => 'fake-access-only', 'api_domain' => 'https://www.zohoapis.eu', 'expires_in' => 3600, 'token_type' => 'Bearer'])
        : null;

    $outcome = ($this->connect)($connection->id());

    expect([$outcome->outcome, $outcome->detail])->toBe([OAuthConnect::GRANT_REFUSED, 'aZoho::global.oauth_grant_refresh_token'])
        ->and(azohoConnections()->credentials($connection->id()))->toBe($before)
        ->and($this->fake->calls('GET', '/books/v3/organizations'))->toBe([]);
})->with(['organization chosen' => true, 'no organization yet' => false]);

it('moves a connection out of needs_reauth on a new grant through aFina', function () {
    $connection = azohoConnected($this->services, $this->fake, 'shop-connected');
    azohoConnections()->transitionStatus($connection->id(), 'needs_reauth', 'AZOHO_REAUTH');
    expect($this->manager->test($connection->id())->connection->status())->toBe('needs_reauth');

    \Carbon\Carbon::setTestNow($this->fake->now()->modify('+1 minute'));
    $outcome = ($this->connect)($connection->id());

    expect([$outcome->outcome, $outcome->status])->toBe([OAuthConnect::CONNECTED, 'active'])
        ->and($this->manager->lastCheck($connection->id())['checks'])->toMatchArray(['connected' => true, 'organization' => true]);
});

it('moves a connection out of needs_reauth on a new grant stored in the same second', function () {
    $connection = azohoConnected($this->services, $this->fake, 'shop-connected');
    azohoConnections()->transitionStatus($connection->id(), 'needs_reauth', 'AZOHO_REAUTH');
    expect($this->manager->test($connection->id())->connection->status())->toBe('needs_reauth');

    // The clock stands still: the new grant's issue time equals the needs_reauth time.
    $outcome = ($this->connect)($connection->id());
    $settings = azohoConnections()->get($connection->id())->config();

    expect([$outcome->outcome, $outcome->status])->toBe([OAuthConnect::CONNECTED, 'active'])
        ->and($settings['reauth_answered'] ?? null)->toBeNull();

    // The answer is used up: a later needs_reauth with the same grant stays.
    azohoConnections()->transitionStatus($connection->id(), 'needs_reauth', 'AZOHO_REAUTH');
    expect($this->manager->test($connection->id())->connection->status())->toBe('needs_reauth');
});

it('shows a self-client grant and an adopted aZoho 0.1.7 grant as connected on aFina\'s card', function () {
    $connection = azohoConnected($this->services, $this->fake, 'shop-connected');

    expect($this->manager->oauthConnected($connection->id()))->toBeTrue();

    // The same grant as 0.1.7 stored it.
    $stored = azohoConnections()->credentials($connection->id());
    azohoConnections()->replaceCredentials($connection->id(), azohoConnections()->get($connection->id())->credentialsRevision(), [
        'expires_at' => null, 'oauth_issued_at' => null, 'grant_client' => null, 'oauth_scope' => null, 'oauth_claims' => null,
        'access_token_expires_at' => '2026-12-07T11:00:00+00:00', 'api_domain' => 'https://www.zohoapis.eu', 'granted_scopes' => Scopes::scopeString(),
    ]);
    expect($this->manager->oauthConnected($connection->id()))->toBeFalse();

    $check = $this->manager->test($connection->id());

    expect($check->connection->status())->toBe('active')
        ->and($this->manager->oauthConnected($connection->id()))->toBeTrue()
        ->and(azohoConnections()->credentials($connection->id())['refresh_token'])->toBe($stored['refresh_token']);
});

it('leaves a connection whose OAuth client comes from the environment to aZoho\'s own connect', function () {
    $connection = azohoConnection('shop-env', ['organization_id' => null], 'pending_auth');
    $source = ZohoOAuthConnectionSource::make(azohoConnections(), fn () => $this->services['clients']);
    putenv('AZOHO_CLIENT_ID=' . FakeZohoBooks::CLIENT_ID);
    putenv('AZOHO_CLIENT_SECRET=' . FakeZohoBooks::CLIENT_SECRET);

    try {
        expect($source->oauthProfile($connection))->toBeNull()
            ->and($source->oauthProfile($this->connection))->not->toBeNull();
    } finally {
        putenv('AZOHO_CLIENT_ID');
        putenv('AZOHO_CLIENT_SECRET');
    }

    expect($source->oauthProfile($connection))->not->toBeNull();
});
