<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Jobs\DatabaseTaskQueue;
use Elcreator\aFina\Jobs\JobHandlerRegistry;
use Elcreator\aFina\Jobs\JobStatus;
use Elcreator\aFina\Jobs\JobTable;
use Elcreator\aFina\Jobs\JobWorker;
use Elcreator\aFina\Jobs\TaskQueue;
use Elcreator\aFina\Manager\PackageTabs;
use Elcreator\aFina\Manager\Ui;
use Elcreator\aZoho\aZohoServiceProvider;
use Elcreator\aZoho\Http\Controllers\ConnectionsController;
use Elcreator\aZoho\Http\Controllers\TabActionsController;
use Elcreator\aZoho\Jobs\MetadataJob;
use Elcreator\aZoho\Manager\ZohoTab;
use Elcreator\aZoho\Readiness\ReadinessChecker;
use Elcreator\aZoho\Support\ManagerAccess;
use Elcreator\aZoho\Support\Permissions;
use Elcreator\aZoho\Support\SiteUrls;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Elcreator\aZoho\Testing\Fault;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->app = azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-07T10:00:00Z');
    $this->services = azohoServices($this->fake, azohoHttp($this->fake));
    $this->id = azohoConnected($this->services, $this->fake)->id();

    Schema::create('user_attributes', function ($t) {
        $t->increments('id');
        $t->unsignedInteger('internalKey');
        $t->unsignedInteger('role');
        $t->unsignedInteger('blocked')->default(0);
    });
    Schema::create('role_permissions', function ($t) {
        $t->increments('id');
        $t->string('permission');
        $t->unsignedInteger('role_id');
    });
    DB::table('user_attributes')->insert([['internalKey' => 7, 'role' => 1], ['internalKey' => 8, 'role' => 2]]);
    DB::table('role_permissions')->insert([['role_id' => 1, 'permission' => Permissions::MANAGE], ['role_id' => 1, 'permission' => Permissions::VIEW], ['role_id' => 2, 'permission' => Permissions::VIEW]]);

    $this->registry = new JobHandlerRegistry();
    $this->registry->register(MetadataJob::TYPE, new MetadataJob($this->services['organizations'], $this->services['clients']));
    $this->jobs = new DatabaseTaskQueue($this->registry);
    $this->afina = '/manager/modules/' . md5('aFina');
    $this->html = fn (array $filters = [], int $user = 7) => (new ZohoTab($this->services['connections'], $this->app->make(ReadinessChecker::class), new ManagerAccess(fn () => $user), $this->jobs))
        ->render($filters, new Ui(null, $this->afina, 'csrf-of-the-session', 'zoho', $filters));
    $this->urls = new SiteUrls('https://shop.example.test/', 'https://shop.example.test/manager/', true);
    $this->post = fn (string $id, int $user = 7, string $accept = 'text/html') => (new TabActionsController($this->services['connections'], new ManagerAccess(fn () => $user), $this->urls, $this->jobs))
        ->refreshMetadata(Request::create('/x', 'POST', [], [], [], ['HTTP_ACCEPT' => $accept]), $id);
    $this->work = fn () => (new JobWorker($this->registry, new Heartbeat()))->run(10);
});

it('shows the missing points with links to where they are fixed, without calling Zoho or showing a secret', function () {
    $grant = azohoConnections()->credentials($this->id);

    $html = ($this->html)(['connection' => $this->id]);

    expect($html)->toContain('The invoice export is on and stays on')
        ->toContain(htmlspecialchars("{$this->afina}?tab=mappings&connection={$this->id}"))
        ->toContain('azoho.currency')
        ->toContain('Not confirmed')
        ->not->toContain('aZoho::global')
        ->and($html)->not->toContain($grant['refresh_token'])->not->toContain($grant['access_token'])->not->toContain(FakeZohoBooks::CLIENT_SECRET)
        ->and($this->fake->calls())->toBe([]);

    azohoReadyMappings(azohoConnections()->get($this->id));

    expect(($this->html)(['connection' => $this->id]))->toContain('Everything is in place and the invoice export is on.')->not->toContain('is-bad');
});

