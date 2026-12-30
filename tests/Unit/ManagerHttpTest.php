<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aZoho\aZohoServiceProvider;
use Elcreator\aZoho\Exceptions\ConnectionStateException;
use Elcreator\aZoho\Exceptions\OAuthException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Http\Controllers\ConnectionsController;
use Elcreator\aZoho\Http\Controllers\OAuthCallbackController;
use Elcreator\aZoho\OAuth\Scopes;
use Elcreator\aZoho\Support\EdgeBypass;
use Elcreator\aZoho\Support\ManagerAccess;
use Elcreator\aZoho\Support\Permissions;
use Elcreator\aZoho\Support\SoftEvents;
use Elcreator\aZoho\Testing\Fault;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-07T10:00:00Z');
    $this->http = azohoHttp($this->fake);
    $this->services = azohoServices($this->fake, $this->http);
    azohoConnections()->transitionStatus($GLOBALS['azohoConnectionId'], 'disabled');

    Schema::create('user_attributes', function ($t) {
        $t->increments('id');
        $t->unsignedInteger('internalKey');
        $t->unsignedInteger('role')->default(0);
        $t->unsignedInteger('blocked')->default(0);
    });
    Schema::create('role_permissions', function ($t) {
        $t->increments('id');
        $t->string('permission');
        $t->unsignedInteger('role_id');
    });
    DB::table('user_attributes')->insert([['internalKey' => 7, 'role' => 1, 'blocked' => 0], ['internalKey' => 8, 'role' => 2, 'blocked' => 0], ['internalKey' => 9, 'role' => 1, 'blocked' => 1]]);
    DB::table('role_permissions')->insert([['role_id' => 1, 'permission' => Permissions::MANAGE], ['role_id' => 1, 'permission' => Permissions::VIEW], ['role_id' => 2, 'permission' => Permissions::VIEW]]);

    $this->controller = fn (int $user = 7) => new ConnectionsController($this->services['connections'], $this->services['oauth'], $this->services['organizations'], new ManagerAccess(fn () => $user));
    $this->post = fn (array $body = []) => Request::create('/x', 'POST', $body);
    $this->json = fn ($response) => [$response->getStatusCode(), json_decode($response->getContent(), true)];
});

it('requires azoho_manage from the stored role for every action', function (int $user) {
    [$status, $body] = ($this->json)(($this->controller)($user)->create(($this->post)(['key' => 'shop-x', 'data_centre' => 'eu'])));

    expect($status)->toBe(403)
        ->and($body)->toMatchArray(['ok' => false, 'error' => ConnectionStateException::FORBIDDEN])
        ->and($this->services['connections']->findByKey('shop-x'))->toBeNull();
})->with(['no manager' => 0, 'view only' => 8, 'blocked' => 9, 'unknown user' => 42]);

