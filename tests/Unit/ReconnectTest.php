<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aZoho\Exceptions\ConnectionStateException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\OAuth\OAuthService;
use Elcreator\aZoho\OAuth\Scopes;
use Elcreator\aZoho\Testing\Fault;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Support\Facades\DB;

/** A new grant on a connection that already has an organization (§7, §8). */
beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-07T10:00:00Z');
    $this->http = azohoHttp($this->fake);
    $this->services = azohoServices($this->fake, $this->http);
    $this->oauth = $this->services['oauth'];
    $this->id = $this->oauth->selfClient(azohoPendingConnection()->id(), 'eu', $this->fake->issueSelfClientCode(Scopes::required()))->id();
    $this->services['organizations']->select($this->id, FakeZohoBooks::SECOND_ORGANIZATION_ID);
    $this->reconnect = fn (string $dc = 'eu', ?array $scopes = null) => $this->oauth->selfClient($this->id, $dc, $this->fake->issueSelfClientCode($scopes ?? Scopes::required(), $dc));
    // As if the organization were one the next login cannot see.
    $this->unreachable = fn () => $this->services['connections']->updateSettings(azohoConnections()->get($this->id), fn (array $s) => array_replace($s, ['organization_id' => '20000000009']));
    $this->documents = fn () => (new ExternalReferenceRepository())->attach(new ReferenceBinding(new ReferenceQuery('zoho', 'zoho.books.invoice', 'scommerce.order', '813', $this->id), '460000000000001'));
    $this->claims = fn () => DB::table('azoho_organization_claims')->pluck('connection_id', 'organization_id')->all();
    $this->fake->clearJournal();
});

it('keeps the organization and its snapshot when the new login lists it', function () {
    $before = azohoConnections()->get($this->id)->config();

    $connection = ($this->reconnect)();
    $listing = $this->fake->calls('GET', '/books/v3/organizations');

    expect($connection->status())->toBe('active')
        ->and($connection->config()['organization_id'])->toBe(FakeZohoBooks::SECOND_ORGANIZATION_ID)
        ->and($connection->config()['organization'])->toBe($before['organization'])
        ->and($connection->config()['org_snapshot'])->toBe($before['org_snapshot'])
        ->and($listing)->toHaveCount(1)
        ->and($listing[0]->headers['authorization'])->toBe('Zoho-oauthtoken ' . FakeZohoBooks::fingerprint(azohoConnections()->credentials($this->id)['access_token']))
        ->and(($this->claims)())->toBe([FakeZohoBooks::SECOND_ORGANIZATION_ID => $this->id]);
});

it('clears an organization the new login cannot reach when the connection has no documents', function () {
    ($this->unreachable)();

    $connection = ($this->reconnect)();

    expect($connection->status())->toBe('active')
        ->and($connection->config()['organization_id'])->toBeNull()
        ->and($connection->config())->not->toHaveKeys(['organization', 'org_snapshot'])
        ->and(($this->claims)())->toBe([]);
});

it('clears the organization when the reconnect moves to another data centre', function () {
    $connection = ($this->reconnect)('us');

    expect($connection->config())->toMatchArray(['data_centre' => 'us', 'api_domain' => 'https://www.zohoapis.com'])
        ->and($connection->config()['organization_id'])->toBeNull()
        ->and($connection->config())->not->toHaveKeys(['organization', 'org_snapshot'])
        ->and($this->fake->calls('GET', '/books/v3/organizations')[0]->host)->toBe('www.zohoapis.com');
});

it('refuses and revokes a grant that cannot reach the organization of existing documents, storing nothing', function (string $case) {
    if ($case === 'unlisted') {
        ($this->unreachable)();
    }

    ($this->documents)();
    $before = azohoConnections()->get($this->id);
    $credentials = azohoConnections()->credentials($this->id);

    $e = azohoCatch(fn () => ($this->reconnect)($case === 'other data centre' ? 'us' : 'eu'));
    $after = azohoConnections()->get($this->id);
    $revoke = $this->fake->calls('POST', '/oauth/v2/token/revoke');

    expect($e)->toBeInstanceOf(ConnectionStateException::class)
        ->and($e->errorCode)->toBe(ConnectionStateException::ORG_UNREACHABLE)
        ->and($e->userMessage())->not->toStartWith('aZoho::')
        ->and($after->config())->toBe($before->config())
        ->and($after->status())->toBe($before->status())
        ->and(azohoConnections()->credentials($this->id))->toBe($credentials)
        ->and($revoke)->toHaveCount(1)
        ->and($this->fake->state()->refreshTokens[$credentials['refresh_token']]['revoked'] ?? false)->toBeFalse();
})->with(['unlisted', 'other data centre']);