it('raises no alarm on a running export for old reference data only', function () {
    azohoReadyMappings(azohoConnections()->get($this->id));
    $this->fake->freeze('2026-12-20T10:00:00Z');
    $on = ($this->html)(['connection' => $this->id]);
    $this->services['connections']->updateSettings(azohoConnections()->get($this->id), static fn (array $s) => ['export_enabled' => false] + $s);

    expect($on)->toContain('Only the reference data from Zoho is old')->not->toContain('af-warn')->toContain('more than 24 hours ago')
        ->and(($this->html)(['connection' => $this->id]))->toContain('af-warn')->toContain('can be switched on when the points to do');
});

it('shows the readiness also when the state of a refresh cannot be read', function () {
    Schema::drop(JobTable::TABLE);

    expect(($this->html)(['connection' => $this->id]))->toContain('Ready to export')->toContain('Example Shop SK');
});

it('leads to the connection form when nothing is connected', function () {
    $id = azohoPendingConnection('fresh')->id();

    expect(($this->html)(['connection' => $id]))->toContain(htmlspecialchars("{$this->afina}?tab=connections&edit={$id}"))
        ->toContain('The invoice export can be switched on when')
        ->not->toContain('metadata/enqueue');
});

it('shows the organization as it was read, what Zoho did not give, and the link into Zoho', function () {
    $html = ($this->html)(['connection' => $this->id]);

    expect($html)->toContain('Example Shop SK')->toContain('SK')->toContain('EUR')->toContain('Europe/Bratislava')->toContain('global')
        ->toContain('2026-12-07 10:00:00 UTC')
        ->toContain('tax_exemptions')
        ->toContain('href="https://books.zoho.eu/app/' . FakeZohoBooks::ORGANIZATION_ID . '"');
});

it('escapes what the shop and Zoho named', function () {
    azohoConnection('evil', ['label' => '<script>alert(1)</script>', 'organization' => ['organization_id' => FakeZohoBooks::ORGANIZATION_ID, 'name' => '<img src=x>']]);

    expect(($this->html)())->toContain('&lt;script&gt;alert(1)')->toContain('&lt;img src=x&gt;')->not->toContain('<script>')->not->toContain('<img');
});

it('narrows to one connection, and says when there is none', function () {
    azohoConnection('shop-cz', ['label' => 'Czech shop', 'organization_id' => '9']);

    expect(substr_count(($this->html)(), '<section'))->toBe(3)
        ->and(substr_count(($this->html)(['connection' => $this->id]), '<section'))->toBe(1)
        ->and(($this->html)(['connection' => 'nothing']))->toContain('There is no Zoho connection yet.')->not->toContain('<section');
});

it('offers the refresh to who may manage only', function () {
    $form = 'action="/manager/modules/' . md5('aZoho') . "/connections/{$this->id}/metadata/enqueue\"";

    expect(($this->html)(['connection' => $this->id]))->toContain($form)->toContain('value="csrf-of-the-session"')
        ->and(($this->html)(['connection' => $this->id], 8))->toContain('Example Shop SK')->not->toContain('<form');
});

it('queues one refresh, shows it waiting, and the worker renews the snapshot', function () {
    $this->fake->freeze('2026-12-09T10:00:00Z');

    $first = ($this->post)($this->id);
    $second = json_decode((string) ($this->post)($this->id, 7, 'application/json')->getContent(), true);
    $calls = $this->fake->calls();
    $waiting = ($this->html)(['connection' => $this->id]);
    ($this->work)();
    $done = ($this->html)(['connection' => $this->id]);

    expect([$first->getStatusCode(), $first->headers->get('Location')])->toBe([303, 'https://shop.example.test' . $this->afina . '?tab=zoho#connection-' . $this->id])
        ->and($second['ok'])->toBeTrue()
        ->and(DB::table(JobTable::TABLE)->count())->toBe(1)
        ->and($calls)->toBe([])
        ->and($waiting)->toContain('A refresh is waiting')
        ->and($done)->toContain('2026-12-09 10:00:00 UTC')->not->toContain('A refresh is waiting')
        ->and(MetadataJob::last($this->jobs, $this->id)->state)->toBe(JobStatus::SUCCEEDED);
});

it('tries a refresh again while Zoho is away, and says so', function () {
    $this->fake->inject(Fault::serverError(503), 'GET', '/books/v3/organizations/*');
    ($this->post)($this->id);
    ($this->work)();

    expect(MetadataJob::last($this->jobs, $this->id)->state)->toBe(JobStatus::RETRY)
        ->and(($this->html)(['connection' => $this->id]))->toContain('will be tried again');
});