it('walks the connect steps through the JSON endpoints without ever answering a secret', function () {
    $c = ($this->controller)();

    [$created, $connection] = ($this->json)($c->create(($this->post)(['key' => 'shop-x', 'data_centre' => 'eu', 'client_id' => FakeZohoBooks::CLIENT_ID, 'client_secret' => FakeZohoBooks::CLIENT_SECRET])));
    $id = $connection['connection']['id'];
    [, $start] = ($this->json)($c->oauthStart(($this->post)(['data_centre' => 'eu']), $id));
    [, $scopes] = ($this->json)($c->scopes());
    [, $self] = ($this->json)($c->selfClient(($this->post)(['data_centre' => 'eu', 'code' => $this->fake->issueSelfClientCode(Scopes::required())]), $id));
    [, $list] = ($this->json)($c->organizations($id));
    [, $chosen] = ($this->json)($c->selectOrganization(($this->post)(['organization_id' => FakeZohoBooks::ORGANIZATION_ID]), $id));
    [, $refreshed] = ($this->json)($c->refreshMetadata($id));
    $grant = azohoConnections()->credentials($id);
    [$unconfirmed, $refused] = ($this->json)($c->disconnect(($this->post)(), $id));
    [, $disconnected] = ($this->json)($c->disconnect(($this->post)(['confirm' => '1']), $id));
    $answers = json_encode([$connection, $start, $self, $list, $chosen, $refreshed, $disconnected]);

    expect($created)->toBe(200)
        ->and($connection['connection'])->toMatchArray(['key' => 'shop-x', 'status' => 'pending_auth', 'has_credentials' => true, 'organization_id' => null])
        ->and($start['authorize_url'])->toStartWith('https://accounts.zoho.eu/oauth/v2/auth?')
        ->and($scopes['scopes'])->toBe(Scopes::scopeString())
        ->and($self['connection']['status'])->toBe('active')
        ->and(array_column($list['organizations'], 'organization_id'))->toBe([FakeZohoBooks::ORGANIZATION_ID, FakeZohoBooks::SECOND_ORGANIZATION_ID])
        ->and($chosen)->toMatchArray(['ok' => true, 'metadata_error' => null])
        ->and($chosen['connection'])->toMatchArray(['organization_id' => FakeZohoBooks::ORGANIZATION_ID, 'snapshot_fetched_at' => '2026-12-07T10:00:00+00:00', 'snapshot_unavailable' => ['tax_exemptions']])
        ->and($refreshed['connection']['organization']['time_zone'])->toBe('Europe/Bratislava')
        ->and([$unconfirmed, $refused['error'], $refused['field']])->toBe([422, ConnectionStateException::INVALID, 'confirm'])
        ->and($disconnected)->toMatchArray(['ok' => true, 'revoked' => true])
        ->and($disconnected['connection']['status'])->toBe('disabled')
        ->and($answers)->not->toContain(FakeZohoBooks::CLIENT_SECRET)
        ->and($answers)->not->toContain($grant['refresh_token'])
        ->and($answers)->not->toContain($grant['access_token']);
});

it('answers failures with the error code, the English message and a fitting status', function () {
    $c = ($this->controller)();
    $c->create(($this->post)(['key' => 'taken', 'data_centre' => 'eu']));
    $id = $this->services['connections']->findByKey('taken')->id();
    $active = $this->services['oauth']->selfClient(azohoPendingConnection()->id(), 'eu', $this->fake->issueSelfClientCode(Scopes::required()))->id();
    $this->fake->inject(Fault::serverError(503), 'GET', 'organizations');

    $cases = [
        ($this->json)($c->refreshMetadata('00000000-0000-4000-8000-00000000dead')),
        ($this->json)($c->create(($this->post)(['key' => 'taken', 'data_centre' => 'eu']))),
        ($this->json)($c->selfClient(($this->post)(['data_centre' => 'eu', 'code' => 'nonsense']), $active)),
        ($this->json)($c->oauthStart(($this->post)(), $id)),
        ($this->json)($c->organizations($active)),
    ];

    expect(array_map(fn ($r) => [$r[0], $r[1]['error']], $cases))->toBe([
        [404, ConnectionStateException::NOT_FOUND],
        [409, ConnectionStateException::DUPLICATE_KEY],
        [422, OAuthException::CODE_REJECTED],
        [422, OAuthException::CLIENT_MISSING],
        [502, TransientException::SERVER],
    ])
        ->and($cases[3][1]['message'])->toContain('AZOHO_CLIENT_ID');
});

it('redirects the callback to the fixed module page with the outcome only', function () {
    $connection = azohoPendingConnection();
    $query = azohoConsent($this->http, $this->services['oauth']->start($connection->id(), 7));
    $controller = new OAuthCallbackController($this->services['oauth'], new ManagerAccess(fn () => 0), Container::getInstance()->make(Elcreator\aZoho\Support\SiteUrls::class));
    $module = 'https://shop.example.test/manager/modules/' . md5('aZoho');

    $ok = $controller(Request::create('/azoho/oauth/callback', 'GET', $query + ['redirect' => 'https://evil.example']));
    $replay = $controller(Request::create('/azoho/oauth/callback', 'GET', $query));

    expect($ok->getTargetUrl())->toBe($module . '?oauth=ok#connection/' . $connection->id())
        ->and($ok->headers->get('Cache-Control'))->toContain('no-store')
        ->and($replay->getTargetUrl())->toBe($module . '?oauth=error&code=azoho.oauth.state_consumed');
});

