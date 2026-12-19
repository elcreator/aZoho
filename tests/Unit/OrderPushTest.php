<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Carbon\Carbon;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Jobs\DatabaseTaskQueue;
use Elcreator\aFina\Jobs\JobHandlerRegistry;
use Elcreator\aFina\Jobs\JobId;
use Elcreator\aFina\Jobs\JobStatus;
use Elcreator\aFina\Jobs\JobTable;
use Elcreator\aFina\Jobs\JobWorker;
use Elcreator\aZoho\Http\Controllers\TabActionsController;
use Elcreator\aZoho\Jobs\PushJob;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Orders\OrderSource;
use Elcreator\aZoho\Support\ManagerAccess;
use Elcreator\aZoho\Support\Permissions;
use Elcreator\aZoho\Support\SiteUrls;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Elcreator\aZoho\Testing\Fault;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/../issuers.php';

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $this->services = azohoServices($this->fake, azohoHttp($this->fake));
    $this->connection = azohoConnected($this->services, $this->fake);
    azohoInvoiceMappings($this->connection);
    $this->shop = azohoShop([azohoSimpleOrder()]);
    Schema::create('user_attributes', function ($t) { $t->unsignedInteger('internalKey'); $t->unsignedInteger('role'); $t->unsignedInteger('blocked')->default(0); });
    Schema::create('role_permissions', function ($t) { $t->string('permission'); $t->unsignedInteger('role_id'); });
    DB::table('user_attributes')->insert([['internalKey' => 7, 'role' => 1], ['internalKey' => 8, 'role' => 2]]);
    DB::table('role_permissions')->insert([['role_id' => 1, 'permission' => Permissions::MANAGE], ['role_id' => 2, 'permission' => Permissions::VIEW]]);
    $registry = new JobHandlerRegistry();
    $registry->register(PushJob::TYPE, new PushJob(azohoDelivery($this->services, $this->shop), new Parking()));
    $this->jobs = new DatabaseTaskQueue($registry);
    $this->push = function (string $order = '813', string $type = 'scommerce.order', int $user = 7): array {
        $response = (new TabActionsController($this->services['connections'], new ManagerAccess(fn () => $user), new SiteUrls('https://shop.example.test/', 'https://shop.example.test/manager/', true), $this->jobs))
            ->pushOrder(Request::create('/x', 'POST', [], [], [], ['HTTP_ACCEPT' => 'application/json']), $type, $order, new OrderSource($this->shop), azohoResolvers($this->services)['router'], azohoIssuers($this->services)->claims);

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
    };
    $this->work = fn () => (new JobWorker($registry, new Heartbeat()))->run(10);
    $this->creates = fn (): int => count(array_filter($this->fake->calls('POST'), fn ($call) => $call->path === '/books/v3/invoices'));
});

it('exports an order on request as a draft, without a second invoice next to an event', function () {
    [$status, $body] = ($this->push)();
    ($this->push)();

    expect([$status, $body['ok'], DB::table(JobTable::TABLE)->count()])->toBe([200, true, 1])->and(($this->creates)())->toBe(0);

    ($this->work)();
    $job = $this->jobs->status(new JobId($body['job']));
    ($this->push)();
    ($this->work)();
    $event = azohoDelivery($this->services, $this->shop)->order($this->connection->id(), azohoOrderEvent('OrderCreated'));

    expect($job->state)->toBe(JobStatus::SUCCEEDED)
        ->and($job->result)->toMatchArray(['status' => 'draft', 'trigger' => 'manual'])
        ->and($event->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->creates)())->toBe(1);
});

it('refuses an order of another service at once, naming it, and claims one of Zoho for the person who asked', function () {
    $set = azohoIssuers($this->services);
    $set->registry->register(new AzohoOtherIssuer());
    $this->shop->orders['814'] = azohoSimpleOrder(['localId' => '814', 'reference' => 'DEMO-814']);
    $undecided = ($this->push)();
    $set->rules = ['live' => [['provider' => 'fakturoid']]];
    $refused = ($this->push)();
    azohoMapping(MappingDomains::ROUTE, 'country:CZ', 'shop-new');
    $unrouted = ($this->push)();
    DB::table('afina_mappings')->where('domain', MappingDomains::ROUTE)->delete();
    $jobs = DB::table(JobTable::TABLE)->count();
    $set->rules = ['live' => [['provider' => 'zoho']]];
    $this->jobs->enqueue(PushJob::request($this->shop->orders['814'], $this->connection, 'manager:7'));
    ($this->work)();

    expect([$undecided[0], $refused[0], $unrouted[0], $jobs])->toBe([409, 409, 409, 0])
        ->and($undecided[1]['message'])->toContain('has not chosen yet')
        ->and($refused[1]['message'])->toStartWith('Fakturoid issues the documents of this order')
        ->and($unrouted[1]['message'])->toBe($refused[1]['message'])
        ->and(array_column($this->fake->records('invoices'), 'reference_number'))->toBe(['DEMO-814'])
        ->and($set->issuers->assignment(new OrderIdentity('live', 'scommerce', '814'))->assignedBy)->toBe('manager:7');
});

it('runs the deliveries again that wait for the order', function () {
    ($this->push)();
    ($this->work)();
    // The second one changes nothing, so only the push itself can wake them.
    DB::table('afina_wake_signals')->delete();
    ($this->push)();
    ($this->work)();

    expect(DB::table('afina_wake_signals')->pluck('subject_key')->all())->toContain(Subject::of(['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => '813'])->key());
});

it('makes no invoice for a cancelled order and says why an order stops', function () {
    $this->shop->orders['813'] = azohoSimpleOrder(['status' => 9]);
    $cancelled = ($this->push)()[1]['job'];
    ($this->work)();
    DB::table('afina_mappings')->where('domain', MappingDomains::TAX)->delete();
    $this->shop->orders['813'] = azohoSimpleOrder();
    $unmapped = ($this->push)()[1]['job'];
    ($this->work)();

    expect($this->jobs->status(new JobId($cancelled))->result)->toBe(['skipped' => 'azoho.order.not_exportable', 'order' => '813'])
        ->and($this->jobs->status(new JobId($unmapped))->state)->toBe(JobStatus::DEAD)
        ->and($this->jobs->status(new JobId($unmapped))->lastError)->toStartWith('AZOHO_TAX')
        ->and(($this->creates)())->toBe(0);
});

it('waits for a Zoho limit instead of failing', function () {
    $this->fake->inject(Fault::rateLimited(60), 'POST', '/books/v3/invoices');
    $job = ($this->push)()[1]['job'];
    ($this->work)();

    expect($this->jobs->status(new JobId($job))->state)->toBe(JobStatus::RETRY);

    $this->fake->advance(120);
    Carbon::setTestNow(Carbon::now()->addMinutes(3));
    ($this->work)();
    Carbon::setTestNow();
    expect($this->jobs->status(new JobId($job))->state)->toBe(JobStatus::SUCCEEDED)
        ->and($this->fake->records('invoices'))->toHaveCount(1);
});

it('refuses an unknown order, another source and a manager without azoho_manage', function () {
    expect(($this->push)('999')[0])->toBe(404)
        ->and(($this->push)('813', 'other.order')[1])->toMatchArray(['ok' => false, 'error' => 'azoho.order.not_found'])
        ->and(($this->push)('813', 'scommerce.order', 8)[0])->toBe(403)
        ->and(DB::table(JobTable::TABLE)->count())->toBe(0);
});