it('gives up a refresh only the owner can help, with the reason', function () {
    ($this->post)($this->id);
    azohoConnections()->transitionStatus($this->id, 'paused');
    ($this->work)();

    expect(MetadataJob::last($this->jobs, $this->id)->state)->toBe(JobStatus::DEAD)
        ->and(($this->html)(['connection' => $this->id]))->toContain('The last refresh asked for here failed: This connection is not connected to Zoho right now.');
});

it('refuses a refresh without the permission, of an unknown connection, or before an organization is in use', function () {
    $pending = azohoPendingConnection('fresh')->id();
    $paused = azohoConnection('paused', [], 'paused')->id();
    $none = azohoConnection('none', ['organization_id' => null])->id();
    $answers = [($this->post)($this->id, 8), ($this->post)('00000000-0000-4000-8000-00000000dead'), ($this->post)($pending), ($this->post)($paused), ($this->post)($none)];
    $json = ($this->post)($none, 7, 'application/json');

    expect(array_map(fn ($r) => $r->getStatusCode(), $answers))->toBe([403, 404, 409, 409, 409])
        ->and((string) $answers[0]->getContent())->toContain('You do not have the permission')->toContain('?tab=zoho')
        ->and(json_decode((string) $json->getContent(), true))->toMatchArray(['ok' => false, 'error' => 'azoho.org.not_selected'])
        ->and(DB::table(JobTable::TABLE)->count())->toBe(0);
});

describe('the place of the tab', function () {
    beforeEach(function () {
        $this->boot = function (bool $tabs): void {
            if ($tabs) {
                $this->app->singleton(PackageTabs::class);
            }

            $this->app->singleton(JobHandlerRegistry::class);
            $this->app->singleton(TaskQueue::class, fn () => $this->jobs);
            $provider = new aZohoServiceProvider($this->app);
            $provider->register();
            $provider->boot();
        };
        $this->open = fn (array $query = [], string $accept = 'text/html') => (new ConnectionsController($this->services['connections'], $this->services['oauth'], $this->services['organizations'],
            new ManagerAccess(fn () => 7), $this->urls))->index(Request::create('/', 'GET', $query, [], [], ['HTTP_ACCEPT' => $accept]));
    });

    it('is in aFina\'s module for azoho_view, and the module page leads to it', function () {
        ($this->boot)(true);
        $tab = $this->app->make(PackageTabs::class)->get('zoho');
        $html = ($tab->render)([], new Ui(null, $this->afina, 'x', 'zoho', []));

        expect([$tab->permission, $tab->label, $tab->filters])->toBe([Permissions::VIEW, 'aZoho::global.tab_zoho', ['connection']])
            ->and($html)->toContain('Ready to export')
            ->and($this->app->make(JobHandlerRegistry::class)->has(MetadataJob::TYPE))->toBeTrue()
            ->and(($this->open)()->headers->get('Location'))->toBe('https://shop.example.test' . $this->afina . '?tab=zoho')
            // aFina names the outcome of a sign-in on its Connections tab only.
            ->and(($this->open)(['oauth' => 'ok'])->headers->get('Location'))->toBe('https://shop.example.test' . $this->afina . '?tab=connections&oauth=connected')
            ->and(json_decode((string) ($this->open)([], 'application/json')->getContent(), true)['connections_screen'])->toBe('https://shop.example.test' . $this->afina . '?tab=connections');
    });

    it('is not there on an aFina without package tabs, and the module page leads to the connections', function () {
        ($this->boot)(false);

        expect(ZohoTab::registered())->toBeFalse()
            ->and(($this->open)()->headers->get('Location'))->toBe('https://shop.example.test' . $this->afina . '?tab=connections');
    });

    it('leaves a key another package took alone', function () {
        $this->app->singleton(PackageTabs::class);
        $this->app->make(PackageTabs::class)->register('zoho', 'Other', 'other_view', static fn () => '');
        ($this->boot)(false);

        expect(ZohoTab::registered())->toBeFalse()
            ->and(($this->open)()->headers->get('Location'))->toContain('?tab=connections');
    });
});
