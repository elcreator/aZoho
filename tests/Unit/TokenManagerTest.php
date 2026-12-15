<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Exceptions\ZohoAuthException;
use Elcreator\aZoho\Http\OutcomeMapper;
use Elcreator\aZoho\OAuth\Scopes;
use Elcreator\aZoho\OAuth\TokenManager;
use Elcreator\aZoho\OAuth\ZohoAccounts;
use Elcreator\aZoho\Support\Clock;
use Elcreator\aZoho\Testing\Fault;
use Elcreator\aZoho\Testing\FakeZohoBooks;

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-07T10:00:00Z');
    $this->http = azohoHttp($this->fake);
    $this->services = azohoServices($this->fake, $this->http);
    $pending = azohoPendingConnection();
    $connected = $this->services['oauth']->selfClient($pending->id(), 'eu', $this->fake->issueSelfClientCode(Scopes::required()));
    $this->connection = $this->services['connections']->updateSettings($connected, fn (array $s) => ['organization_id' => FakeZohoBooks::ORGANIZATION_ID, 'organization' => ['organization_id' => FakeZohoBooks::ORGANIZATION_ID, 'name' => 'Example']] + $s);
    $this->id = $this->connection->id();
    $this->fake->clearJournal();
    // A worker process of its own: no token held in memory yet.
    $this->manager = fn () => new TokenManager(azohoConnections(), new ZohoAccounts($this->http, new Clock(fn () => $this->fake->now())), $this->id, azohoPackage(), new Clock(fn () => $this->fake->now()));
    $this->refreshes = fn () => count(array_filter($this->fake->calls('POST', '/oauth/v2/token'), fn ($c) => ($c->body['grant_type'] ?? '') === 'refresh_token'));
});

it('hands out the stored token while it has more than 120 seconds left, without calling Zoho', function () {
    $stored = azohoConnections()->credentials($this->id)['access_token'];
    $this->fake->advance(3600 - 121);

    expect(($this->manager)()->accessToken())->toBe($stored)
        ->and($this->fake->calls())->toBe([]);
});

it('refreshes inside the margin, keeps the refresh token and leaves both revisions alone', function () {
    $before = azohoConnections()->get($this->id);
    $old = azohoConnections()->credentials($this->id);
    $this->fake->advance(3600 - 119);

    $token = ($this->manager)()->accessToken();
    $after = azohoConnections()->get($this->id);
    $stored = azohoConnections()->credentials($this->id);

    expect($token)->not->toBe($old['access_token'])
        ->and($stored['access_token'])->toBe($token)
        ->and($stored['refresh_token'])->toBe($old['refresh_token'])
        ->and($stored['expires_at'])->toBe((string) strtotime('2026-12-07T11:58:01Z'))
        ->and($stored['oauth_issued_at'])->toBe((string) strtotime('2026-12-07T10:58:01Z'))
        ->and(($this->refreshes)())->toBe(1)
        ->and($after->configRevision())->toBe($before->configRevision())
        // A token refresh never makes a manager's open form conflict.
        ->and($after->credentialsRevision())->toBe($before->credentialsRevision());
});

it('refreshes once for 50 concurrent callers on an expired token', function () {
    $this->fake->advance(3601);
    $managers = [];

    // Every "process" has seen the stale token before any of them refreshes.
    for ($i = 0; $i < 50; $i++) {
        $managers[$i] = ($this->manager)();
        (fn () => [$this->token, $this->expiresAt] = ['stale', new DateTimeImmutable('2026-12-07T11:00:00Z')])->call($managers[$i]);
    }

    $tokens = array_map(fn (TokenManager $m) => $m->accessToken(), $managers);

    expect(($this->refreshes)())->toBe(1)
        ->and(array_unique($tokens))->toHaveCount(1)
        ->and($tokens[0])->toBe(azohoConnections()->credentials($this->id)['access_token']);
});

it('skips a stored token on a forced refresh only if it is the refused one', function () {
    $first = ($this->manager)();
    $second = ($this->manager)();
    $refused = $first->accessToken();
    $second->accessToken();

    $renewed = $first->accessToken(true);
    $reused = $second->accessToken(true);

    expect($renewed)->not->toBe($refused)
        ->and($reused)->toBe($renewed)
        ->and(($this->refreshes)())->toBe(1);
});

it('moves the connection to needs_reauth when Zoho refuses the refresh token', function (string $error) {
    $this->fake->refusedRefreshError = $error;
    $this->fake->revokeRefreshTokens()->advance(3601);
    $before = azohoConnections()->get($this->id);

    $e = azohoCatch(fn () => ($this->manager)()->accessToken());
    $after = azohoConnections()->get($this->id);
    $outcome = (new OutcomeMapper())->map($e);

    expect($e)->toBeInstanceOf(ZohoAuthException::class)
        ->and($e->errorCode)->toBe(ZohoAuthException::REAUTH)
        ->and([$after->status(), $after->statusReason()])->toBe(['needs_reauth', TokenManager::REAUTH_REASON])
        ->and($after->configRevision())->toBe($before->configRevision())
        ->and($after->credentialsRevision())->toBe($before->credentialsRevision())
        ->and([$outcome->code, $outcome->waits])->toBe([DeliveryOutcome::INACTIVE, true]);
})->with(['invalid_grant', 'invalid_code']);