it('reaches the module page from Zoho without Zoho\'s Referer, which the manager would block', function () {
    $connection = azohoPendingConnection();
    $controller = new OAuthCallbackController($this->services['oauth'], new ManagerAccess(fn () => 0), Container::getInstance()->make(Elcreator\aZoho\Support\SiteUrls::class));
    $module = 'https://shop.example.test/manager/modules/' . md5('aZoho');
    $fromZoho = function (array $headers) use ($connection, $controller) {
        $request = Request::create('/azoho/oauth/callback', 'GET', azohoConsent($this->http, $this->services['oauth']->start($connection->id(), 7)));
        $request->headers->add($headers);

        return $controller($request);
    };

    $fetchMeta = $fromZoho(['Sec-Fetch-Site' => 'cross-site']);
    $refererOnly = $fromZoho(['Referer' => 'https://accounts.zoho.eu/']);
    $sameSite = $fromZoho(['Sec-Fetch-Site' => 'same-origin', 'Referer' => 'https://accounts.zoho.eu/']);
    $html = (string) $fetchMeta->getContent();
    $target = $module . '?oauth=ok#connection/' . $connection->id();

    expect([$fetchMeta->getStatusCode(), $refererOnly->getStatusCode(), $sameSite->getStatusCode()])->toBe([200, 200, 302])
        ->and($fetchMeta->headers->has('Location'))->toBeFalse()
        ->and($fetchMeta->headers->get('Cache-Control'))->toContain('no-store')
        ->and($html)->toContain('<meta name="referrer" content="no-referrer">')
        ->toContain('content="0;url=' . htmlspecialchars($target, ENT_QUOTES) . '"')
        ->toContain('location.replace(' . json_encode($target, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ')')
        ->toContain('rel="noreferrer"');
});

it('registers the public callback and the manager routes', function () {
    $app = Container::getInstance();
    $router = new Router(new Dispatcher($app), $app);
    $app->instance('router', $router);
    $app->instance(Router::class, $router);
    Facade::clearResolvedInstances();
    $app->instance('config', new Illuminate\Config\Repository());

    $provider = new aZohoServiceProvider($app);
    $provider->register();
    $provider->boot();
    require azohoPath('routes/manager.php');
    $routes = [];

    foreach ($router->getRoutes()->getRoutes() as $route) {
        $routes[$route->getName()] = [implode('|', $route->methods()), $route->uri(), $route->gatherMiddleware()];
    }

    expect($routes['azoho.oauth.callback'])->toBe(['GET|HEAD', 'azoho/oauth/callback', ['web']])
        ->and(array_map(fn ($r) => $r[0] . ' ' . $r[1], array_diff_key($routes, ['azoho.oauth.callback' => 1])))->toBe([
            'azoho.manager.index' => 'GET|HEAD /',
            'azoho.manager.scopes' => 'GET|HEAD oauth/scopes',
            'azoho.manager.connection_create' => 'POST connections',
            'azoho.manager.oauth_start' => 'POST connections/{id}/oauth/start',
            'azoho.manager.oauth_self_client' => 'POST connections/{id}/oauth/self-client',
            'azoho.manager.organizations' => 'GET|HEAD connections/{id}/organizations',
            'azoho.manager.organization' => 'POST connections/{id}/organization',
            'azoho.manager.metadata_refresh' => 'POST connections/{id}/metadata/refresh',
            'azoho.manager.metadata_enqueue' => 'POST connections/{id}/metadata/enqueue',
            'azoho.manager.order_push' => 'POST orders/{type}/{order}/push',
            'azoho.manager.order_void' => 'POST orders/{type}/{order}/void',
            'azoho.manager.order_accept_difference' => 'POST orders/{type}/{order}/accept-difference',
            'azoho.manager.refund_approve' => 'POST refund-tasks/{task}/approve',
            'azoho.manager.refund_dismiss' => 'POST refund-tasks/{task}/dismiss',
            'azoho.manager.refund_queue' => 'POST connections/{id}/refund-tasks/queue',
            'azoho.manager.disconnect' => 'POST connections/{id}/disconnect',
        ]);
});

it('answers aCloudflare.CollectBypass with the callback path, and stays silent when disabled', function () {
    $app = Container::getInstance();
    $app->instance('events', new Dispatcher($app));
    $app->instance('config', new Illuminate\Config\Repository());
    (new aZohoServiceProvider($app))->register();
    (new aZohoServiceProvider($app))->boot();

    $answers = $app->make('events')->dispatch(SoftEvents::COLLECT_BYPASS, [[]]);

    $off = new Container();
    $off->instance('events', new Dispatcher($off));
    $off->instance('config', new Illuminate\Config\Repository(['cms' => ['settings' => ['aZoho' => ['enabled' => false]]]]));
    (new aZohoServiceProvider($off))->register();
    (new aZohoServiceProvider($off))->boot();

    expect($answers)->toBe([['paths' => ['/azoho/oauth/callback'], 'cookies' => [], 'query_params' => [], 'waf_skip' => true]])
        ->and((new EdgeBypass('/shop/'))()['paths'])->toBe(['/shop/azoho/oauth/callback'])
        ->and($off->make('events')->hasListeners(SoftEvents::COLLECT_BYPASS))->toBeFalse();
});

it('reports a rejected callback with the request IP and survives a failing listener', function () {
    $app = Container::getInstance();
    $app->instance('request', Request::create('/azoho/oauth/callback', 'GET', [], [], [], ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '198.51.100.1']));
    $events = new Dispatcher($app);
    $events->listen(SoftEvents::WEBHOOK_REJECTED, fn () => throw new RuntimeException('listener down'));
    $fired = [];
    $events->listen(SoftEvents::WEBHOOK_REJECTED, function (array $payload) use (&$fired) {
        $fired[] = $payload;
    });
    $app->instance('events', $events);

    $outcome = $this->services['oauth']->callback(['state' => str_repeat('B', 43)]);

    expect($outcome['error'])->toBe(OAuthException::STATE_INVALID)
        ->and($fired)->toHaveCount(1)
        ->and($fired[0])->toMatchArray(['route' => 'azoho/oauth/callback', 'reason' => 'state_invalid', 'ip' => '203.0.113.9'])
        ->and($fired[0]['at'])->toMatch('~^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$~');
});