it('clears the organization another connection took while this one was disconnected', function () {
    $this->oauth->disconnect($this->id);
    $other = $this->oauth->selfClient(azohoPendingConnection('shop-other')->id(), 'eu', $this->fake->issueSelfClientCode(Scopes::required()))->id();
    $this->services['organizations']->select($other, FakeZohoBooks::SECOND_ORGANIZATION_ID);

    $connection = ($this->reconnect)();

    expect($connection->status())->toBe('active')
        ->and($connection->config()['organization_id'])->toBeNull()
        ->and(($this->claims)())->toBe([FakeZohoBooks::SECOND_ORGANIZATION_ID => $other]);
});

it('refuses the grant when the organization list cannot be read, storing nothing', function () {
    $credentials = azohoConnections()->credentials($this->id);
    $this->fake->inject(Fault::serverError(503), 'GET', 'organizations');

    $e = azohoCatch(fn () => ($this->reconnect)());

    expect($e)->toBeInstanceOf(TransientException::class)
        ->and(azohoConnections()->credentials($this->id))->toBe($credentials)
        ->and(azohoConnections()->get($this->id)->config()['organization_id'])->toBe(FakeZohoBooks::SECOND_ORGANIZATION_ID)
        ->and($this->fake->calls('POST', '/oauth/v2/token/revoke'))->toHaveCount(1);
});

it('stores a grant short of scopes unchecked, waiting in needs_reauth', function () {
    $this->fake->echoScope = true;

    $connection = ($this->reconnect)('eu', ['ZohoBooks.invoices.ALL']);

    expect([$connection->status(), $connection->statusReason()])->toBe(['needs_reauth', OAuthService::SCOPE_REASON])
        ->and($connection->config()['organization_id'])->toBe(FakeZohoBooks::SECOND_ORGANIZATION_ID)
        ->and($this->fake->calls('GET', '/books/v3/organizations'))->toBe([]);
});

it('refuses a grant short of scopes from another data centre when the connection has documents', function () {
    ($this->documents)();
    $this->fake->echoScope = true;
    $before = azohoConnections()->get($this->id)->config();

    $short = azohoCatch(fn () => ($this->reconnect)('us', ['ZohoBooks.invoices.ALL']));
    $unchanged = azohoConnections()->get($this->id)->config();
    $full = ($this->reconnect)();

    expect($short)->toBeInstanceOf(ConnectionStateException::class)
        ->and($short->errorCode)->toBe(ConnectionStateException::ORG_UNREACHABLE)
        ->and($unchanged)->toBe($before)
        ->and($full->status())->toBe('active')
        ->and($full->config()['organization_id'])->toBe(FakeZohoBooks::SECOND_ORGANIZATION_ID)
        ->and(($this->claims)())->toBe([FakeZohoBooks::SECOND_ORGANIZATION_ID => $this->id]);
});

it('clears the organization for a grant short of scopes from another data centre without documents', function () {
    $this->fake->echoScope = true;

    $connection = ($this->reconnect)('us', ['ZohoBooks.invoices.ALL']);

    expect([$connection->status(), $connection->config()['data_centre'], $connection->config()['organization_id']])->toBe(['needs_reauth', 'us', null])
        ->and(($this->claims)())->toBe([]);
});

it('reports the refusal through the OAuth callback as an error code', function () {
    ($this->unreachable)();
    ($this->documents)();
    $credentials = azohoConnections()->credentials($this->id);

    $outcome = $this->oauth->callback(azohoConsent($this->http, $this->oauth->start($this->id, 7)), 7);

    expect($outcome)->toBe(['connection_id' => $this->id, 'error' => ConnectionStateException::ORG_UNREACHABLE])
        ->and(azohoConnections()->credentials($this->id))->toBe($credentials);
});
