<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aZoho\Exceptions\ZohoAuthException;
use Elcreator\aZoho\OAuth\OAuthService;
use Elcreator\aZoho\OAuth\Scopes;
use Elcreator\aZoho\Testing\Fault;
use Elcreator\aZoho\Testing\FakeZohoBooks;

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-07T10:00:00Z');
    $this->http = azohoHttp($this->fake);
    $this->services = azohoServices($this->fake, $this->http);
    $this->oauth = $this->services['oauth'];
    $this->id = $this->oauth->selfClient(azohoPendingConnection()->id(), 'eu', $this->fake->issueSelfClientCode(Scopes::required()))->id();
    $this->grant = azohoConnections()->credentials($this->id);
    $this->fake->clearJournal();
});

it('disables, revokes the refresh token at Zoho and wipes the tokens but keeps the client', function () {
    $result = $this->oauth->disconnect($this->id);
    $connection = azohoConnections()->get($this->id);
    $credentials = azohoConnections()->credentials($this->id);
    $revoke = $this->fake->calls('POST', '/oauth/v2/token/revoke');

    expect($result['revoked'])->toBeTrue()
        ->and([$connection->status(), $connection->statusReason()])->toBe(['disabled', OAuthService::DISCONNECT_REASON])
        ->and($credentials)->toBe(['client_type' => 'server', 'client_id' => FakeZohoBooks::CLIENT_ID, 'client_secret' => FakeZohoBooks::CLIENT_SECRET])
        ->and($revoke)->toHaveCount(1)
        ->and($revoke[0]->host)->toBe('accounts.zoho.eu')
        ->and($revoke[0]->query)->toBe([])
        ->and($revoke[0]->body['token'])->toBe(FakeZohoBooks::MASK)
        ->and($this->fake->state()->refreshTokens[$this->grant['refresh_token']]['revoked'])->toBeTrue();
});

it('forgets the OAuth client too when asked', function () {
    $this->oauth->disconnect($this->id, forgetClient: true);

    expect(azohoConnections()->credentials($this->id))->toBe(['client_type' => 'server'])
        ->and(azohoConnections()->get($this->id)->hasCredentials())->toBeTrue();
});

it('disconnects even when Zoho refuses the revoke, and logs that without the token', function (Fault $fault) {
    $this->fake->inject($fault, 'POST', '/oauth/v2/token/revoke');

    $result = $this->oauth->disconnect($this->id);
    $log = json_encode($this->services['logger']->records);

    expect($result['revoked'])->toBeFalse()
        ->and(azohoConnections()->get($this->id)->status())->toBe('disabled')
        ->and(azohoConnections()->credentials($this->id))->not->toHaveKeys(['refresh_token', 'access_token'])
        ->and(array_column($this->services['logger']->records, 'message'))->toContain('azoho.oauth.revoke_failed')
        ->and($log)->not->toContain($this->grant['refresh_token'])
        ->and($log)->not->toContain(FakeZohoBooks::CLIENT_SECRET);
})->with([
    'server error' => [Fault::serverError(500)],
    'timeout' => [Fault::timeout()],
]);

it('stops minting tokens once disconnected and reports no revoke without a refresh token', function () {
    $tokens = $this->services['clients']->tokens($this->id);
    $tokens->accessToken();
    $this->oauth->disconnect($this->id);
    $this->fake->clearJournal();

    $e = azohoCatch(fn () => $tokens->accessToken());
    $again = $this->oauth->disconnect($this->id);

    expect($e)->toBeInstanceOf(ZohoAuthException::class)
        ->and($e->errorCode)->toBe(ZohoAuthException::NOT_CONNECTED)
        ->and($again['revoked'])->toBeNull()
        ->and($this->fake->calls())->toBe([]);
});

it('connects again after a disconnect', function () {
    $this->oauth->disconnect($this->id);

    $connection = $this->oauth->selfClient($this->id, 'eu', $this->fake->issueSelfClientCode(Scopes::required()));

    expect($connection->status())->toBe('active')
        ->and(azohoConnections()->credentials($this->id))->toHaveKey('refresh_token');
});

it('counts a revoke answered 2xx without a JSON body as done', function () {
    $this->fake->inject(Fault::invalidJson(200), 'POST', '/oauth/v2/token/revoke');

    expect($this->oauth->disconnect($this->id)['revoked'])->toBeTrue()
        ->and($this->fake->state()->refreshTokens[$this->grant['refresh_token']]['revoked'])->toBeTrue();
});