it('serves the module page the callback lands on to viewers, with the outcome whitelisted', function () {
    azohoPendingConnection('shop-x');

    $json = ['HTTP_ACCEPT' => 'application/json'];
    [$status, $page] = ($this->json)(($this->controller)(8)->index(Request::create('/', 'GET', ['oauth' => 'error', 'code' => 'azoho.oauth.state_expired'], [], [], $json)));
    [, $odd] = ($this->json)(($this->controller)(7)->index(Request::create('/', 'GET', ['oauth' => '<b>', 'code' => '<script>'], [], [], $json)));
    [$anonymous] = ($this->json)(($this->controller)(0)->index(Request::create('/', 'GET', [], [], [], $json)));

    expect($status)->toBe(200)
        ->and($page)->toMatchArray(['ok' => true, 'oauth' => 'error', 'code' => 'azoho.oauth.state_expired', 'may_manage' => false])
        ->and(array_column($page['connections'], 'key'))->toBe(['shop-eu', 'shop-x'])
        ->and($page['data_centres'])->toContain('eu', 'ca')
        ->and([$odd['oauth'], $odd['code'], $odd['may_manage']])->toBe([null, null, true])
        ->and($anonymous)->toBe(403);
});

it('answers the callback with a redirect even when the database fails', function () {
    Schema::drop('azoho_oauth_states');

    $outcome = $this->services['oauth']->callback(['state' => str_repeat('C', 43), 'code' => 'x'], 7);

    expect($outcome)->toBe(['connection_id' => null, 'error' => TransientException::OAUTH])
        ->and(array_column($this->services['logger']->records, 'message'))->toContain('azoho.oauth.callback');
});

