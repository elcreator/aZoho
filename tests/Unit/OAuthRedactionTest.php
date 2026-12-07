<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aZoho\OAuth\Scopes;
use Elcreator\aZoho\Testing\Fault;
use Elcreator\aZoho\Testing\FakeZohoBooks;

it('keeps tokens, grant codes and the client secret out of logs, errors, the journal and settings', function () {
    azohoBoot();
    $fake = FakeZohoBooks::seeded()->freeze('2026-12-07T10:00:00Z');
    $http = azohoHttp($fake);
    $services = azohoServices($fake, $http, ['log' => ['reads' => true]]);
    $oauth = $services['oauth'];
    azohoConnections()->transitionStatus($GLOBALS['azohoConnectionId'], 'disabled');
    $secrets = [FakeZohoBooks::CLIENT_SECRET];
    $errors = [];

    // Server-based connect, organization, Books reads, a refresh after a 401.
    $connection = azohoPendingConnection();
    $query = azohoConsent($http, $oauth->start($connection->id(), 7));
    $secrets[] = $query['code'];
    $secrets[] = $query['state'];
    $oauth->callback($query, 7);
    $grant = azohoConnections()->credentials($connection->id());
    $secrets[] = $grant['refresh_token'];
    $secrets[] = $grant['access_token'];
    $services['organizations']->select($connection->id(), FakeZohoBooks::ORGANIZATION_ID);
    $fake->expireAccessTokens();
    $services['clients']->forConnection(azohoConnections()->get($connection->id()))->get('/contacts');
    $secrets[] = azohoConnections()->credentials($connection->id())['access_token'];

    // Self-client with a refused code, a revoked grant, a failing revoke.
    $self = azohoPendingConnection('shop-self');
    $code = $fake->issueSelfClientCode(Scopes::required(), 'eu');
    $secrets[] = $code;
    $errors[] = azohoCatch(fn () => $oauth->selfClient($self->id(), 'us', $code));
    $fake->revokeRefreshTokens()->advance(3601);
    $errors[] = azohoCatch(fn () => $services['clients']->tokens($connection->id())->accessToken());
    azohoConnections()->transitionStatus($connection->id(), 'active');
    $fake->inject(Fault::serverError(500), 'POST', '/oauth/v2/token/revoke');
    $oauth->disconnect($connection->id());

    $haystack = json_encode([
        $services['logger']->records,
        $fake->toArray()['journal'],
        array_map(fn (Throwable $e) => [$e->getMessage(), $e->context ?? null], $errors),
        azohoConnections()->get($connection->id())->config(),
        azohoConnections()->get($connection->id())->toArray(),
    ], JSON_UNESCAPED_SLASHES);

    expect(count($services['logger']->records))->toBeGreaterThan(5)
        ->and(array_column($services['logger']->records, 'message'))->toContain('azoho.oauth', 'azoho.http', 'azoho.oauth.reauth', 'azoho.oauth.revoke_failed');

    foreach (array_unique($secrets) as $secret) {
        expect($haystack)->not->toContain($secret);
    }
});