it('refuses to mint while the connection is not connected, without calling Zoho', function (string $status) {
    azohoConnections()->transitionStatus($this->id, $status);
    $this->fake->advance(3601);

    $e = azohoCatch(fn () => ($this->manager)()->accessToken());

    expect($e)->toBeInstanceOf(ZohoAuthException::class)
        ->and($e->errorCode)->toBe(ZohoAuthException::NOT_CONNECTED)
        ->and($this->fake->calls())->toBe([])
        ->and(azohoConnections()->get($this->id)->status())->toBe($status);
})->with(['pending_auth', 'needs_reauth', 'paused', 'disabled']);

it('stops handing out a held token once another process disables or disconnects the connection', function (string $status) {
    $manager = ($this->manager)();
    $held = $manager->accessToken();
    azohoConnections()->transitionStatus($this->id, $status);

    $e = azohoCatch(fn () => $manager->accessToken());

    expect($held)->not->toBe('')
        ->and($e)->toBeInstanceOf(ZohoAuthException::class)
        ->and($e->errorCode)->toBe(ZohoAuthException::NOT_CONNECTED)
        ->and($this->fake->calls())->toBe([]);
})->with(['disabled', 'paused', 'needs_reauth']);

it('drops a held token when another process replaced the credentials', function () {
    $manager = ($this->manager)();
    $held = $manager->accessToken();
    $connection = azohoConnections()->get($this->id);
    azohoConnections()->replaceCredentials($this->id, $connection->credentialsRevision(), ['access_token' => 'new-grant-token']);

    expect($held)->not->toBe('new-grant-token')
        ->and($manager->accessToken())->toBe('new-grant-token')
        ->and($this->fake->calls())->toBe([]);
});

it('drops a held token once another worker refreshed it or aFina stored a new grant, though the revision stays', function () {
    $first = ($this->manager)();
    $second = ($this->manager)();
    $held = $first->accessToken();
    $revision = azohoConnections()->get($this->id)->credentialsRevision();

    // Zoho refused the held token to the second worker, which refreshed it.
    $second->accessToken();
    $refreshed = $second->accessToken(true);
    $afterRefresh = $first->accessToken();

    // A reconnect through aFina's Connect, which writes the grant without raising the revision.
    azohoConnections()->replaceOAuthCredentials($this->id, ['access_token' => 'reconnected-token']);

    expect($refreshed)->not->toBe($held)
        ->and($afterRefresh)->toBe($refreshed)
        ->and($first->accessToken())->toBe('reconnected-token')
        ->and(azohoConnections()->get($this->id)->credentialsRevision())->toBe($revision)
        ->and(($this->refreshes)())->toBe(1);
});

it('treats the refresh rate limit, a server error and an unreadable answer as transient', function (callable $arrange, string $code) {
    $arrange($this);
    $this->fake->advance(3601);

    $e = azohoCatch(fn () => ($this->manager)()->accessToken());

    expect($e)->toBeInstanceOf(TransientException::class)
        ->and($e->errorCode)->toBe($code)
        ->and(azohoConnections()->get($this->id)->status())->toBe('active');
})->with([
    'rate limit' => [fn ($t) => $t->fake->refreshLimit = 0, TransientException::OAUTH],
    'server error' => [fn ($t) => $t->fake->inject(Fault::serverError(503), 'POST', '/oauth/v2/token'), TransientException::SERVER],
    'not JSON' => [fn ($t) => $t->fake->inject(Fault::invalidJson(200), 'POST', '/oauth/v2/token'), TransientException::INVALID_RESPONSE],
    'timeout' => [fn ($t) => $t->fake->inject(Fault::timeout(), 'POST', '/oauth/v2/token'), TransientException::TIMEOUT],
]);

it('refreshes on a 401 from Books and sends the request once more', function () {
    $client = $this->services['clients']->forConnection(azohoConnections()->get($this->id));
    $client->get('/contacts');
    $this->fake->expireAccessTokens()->clearJournal();

    expect($client->get('/contacts')->status)->toBe(200)
        ->and(array_map(fn ($c) => [$c->method, $c->path, $c->status], $this->fake->calls()))->toBe([
            ['GET', '/books/v3/contacts', 401],
            ['POST', '/oauth/v2/token', 200],
            ['GET', '/books/v3/contacts', 200],
        ]);
});

it('builds every client through the container bindings', function () {
    $app = Illuminate\Container\Container::getInstance();
    $app->instance(Illuminate\Http\Client\Factory::class, $this->http);
    $app->instance('config', new Illuminate\Config\Repository());
    $app->forgetInstance(Elcreator\aZoho\Http\ThrottleStore::class);
    $app->forgetInstance(Elcreator\aZoho\Http\ZohoClientFactory::class);
    (new Elcreator\aZoho\aZohoServiceProvider($app))->register();

    $clients = $app->make(Elcreator\aZoho\Http\ZohoClientFactory::class);
    $throttle = (fn () => $this->throttle)->call($clients->forConnection(azohoConnections()->get($this->id)));

    expect($throttle)->toBeInstanceOf(Elcreator\aZoho\Http\KernelThrottleStore::class)
        ->and($clients->tokens($this->id))->toBe($clients->tokens($this->id));
});

it('does not flip the shared status when only this process lacks the OAuth client', function () {
    azohoConnections()->replaceCredentials($this->id, azohoConnections()->get($this->id)->credentialsRevision(), ['client_id' => null, 'client_secret' => null]);
    $this->fake->advance(3601);

    $e = azohoCatch(fn () => ($this->manager)()->accessToken());

    expect($e)->toBeInstanceOf(ZohoAuthException::class)
        ->and($e->errorCode)->toBe(ZohoAuthException::NOT_CONNECTED)
        ->and(azohoConnections()->get($this->id)->status())->toBe('active')
        ->and($this->fake->calls())->toBe([]);
});