it('sends a sign-in aZoho does not know on to aFina\'s callback, which names the outcome on its connection card', function () {
    if (!class_exists(\Elcreator\aFina\Manager\OAuthBounceController::class)) {
        $this->markTestSkipped('This aFina has no public OAuth callback (K74).');
    }

    Container::getInstance()->instance(\Elcreator\aFina\Manager\OAuthBounceController::class, new \Elcreator\aFina\Manager\OAuthBounceController('https://shop.example.test/manager/'));
    $controller = new OAuthCallbackController($this->services['oauth'], new ManagerAccess(fn () => 0), Container::getInstance()->make(Elcreator\aZoho\Support\SiteUrls::class));
    $connection = azohoPendingConnection();

    $unknown = $controller(Request::create('/azoho/oauth/callback', 'GET', ['state' => str_repeat('A', 43), 'code' => 'c', 'accounts-server' => 'https://accounts.zoho.eu']));
    $own = $controller(Request::create('/azoho/oauth/callback', 'GET', azohoConsent($this->http, $this->services['oauth']->start($connection->id(), 7))));

    expect($unknown->getStatusCode())->toBe(200)
        ->and($unknown->getContent())->toContain('https://shop.example.test/manager/modules/' . md5('aFina'))
        ->and($unknown->getContent())->toContain('accounts-server=')
        ->and($unknown->getContent())->not->toContain('azoho.oauth')
        ->and($own->getTargetUrl())->toContain('modules/' . md5('aZoho') . '?oauth=ok');
});

it('reports an unknown state as rejected only when aFina\'s callback does not take it over', function () {
    $fired = &azohoEvents(SoftEvents::WEBHOOK_REJECTED);
    $forwards = class_exists(\Elcreator\aFina\Manager\OAuthBounceController::class);

    if ($forwards) {
        Container::getInstance()->instance(\Elcreator\aFina\Manager\OAuthBounceController::class, new \Elcreator\aFina\Manager\OAuthBounceController('https://shop.example.test/manager/'));
    }

    $controller = new OAuthCallbackController($this->services['oauth'], new ManagerAccess(fn () => 0), Container::getInstance()->make(Elcreator\aZoho\Support\SiteUrls::class));
    $response = $controller(Request::create('/azoho/oauth/callback', 'GET', ['state' => str_repeat('A', 43), 'code' => 'c']));

    expect($response->getStatusCode())->toBe($forwards ? 200 : 302)
        ->and(array_column($fired, 'reason'))->toBe($forwards ? [] : ['state_invalid']);
});

it('still reports an aZoho state that is used, expired or another manager\'s, and does not forward it', function () {
    $fired = &azohoEvents(SoftEvents::WEBHOOK_REJECTED);
    $connection = azohoPendingConnection();
    $callback = function (array $query, int $user) {
        $controller = new OAuthCallbackController($this->services['oauth'], new ManagerAccess(fn () => $user), Container::getInstance()->make(Elcreator\aZoho\Support\SiteUrls::class));

        return $controller(Request::create('/azoho/oauth/callback', 'GET', $query))->getTargetUrl();
    };
    $consent = fn () => azohoConsent($this->http, $this->services['oauth']->start($connection->id(), 7));

    $used = $consent();
    $callback($used, 7);
    $late = $consent();
    DB::table('azoho_oauth_states')->where('state_hash', hash('sha256', $late['state']))->update(['expires_at' => '2020-01-01 00:00:00']);
    $targets = [$callback($used, 7), $callback($late, 7), $callback($consent(), 8)];

    expect(array_column($fired, 'reason'))->toBe(['state_consumed', 'state_expired', 'user_mismatch'])
        ->and($targets)->each->toContain('modules/' . md5('aZoho') . '?oauth=error&code=azoho.oauth.');
});

describe('the module page a person opens', function () {
    beforeEach(function () {
        $this->page = fn (int $user, array $query = [], bool $afina = true, array $server = []) => (new ConnectionsController(
            $this->services['connections'],
            $this->services['oauth'],
            $this->services['organizations'],
            new ManagerAccess(fn () => $user),
            new Elcreator\aZoho\Support\SiteUrls('https://shop.example.test/', 'https://shop.example.test/manager/', $afina),
        ))->index(Request::create('/', 'GET', $query, [], [], $server + ['HTTP_ACCEPT' => 'text/html,application/xhtml+xml']));
        $this->tab = 'https://shop.example.test/manager/modules/' . md5('aFina') . '?tab=connections';
    });

    it('sends a person to aFina\'s Connections tab instead of answering JSON', function () {
        $plain = ($this->page)(8);
        $signedIn = ($this->page)(7, ['oauth' => 'ok']);

        expect($plain->getStatusCode())->toBe(302)
            ->and($plain->headers->get('Location'))->toBe($this->tab)
            ->and($plain->headers->get('Cache-Control'))->toContain('no-store')
            ->and($signedIn->headers->get('Location'))->toBe($this->tab . '&oauth=connected');
    });

    it('lists the connections on a page of its own when aFina\'s manager module is off', function () {
        azohoConnection('shop-x', ['label' => '<script>alert(1)</script>', 'data_centre' => 'eu', 'organization_id' => null], 'pending_auth', []);

        $response = ($this->page)(8, [], false);
        $html = (string) $response->getContent();

        expect($response->getStatusCode())->toBe(200)
            ->and($response->headers->get('Content-Type'))->toContain('text/html')
            ->and($html)->toContain('<table>')->toContain('Test shop')->toContain('Test organization')
            ->and($html)->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
            ->and($html)->not->toContain('<script>')
            ->and($html)->toContain('afina:connection:*')
            ->and($html)->not->toContain('modules/' . md5('aFina'));
    });

    it('shows a failed legacy sign-in on the page, with the way to aFina, instead of losing it in a redirect', function () {
        $known = (string) ($this->page)(7, ['oauth' => 'error', 'code' => 'azoho.oauth.state_expired'])->getContent();
        $unknown = ($this->page)(7, ['oauth' => 'error', 'code' => 'azoho.oauth.nothing_like_this']);
        $forged = (string) ($this->page)(7, ['oauth' => 'error', 'code' => '"><script>'])->getContent();

        expect($unknown->getStatusCode())->toBe(200)
            ->and((string) $unknown->getContent())->toContain('The Zoho sign-in did not complete.')
            ->and($known)->toContain('azoho-error')
            ->and($known)->toContain(htmlspecialchars($this->tab, ENT_QUOTES))
            ->and($forged)->not->toContain('<script>')
            ->and($forged)->toContain('The Zoho sign-in did not complete.');
    });

    it('refuses a manager without azoho_view with a page, not JSON', function () {
        $response = ($this->page)(0);

        expect($response->getStatusCode())->toBe(403)
            ->and((string) $response->getContent())->toContain('azoho_view')
            ->and($response->headers->get('Location'))->toBeNull();
    });

    it('still answers JSON to a script', function () {
        [$status, $body] = ($this->json)(($this->page)(8, [], true, ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ACCEPT' => '*/*']));

        expect($status)->toBe(200)
            ->and($body['connections_screen'])->toBe($this->tab);
    });
});
