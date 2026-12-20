<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\Backoff;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Documents\Issuers\IssuerDecision;
use Elcreator\aFina\Documents\Issuers\IssuerHolding;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Jobs\DatabaseTaskQueue;
use Elcreator\aFina\Jobs\JobHandlerRegistry;
use Elcreator\aFina\Jobs\JobTable;
use Elcreator\aFina\Manager\Ui;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aZoho\Delivery\Consumers;
use Elcreator\aZoho\Delivery\OrdersSubscriber;
use Elcreator\aZoho\Delivery\PaymentsSubscriber;
use Elcreator\aZoho\Delivery\WaitingDeliveries;
use Elcreator\aZoho\Http\Controllers\TabActionsController;
use Elcreator\aZoho\Invoices\InvoiceDocuments;
use Elcreator\aZoho\Jobs\PushJob;
use Elcreator\aZoho\Jobs\StatusJob;
use Elcreator\aZoho\Manager\LogPanel;
use Elcreator\aZoho\Manager\OrdersPanel;
use Elcreator\aZoho\Manager\TasksPanel;
use Elcreator\aZoho\Manager\ZohoTab;
use Elcreator\aZoho\Operations\ZohoOperations;
use Elcreator\aZoho\Orders\OrderSource;
use Elcreator\aZoho\Readiness\ReadinessChecker;
use Elcreator\aZoho\Support\ManagerAccess;
use Elcreator\aZoho\Support\Permissions;
use Elcreator\aZoho\Support\SiteUrls;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/../issuers.php';

beforeEach(function () {
    $this->app = azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $this->services = azohoServices($this->fake, azohoHttp($this->fake));
    $this->connection = azohoConnected($this->services, $this->fake);
    azohoInvoiceMappings($this->connection);
    // The connection every test starts with has no part here.
    azohoConnections()->transitionStatus($GLOBALS['azohoConnectionId'], 'disabled');
    $this->shop = azohoShop([azohoSimpleOrder()]);
    Schema::create('user_attributes', function ($t) { $t->unsignedInteger('internalKey'); $t->unsignedInteger('role'); $t->unsignedInteger('blocked')->default(0); });
    Schema::create('role_permissions', function ($t) { $t->string('permission'); $t->unsignedInteger('role_id'); });
    DB::table('user_attributes')->insert([['internalKey' => 7, 'role' => 1], ['internalKey' => 8, 'role' => 2]]);
    DB::table('role_permissions')->insert([['role_id' => 1, 'permission' => Permissions::MANAGE], ['role_id' => 2, 'permission' => Permissions::VIEW]]);

    $handlers = new JobHandlerRegistry();
    $handlers->register(PushJob::TYPE, new PushJob(azohoDelivery($this->services, $this->shop), new Parking()));
    $handlers->register(StatusJob::TYPE, new StatusJob($this->services['connections'], $poller = azohoPoller($this->services, $this->shop), $this->services['clients']));
    $this->jobs = new DatabaseTaskQueue($handlers);
    $this->afina = '/manager/modules/' . md5('aFina');
    $this->html = fn (array $filters, int $user = 7): string => (new ZohoTab($this->services['connections'], $this->app->make(ReadinessChecker::class), new ManagerAccess(fn () => $user), $this->jobs, $poller,
        new OrdersPanel(new WaitingDeliveries(), new OrderSource($this->shop), azohoIssuers($this->services)->claims, azohoInvoices($this->services, $this->shop)['ledger']), new LogPanel(), new TasksPanel()))->render($filters, new Ui(null, $this->afina, 'csrf-of-the-session', 'zoho', $filters));
    $this->act = function (string $action, string $order = '813', int $user = 7, array $body = ['reason' => 'Checked it'], string $accept = 'application/json', string $type = 'scommerce.order') {
        $controller = new TabActionsController($this->services['connections'], new ManagerAccess(fn () => $user), new SiteUrls('https://shop.example.test/', 'https://shop.example.test/manager/', true), $this->jobs);
        $arguments = [Request::create('/x', 'POST', $body, [], [], ['HTTP_ACCEPT' => $accept]), $type, $order, new OrderSource($this->shop), azohoResolvers($this->services)['router']];

        return match ($action) {
            'void' => $controller->voidOrder(...[...$arguments, new WaitingDeliveries()]),
            'accept-difference' => $controller->acceptDifference(...[...$arguments, azohoAcceptor($this->services, $this->shop)]),
            default => $controller->pushOrder(...[...$arguments, azohoIssuers($this->services)->claims]),
        };
    };
    $this->invoice = fn (string $order = '813', string $trigger = 'on_order') => azohoInvoices($this->services, $this->shop)['exporter']->export($this->shop->orders[$order], $this->connection, $trigger);
    $this->orders = function (int $count): void {
        foreach (range(1, $count) as $n) {
            $this->shop->orders[(string) $n] = azohoSimpleOrder(['localId' => (string) $n, 'reference' => "SK-{$n}"]);
            ($this->invoice)((string) $n);
        }
    };

    // The consumers of the connection over aFina's own outbox and worker.
    $package = ['cancel' => ['draft' => 'void', 'unpaid' => 'void']];
    $this->package = &$package;
    $subscriptions = new SubscriptionRegistry();
    $delivery = fn () => azohoDelivery($this->services, $this->shop, $this->package);
    $subscriptions->register(new OrdersSubscriber($this->connection->id(), $delivery), $this->connection->id(), 'live');
    $subscriptions->register(new PaymentsSubscriber($this->connection->id(), $delivery), $this->connection->id(), 'live');
    $policies = new Minimiser([OrdersSubscriber::consumer($this->connection->id()) => ['mode' => Minimiser::ALLOWLIST, 'allow' => Consumers::ORDERS_ALLOW],
        PaymentsSubscriber::consumer($this->connection->id()) => ['mode' => Minimiser::ALLOWLIST, 'allow' => Consumers::PAYMENTS_ALLOW]]);
    $this->app->instance(Minimiser::class, $this->policies = $policies);
    $this->publish = fn (IntegrationEvent $event) => (new OutboxPublisher($subscriptions, 'eu'))->publish($event);
    $this->deliver = fn () => (new DeliveryWorker($subscriptions, new EventStore(), Backoff::fromConfig([]), new Heartbeat(), 60, 50, minimiser: $policies))->run(20);
    $this->cancel = function (array $order = [], bool $known = true): void {
        $event = azohoOrderEvent();
        $this->shop->orders['813'] = azohoSimpleOrder($order + ['status' => 9]);
        !$known ?: DB::table('afina_source_journal')->insert(['source' => 'scommerce', 'environment' => 'live', 'aggregate_key' => 'order:813', 'revision' => 1, 'mutation_key' => 'scommerce:live:order:813:1',
            'event_id' => $event->event_id, 'fingerprint' => 'f1', 'before' => json_encode(['status' => 3]), 'after' => json_encode(['status' => 9])]);
        ($this->publish)($event);
        ($this->deliver)();
    };
    $this->remote = function (array $values): void {
        $invoices = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'];
        $id = array_key_first($invoices);
        $invoices[$id] = $values + $invoices[$id];
    };
    $this->voids = fn (): int => count(array_filter($this->fake->calls('POST'), fn ($call) => str_ends_with($call->path, '/status/void')));
});

describe('orders', function () {
    it('shows the exported invoices with what is to do, escaped and without calling Zoho', function () {
        ($this->orders)(4);
        $row = fn (string $order) => DB::table(InvoiceDocuments::TABLE)->where('local_id', $order);
        $row('1')->update(['status' => InvoiceDocuments::DELETED]);
        $row('2')->update(['drift_flag' => true, 'drift_note' => InvoiceDocuments::ORDER_CHANGED, 'local_total' => '99.5', 'zoho_number' => '<b>2</b>']);
        $row('3')->update(['drift_flag' => true, 'drift_note' => InvoiceDocuments::EDITED, 'status' => '<i>odd</i>']);
        $this->fake->clearJournal();
        $html = ($this->html)(['view' => 'orders']);
        $cells = explode('<tr', $html);

        expect($html)->not->toContain('aZoho::global')->not->toContain('<b>2')->not->toContain('<i>odd')
            ->and($cells[1])->toContain('<th')
            ->and($cells[2])->toContain('INV-000004')->toContain('Sent')->toContain('123.00 EUR')->toContain('Seen 2026-12-10 10:00:00 UTC')->toContain('/orders/scommerce.order/4/push"')
                ->toContain('#/invoices/')->toContain(htmlspecialchars('?tab=deliveries&order=4'))->not->toContain('Check the invoice')
            ->and($cells[3])->toContain('&lt;i&gt;odd')->toContain('The total was changed in Zoho')
            ->and($cells[4])->toContain('&lt;b&gt;2')->toContain('The order changed and its invoice did not follow: invoice 123.00 EUR, order 99.50 EUR')->toContain('Open in Zoho')
            ->and($cells[5])->toContain('The invoice was deleted in Zoho')->not->toContain('<form')
            ->and($this->fake->calls())->toBe([]);
    });

    it('filters by status and difference, pages, and takes no nonsense for a filter', function () {
        ($this->orders)(22);
        DB::table(InvoiceDocuments::TABLE)->where('local_id', '5')->update(['status' => 'void']);
        DB::table(InvoiceDocuments::TABLE)->where('local_id', '6')->update(['drift_flag' => true]);
        $rows = fn (array $filters): int => max(0, substr_count(($this->html)($filters + ['view' => 'orders']), '<tr') - 1);
        $first = ($this->html)(['view' => 'orders']);

        expect($rows([]))->toBe(20)
            ->and($first)->toContain('Next')->not->toContain('Previous')
            ->and($rows(['page' => '2']))->toBe(2)
            ->and(($this->html)(['view' => 'orders', 'page' => '2']))->toContain('Previous')->not->toContain('Next')
            ->and($rows(['page' => '-1; drop']))->toBe(20)
            ->and($rows(['status' => 'void']))->toBe(1)
            ->and($rows(['status' => 'differs']))->toBe(1)
            ->and($rows(['status' => "x' or 1"]))->toBe(20)
            ->and(($this->html)(['view' => 'orders', 'status' => 'overdue']))->toContain('Nothing found.');
    });

    it('asks the database as often for a full page as for one row', function () {
        ($this->orders)(1);
        $count = function (): int {
            DB::connection()->flushQueryLog();
            DB::connection()->enableQueryLog();
            ($this->html)(['view' => 'orders']);

            return count(DB::connection()->getQueryLog());
        };
        $one = $count();
        ($this->orders)(20);

        expect($count())->toBe($one);
    });

    it('lists one connection at a time, and finds an order in all of them', function () {
        ($this->invoice)();
        $other = azohoConnection('shop-cz', ['label' => 'Czech shop', 'organization_id' => '9'])->id();
        $mine = (array) DB::table(InvoiceDocuments::TABLE)->first();
        DB::table(InvoiceDocuments::TABLE)->insert(['id' => null, 'connection_id' => $other, 'zoho_number' => 'CZ-1'] + $mine);

        expect(($this->html)(['view' => 'orders', 'connection' => $other]))->toContain('CZ-1')->not->toContain('INV-000001')
            ->and(($this->html)(['view' => 'orders', 'connection' => $this->connection->id()]))->toContain('INV-000001')->not->toContain('CZ-1')
            ->and(($this->html)(['q' => '813']))->toContain('CZ-1')->toContain('INV-000001')
            ->and(($this->html)(['q' => '81']))->not->toContain('INV-000001')->toContain('The shop has no order 81');
    });

    it('offers the export of an order without an invoice, and shows that it waits', function () {
        $before = ($this->html)(['q' => '813']);
        $response = ($this->act)('push', accept: 'text/html');
        $after = ($this->html)(['q' => '813']);

        expect($before)->toContain('aZoho knows no Zoho invoice of order 813')->toContain('action="/manager/modules/' . md5('aZoho') . '/orders/scommerce.order/813/push"')->toContain('csrf-of-the-session')
            ->and($response->getStatusCode())->toBe(303)
            ->and($response->headers->get('Location'))->toBe('https://shop.example.test' . $this->afina . '?tab=zoho&view=orders&q=813')
            ->and($after)->toContain('An export is waiting or running')->not->toContain('/push"')
            ->and(($this->html)(['q' => '813'], 8))->not->toContain('method="post"');
    });

    it('names the other service that has an order, without offering its export', function () {
        $set = azohoIssuers($this->services);
        $set->registry->register($other = new AzohoOtherIssuer());
        $undecided = ($this->html)(['q' => '813']);
        $set->issuers->assign(new OrderIdentity('live', 'scommerce', '813'), 'fakturoid', 'manager:7', 'theirs');
        $foreign = ($this->html)(['q' => '813']);
        $set->issuers->assign(new OrderIdentity('live', 'scommerce', '813'), IssuerDecision::NOBODY, 'manager:7', 'nobody');
        $nobody = ($this->html)(['q' => '813']);

        expect($undecided)->toContain('has not chosen yet which service')->toContain('/push"')
            ->and($foreign)->toContain('Fakturoid issues the documents of this order')->not->toContain('/push"')
            ->and($nobody)->toContain('no service issues documents for this order')->not->toContain('/push"');

        // An invoice Zoho has of an order another service got, too: it stays visible and closable, but is not exported again.
        $set->issuers->assign(new OrderIdentity('live', 'scommerce', '813'), 'zoho', 'manager:7', 'ours');
        ($this->invoice)();
        $mine = ($this->html)(['view' => 'orders']);
        $other->holdings['813'] = IssuerHolding::document('f-1');
        DB::table('afina_document_issuers')->delete();
        $set->issuers->claim($this->shop->orders['813'], 'fakturoid', 'f-1');
        $set->issuers->assign(new OrderIdentity('live', 'scommerce', '813'), 'fakturoid', 'manager:7', 'theirs');
        $both = ($this->html)(['view' => 'orders']);
        DB::table(InvoiceDocuments::TABLE)->update(['status' => InvoiceDocuments::VOID]);

        expect($mine)->toContain('/push"')->not->toContain('Fakturoid')
            ->and($both)->toContain('This invoice is still in Zoho Books')->not->toContain('/push"')
            ->and(($this->html)(['view' => 'orders']))->toContain('Fakturoid issues the documents of this order.')->not->toContain('still in Zoho Books');
    });

    it('names the reason an order without an invoice waits for', function () {
        DB::table('afina_mappings')->where('domain', 'azoho.tax')->delete();
        ($this->publish)(azohoCapture(payload: ['ledger_kind' => 'final', 'fees' => []]));
        ($this->deliver)();
        $html = ($this->html)(['q' => '813']);

        expect(DB::table('afina_deliveries')->value('status'))->toBe(DeliveryStatus::PARKED)
            ->and($html)->toContain('Waits for you')->toContain('<code>AZOHO_TAX_')->toContain('delivery=' . DB::table('afina_deliveries')->value('id'))->not->toContain('without a code');

        // Without knowing the id.
        $list = ($this->html)(['view' => 'orders']);
        expect($list)->toContain('payments and refunds that wait: 1')->not->toContain('order changes that')->not->toContain('aZoho::global')
            ->toContain(htmlspecialchars('?' . http_build_query(['tab' => 'deliveries', 'consumer' => PaymentsSubscriber::consumer($this->connection->id()), 'status' => 'parked'])));

        // A site that hides the payload: the parked delivery still names its order.
        $this->app->instance(Minimiser::class, new Minimiser());
        expect(($this->html)(['q' => '813']))->toContain('<code>AZOHO_TAX_');
        // One that failed for good names it in the payload only.
        DB::table('afina_deliveries')->update(['status' => 'dead', 'park_code' => null, 'wake_on' => null, 'error_code' => 'AZOHO_INVOICE_COST_MISMATCH']);
        $hidden = ($this->html)(['q' => '813']);
        $this->app->instance(Minimiser::class, $this->policies);
        expect($hidden)->not->toContain('AZOHO_INVOICE')->and(($this->html)(['q' => '813']))->toContain('<code>AZOHO_INVOICE_COST_MISMATCH');
    });

    it('never shows the text of a failure', function () {
        ($this->invoice)();
        ($this->publish)(azohoOrderEvent());
        DB::table('afina_deliveries')->update(['status' => 'dead', 'last_error' => 'Foo: jane@example.test said <no>', 'error_code' => null, 'remedy' => 'jane@example.test']);

        expect(($this->html)(['view' => 'orders']))->toContain('Failed')->toContain('It stopped without a code')->not->toContain('jane');
    });

    it('promises no retry of a delivery that failed for good', function () {
        ($this->invoice)();
        ($this->publish)(azohoOrderEvent());
        $of = function (string $status, string $code) {
            DB::table('afina_deliveries')->update(['status' => $status, 'error_code' => $code, 'park_code' => $status === 'parked' ? $code : null]);

            return ($this->html)(['view' => 'orders']);
        };

        expect($of('dead', 'AZOHO_ZOHO_UNKNOWN'))->toContain('an error aZoho does not know yet. Check the details of the error. aZoho does not try it again by itself.')->not->toContain('tries again')
            ->and($of('dead', 'AZOHO_COUNTRY_UNMAPPED'))->toContain('Add an azoho.country mapping for it.')->not->toContain('runs again after that')
            ->and($of('parked', 'AZOHO_COUNTRY_UNMAPPED'))->toContain('the export runs again after that')->not->toContain('does not try it again');
    });

    it('has a text without a promise for every failure whose text makes one', function () {
        $texts = require dirname(__DIR__, 2) . '/lang/en/global.php';
        $stopped = array_filter($texts, fn (string $key) => str_starts_with($key, 'stopped_'), ARRAY_FILTER_USE_KEY);
        $promise = '/aZoho (tries|sends again|looks|checks Zoho)|after that|resume|goes on|by itself|this closes|closes this|continues|wait(s)? until/';

        foreach ($texts as $key => $text) {
            if (str_starts_with($key, 'error_')) {
                expect($stopped[str_replace('error_', 'stopped_', $key)] ?? $text)->not->toMatch($promise);
            }
        }

        expect($stopped)->not->toBe([])->and(array_diff_key(array_combine(array_map(fn ($key) => str_replace('stopped_', 'error_', $key), array_keys($stopped)), $stopped), $texts))->toBe([]);
    });

    it('marks the orders that need somebody and keeps the export button quiet', function () {
        ($this->orders)(2);
        DB::table(InvoiceDocuments::TABLE)->where('local_id', '1')->update(['drift_flag' => true]);
        $rows = explode('<tr', ($this->html)(['view' => 'orders']));

        expect($rows[2])->not->toContain('azoho-needs')->toContain('<button type="submit" class="af-btn is-plain">Export again')
            ->and($rows[3])->toContain('azoho-needs')->toContain('<button type="submit" class="af-btn is-plain">Export again');
    });

    it('names the column of every cell, also where the rows become blocks', function () {
        ($this->orders)(1);
        $html = ($this->html)(['view' => 'orders']);

        expect($html)->toContain('<th scope="col" role="columnheader">Zoho invoice</th>')->toContain('<td role="cell" data-label="Zoho invoice">')->toContain('role="table"')
            ->toContain('@media (max-width')->and(substr_count($html, '<style>'))->toBe(1);
    });

    it('offers no page behind the last one, and says where older records are', function () {
        $of = fn (int $page, bool $more) => (function () use ($page, $more) {
            return self::pager($page, $more, new Ui(null, '/x', '', 'zoho', [])) . '|' . self::page(['page' => '9999']);
        })->bindTo(null, OrdersPanel::class)();

        expect($of(499, true))->toContain('page=500')->toContain('Next')->not->toContain('The list ends here')
            ->and($of(500, true))->toContain('Previous')->toContain('The list ends here. Find older records with the filter.')->not->toContain('Next')->toContain('|500')
            ->and($of(500, false))->not->toContain('The list ends here');
    });

    it('shows which connection is chosen', function () {
        $other = azohoConnection('shop-cz', ['label' => 'Czech shop'])->id();

        expect(($this->html)(['view' => 'orders', 'connection' => $other]))->toContain('<strong class="azoho-chosen" aria-current="true">Czech shop (shop-cz)</strong>')
            ->toContain(htmlspecialchars('&connection=' . $this->connection->id()))->not->toContain('>Czech shop (shop-cz)</a>');
    });

    it('counts the waiting deliveries without reading the settled ones', function () {
        ($this->publish)(azohoOrderEvent());
        $row = (array) DB::table('afina_deliveries')->first();
        $event = (array) DB::table('afina_events')->first();

        foreach (range(1, 101) as $n) {
            DB::table('afina_events')->insert(['event_id' => "e{$n}", 'stream_seq' => 1000 + $n, 'aggregate_seq' => 1000 + $n] + $event);
            DB::table('afina_deliveries')->insert(['id' => "d{$n}", 'event_id' => "e{$n}", 'status' => $n === 101 ? 'succeeded' : 'dead'] + $row);
        }

        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();
        $exact = ($this->html)(['view' => 'orders']);
        $read = array_filter(DB::connection()->getQueryLog(), fn (array $query) => str_contains($query['query'], 'afina_deliveries') && !str_contains($query['query'], '"status" in'));
        DB::table('afina_deliveries')->where('status', 'succeeded')->update(['status' => 'dead']);

        expect($exact)->toContain('order changes that failed: 100<')->and($read)->toBe([])
            ->and(($this->html)(['view' => 'orders']))->toContain('order changes that failed: 100+');
    });
});

describe('the void of a cancelled order', function () {
    it('goes through the waiting cancellation, once and only when nothing was paid', function () {
        ($this->invoice)();
        ($this->remote)(['balance' => 100.0, 'payment_made' => 23.0, 'status' => 'partially_paid']);
        ($this->cancel)();
        $html = ($this->html)(['view' => 'orders']);
        $paid = ($this->act)('void');
        ($this->deliver)();
        $refused = ($this->voids)();
        $waits = DB::table('afina_deliveries')->first(['status', 'park_code']);
        ($this->remote)(['balance' => 123.0, 'payment_made' => 0, 'status' => 'sent']);
        $again = ($this->act)('void', accept: 'text/html');
        $queued = ($this->voids)();
        ($this->deliver)();
        ($this->deliver)();

        expect($html)->toContain('<code>AZOHO_POLICY_CANCEL_WITH_PAYMENTS</code>')->toContain('/orders/scommerce.order/813/void"')->toContain('name="reason" required')
            ->and($paid->getStatusCode())->toBe(200)
            ->and([$refused, $waits->status, strtoupper($waits->park_code)])->toBe([0, 'parked', 'AZOHO_POLICY_CANCEL_WITH_PAYMENTS'])
            ->and([$again->getStatusCode(), $queued])->toBe([303, 0])
            ->and(($this->voids)())->toBe(1)
            ->and(DB::table('afina_operations')->where('target', 'invoice.void')->count())->toBe(1)
            ->and(DB::table('afina_deliveries')->value('status'))->toBe('succeeded')
            ->and(DB::table(InvoiceDocuments::TABLE)->value('voiding_until'))->not->toBeNull()
            ->and(DB::table('afina_delivery_actions')->pluck('actor_id', 'action')->all())->toBe(['retry_now' => 'manager:7'])
            ->and(DB::table('afina_delivery_actions')->value('reason'))->toBe('Checked it')
            ->and(($this->html)(['view' => 'orders']))->not->toContain('/void"');
    });

    it('says that another try is due, offers no second one meanwhile, and then when it ran', function () {
        ($this->invoice)();
        $this->package = ['cancel' => ['unpaid' => 'manual']];
        ($this->cancel)();
        $before = ($this->html)(['view' => 'orders']);
        ($this->act)('void');
        $due = ($this->html)(['view' => 'orders']);
        ($this->deliver)();
        $after = ($this->html)(['view' => 'orders']);

        expect($before)->toContain('/void"')->toContain('azoho-needs"')->not->toContain('Another try')
            ->and($due)->toContain('Another try to void the invoice is due')->toContain('Reload the page')->not->toContain('/void"')->not->toContain('Waits for you')->not->toContain('azoho-needs"')
            ->and($after)->toContain('/void"')->toContain('AZOHO_POLICY_CANCEL_MANUAL')->toMatch('/Last tried 20[0-9 :-]+ UTC/');
    });

    it('is not offered, and neither is an export, over a connection that takes no orders', function (Closure $stop) {
        ($this->invoice)();
        $this->package = ['cancel' => ['unpaid' => 'manual']];
        ($this->cancel)();
        ($this->act)('push');
        DB::table(JobTable::TABLE)->where('job_type', PushJob::TYPE)->update(['status' => 'dead', 'active_key' => null, 'last_error' => 'AZOHO_TAX_UNMAPPED: x']);
        $this->shop->orders['900'] = azohoSimpleOrder(['localId' => '900', 'reference' => 'SK-900']);
        $orders = ['view' => 'orders', 'connection' => $this->connection->id()];
        $offered = fn (array $filters): array => preg_match_all('~/(\d+/(?:void|push))"~', ($this->html)($filters), $m) ? $m[1] : [];
        $all = fn (): array => array_map($offered, [$orders, ['view' => 'orders', 'q' => '900'], ['view' => 'tasks']]);
        $before = $all();
        $stop($this->services['connections'], $this->connection);

        expect($before)->toBe([['813/push', '813/void'], ['900/push'], ['813/push']])
            ->and($all())->toBe([[], [], []])
            ->and(($this->html)($orders))->toContain('AZOHO_POLICY_CANCEL_MANUAL')
            ->and(($this->act)('void')->getStatusCode())->not->toBe(200);
    })->with([
        'export switched off' => [fn ($connections, $connection) => $connections->updateSettings($connection, static fn (array $s) => ['export_enabled' => false] + $s)],
        'not active' => [fn ($connections, $connection) => azohoConnections()->transitionStatus($connection->id(), 'degraded')],
    ]);

    it('does not override the settings or an unconfirmed cancellation', function (array $cancel, bool $known, string $code) {
        ($this->invoice)();
        $this->package = ['cancel' => $cancel];
        ($this->cancel)([], $known);
        ($this->act)('void');
        ($this->deliver)();

        expect(($this->voids)())->toBe(0)
            ->and(strtolower(DB::table('afina_deliveries')->value('park_code')))->toBe($code);
    })->with(['manual' => [['unpaid' => 'manual'], true, 'azoho_policy_cancel_manual'], 'unconfirmed' => [[], false, 'azoho_policy_cancel_unconfirmed']]);

    it('is refused without the permission, a reason, a cancelled order or a waiting cancellation', function () {
        ($this->invoice)();
        $status = fn (...$arguments) => [($response = ($this->act)('void', ...$arguments))->getStatusCode(), json_decode((string) $response->getContent(), true)['error']];
        $open = $status();
        $this->shop->orders['813'] = azohoSimpleOrder(['status' => 9]);
        $idle = $status();
        $this->package = ['cancel' => ['unpaid' => 'manual']];
        ($this->cancel)();
        $next = DB::table('afina_deliveries')->value('next_at');
        $refused = [$status(user: 8), $status(body: []), $status(body: ['reason' => ['x']]), $status(order: '999'), $status(type: 'other.order')];
        $view = ($this->html)(['view' => 'orders'], 8);
        // Another reason than its cancellation.
        DB::table('afina_deliveries')->update(['park_code' => 'AZOHO_INVOICE_COST_MISMATCH']);
        $other = [$status(), ($this->html)(['view' => 'orders'])];
        // One that failed for good is redelivered in aFina.
        DB::table('afina_deliveries')->update(['park_code' => 'AZOHO_POLICY_CANCEL_MANUAL', 'status' => 'dead', 'error_code' => 'PARKED_EXPIRED']);
        $dead = [$status(), ($this->html)(['view' => 'orders'])];
        DB::table('afina_deliveries')->update(['status' => 'parked']);
        $this->shop->orders['813'] = azohoSimpleOrder(['status' => 3]);

        expect($open)->toBe([409, 'azoho.order.void_not_waiting'])
            ->and($idle)->toBe([409, 'azoho.order.void_not_waiting'])
            ->and($refused)->toBe([[403, 'azoho.access.forbidden'], [422, 'azoho.order.reason_missing'], [422, 'azoho.order.reason_missing'], [404, 'azoho.order.not_found'], [404, 'azoho.order.not_found']])
            ->and($status())->toBe([409, 'azoho.order.void_not_waiting'])
            ->and($other[0])->toBe([409, 'azoho.order.void_not_waiting'])
            ->and($other[1])->toContain('AZOHO_INVOICE_COST_MISMATCH')->not->toContain('/void"')
            ->and($dead[0])->toBe([409, 'azoho.order.void_not_waiting'])
            ->and($dead[1])->toContain('Failed')->toContain('AZOHO_POLICY_CANCEL_MANUAL')->not->toContain('/void"')
            ->and($view)->toContain('AZOHO_POLICY_CANCEL_MANUAL')->not->toContain('method="post"')
            ->and(DB::table('afina_deliveries')->value('next_at'))->toBe($next)
            ->and(DB::table('afina_delivery_actions')->count())->toBe(0)
            ->and(($this->voids)())->toBe(0);
    });
});

describe('accepting a difference', function () {
    beforeEach(function () {
        // As the status check stores a total somebody raised in Zoho.
        $this->differ = function (): void {
            ($this->invoice)();
            ($this->remote)(['total' => 133.0, 'balance' => 133.0]);
            $this->fake->advance(600);
            DB::table(InvoiceDocuments::TABLE)->update(['total' => '133', 'exported_total' => '123', 'drift_amount' => '10', 'drift_flag' => true, 'drift_note' => InvoiceDocuments::EDITED]);
        };
        $this->form = ['invoice_total' => '133.0000', 'order_total' => '123.0000', 'reason' => 'Agreed <b>by phone</b>'];
        $this->list = fn (string $status = '', int $user = 7): string => ($this->html)(['view' => 'orders', 'status' => $status], $user);
    });

    it('takes the order off what needs somebody, and says who accepted it, when and why', function () {
        ($this->differ)();
        $before = ($this->list)();
        $count = substr_count($before, '<tr');
        $response = ($this->act)('accept-difference', body: $this->form);
        $this->fake->clearJournal();
        $after = ($this->list)();

        expect($before)->toContain('class="azoho-needs"')->toContain('The total was changed in Zoho')->toContain('/orders/scommerce.order/813/accept-difference"')
                ->toContain('name="invoice_total" value="133')->toContain('name="order_total" value="123')->toContain('name="_token" value="csrf-of-the-session"')
            ->and($response->getStatusCode())->toBe(200)
            ->and(json_decode((string) $response->getContent(), true))->toBe(['ok' => true, 'accepted' => 1])
            ->and($after)->not->toContain('class="azoho-needs"')->not->toContain('The total was changed in Zoho')->not->toContain('accept-difference')->not->toContain('aZoho::global')
                ->toContain('Difference accepted')->toContain('Invoice 133.00 EUR, order 123.00 EUR, accepted by manager 7 on 2026-12-10 10:10:00 UTC.')->toContain('Agreed &lt;b&gt;by phone')
            ->and($this->fake->calls())->toBe([])
            ->and(substr_count(($this->list)('differs'), '<tr'))->toBe(0)
            ->and(substr_count(($this->list)('differs_accepted'), '<tr'))->toBe($count);
    });

    it('sends a person back to the order, and says so when it was refused', function () {
        ($this->differ)();
        $done = ($this->act)('accept-difference', body: $this->form, accept: 'text/html');
        $again = ($this->act)('accept-difference', body: ['reason' => 'Other'] + $this->form, accept: 'text/html');

        expect($done->getStatusCode())->toBe(303)->and($done->headers->get('Location'))->toContain('q=813')
            ->and($again->getStatusCode())->toBe(409)->and((string) $again->getContent())->toContain('accepted already');
    });

    it('shows the difference again with the new amounts once it ended, beside the earlier acceptance', function () {
        ($this->differ)();
        ($this->act)('accept-difference', body: $this->form);
        $this->shop->orders['813'] = azohoSimpleOrder(['total' => new \Elcreator\aFina\Events\Money(12000, 'EUR')]);
        azohoDelivery($this->services, $this->shop)->order($this->connection->id(), azohoOrderEvent());
        $html = ($this->list)('differs');

        expect($html)->toContain('class="azoho-needs"')->toContain('invoice 133.00 EUR, order 120.00 EUR')->toContain('/accept-difference"')
            ->toContain('Earlier acceptances: 1')->toContain('Invoice 133.00 EUR, order 123.00 EUR')->toContain('the order changed.')->toContain('Agreed &lt;b&gt;by phone');
    });

    it('names the fields aFina asks about, and links to its Reviews', function () {
        ($this->invoice)();
        $before = ($this->list)();
        $this->fake->advance(600);
        // The customer only: no total and no line tells it.
        ($this->remote)(['customer_id' => '9000000009999', 'last_modified_time' => $this->fake->now()->format('Y-m-d\TH:i:sO')]);
        azohoPoller($this->services, $this->shop, $this->package)->poll($this->connection);

        expect($before)->not->toContain('The content of the invoice')
            ->and(($this->list)())->toContain('class="azoho-needs"')->toContain('differs from what was agreed (customer)')->toContain('tab=reviews"')->not->toContain('aZoho::global');
    });

    it('tells that an accepted draft is sent in Zoho only', function () {
        ($this->differ)();
        DB::table(InvoiceDocuments::TABLE)->update(['status' => 'draft']);
        ($this->remote)(['status' => 'draft']);
        ($this->act)('accept-difference', body: $this->form);

        expect(($this->list)())->toContain('aZoho does not send this draft');
    });

    it('still shows an acceptance of other lines after the draft was sent and the totals agree', function () {
        ($this->invoice)('813', 'manual');
        $this->package = ['policy' => ['update_draft' => false]];
        $this->fake->advance(600);
        $this->shop->orders['813'] = azohoSimpleOrder(['lines' => [azohoLine(['name' => 'Other'])]]);
        azohoDelivery($this->services, $this->shop, $this->package)->order($this->connection->id(), azohoOrderEvent());
        ($this->act)('accept-difference', body: ['invoice_total' => '123'] + $this->form);
        ($this->remote)(['status' => 'sent']);
        azohoDelivery($this->services, $this->shop, $this->package)->payment($this->connection->id(), azohoCapture());

        expect((int) DB::table(InvoiceDocuments::TABLE)->value('drift_flag'))->toBe(1)
            ->and(($this->list)('differs_accepted'))->toContain('Difference accepted')->toContain('Agreed')->not->toContain('class="azoho-needs"')
            ->and(($this->list)('differs'))->not->toContain('Difference accepted');
    });

    it('holds or ends as it should, and every end that may leave a difference asks again', function (string $kind, Closure $change, ?string $ended, bool $flag, string $shown) {
        $this->now = fn (): array => ['last_modified_time' => $this->fake->now()->format('Y-m-d\TH:i:sO')];
        $this->zoho = fn (array $values) => ($this->remote)($values + ($this->now)());
        $this->check = function (): void {
            $this->fake->advance(600);
            azohoPoller($this->services, $this->shop, $this->package)->poll(azohoConnections()->get($this->connection->id()));
            $this->fake->advance(600);
        };
        $this->save = function (array $order, int $revision = 3): void {
            $this->shop->orders['813'] = azohoSimpleOrder($order + ['revision' => $revision]);
            azohoDelivery($this->services, $this->shop, $this->package)->order($this->connection->id(), azohoOrderEvent());
        };
        $this->line = fn (array $values): array => ['line_items' => [$values + array_values($this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'])[0]['line_items'][0]]];
        $this->again = function (): int {
            $row = DB::table(InvoiceDocuments::TABLE)->where('doc_type', 'invoice')->first();

            return ($this->act)('accept-difference', body: ['invoice_total' => (string) $row->total, 'order_total' => (string) $row->local_total, 'reason' => 'R'])->getStatusCode();
        };
        $this->package = ['policy' => ['update_draft' => $kind === 'draft']];
        ($this->invoice)('813', in_array($kind, ['draft', 'sent by hand'], true) ? 'manual' : 'on_order');
        $this->fake->advance(600);

        if (in_array($kind, ['total', 'draft'], true)) {
            ($this->zoho)(['total' => 133.0, 'balance' => 133.0]);
            ($this->check)();
        } else {
            ($this->save)($kind === 'language' ? ['lang' => 'en'] : ['lines' => [azohoLine(['name' => 'Other'])]], 2);
            $this->fake->advance(600);
        }

        expect(($this->again)())->toBe(200);

        if ($kind === 'sent by hand') {
            // The payment reads the invoice, whose total is the one of the order.
            ($this->zoho)(['status' => 'sent']);
            azohoDelivery($this->services, $this->shop, $this->package)->payment($this->connection->id(), azohoCapture());
            $this->fake->advance(600);
        }

        $change->call($this);
        $row = DB::table(InvoiceDocuments::TABLE)->where('doc_type', 'invoice')->first();

        expect(DB::table('azoho_accepted_differences')->orderBy('id')->value('end_reason'))->toBe($ended)
            ->and((bool) $row->drift_flag)->toBe($flag)
            ->and(str_contains(($this->list)('differs'), '/accept-difference"'))->toBe($shown === 'differs')
            ->and(str_contains(($this->list)(), 'class="azoho-needs"'))->toBe($shown === 'differs' || $row->status === InvoiceDocuments::DELETED)
            ->and(str_contains(($this->list)('differs_accepted'), 'Difference accepted'))->toBe($shown === 'accepted');

        if ($shown === 'differs') {
            $this->fake->advance(600);
            // The first try may only correct the total the list shows of the order.
            expect(in_array(200, [($this->again)(), ($this->again)()], true))->toBeTrue()
                ->and(DB::table('azoho_accepted_differences')->whereNull('ended_at')->count())->toBe(1);
        }
    })->with(function () {
        $zoho = fn (array $values): Closure => function () use ($values): void { ($this->zoho)($values); ($this->check)(); };
        $line = function (): void { ($this->zoho)(($this->line)(['name' => 'Third'])); ($this->check)(); };
        $order = fn (array $values): Closure => function () use ($values): void { ($this->save)($values); };
        $third = ['lines' => [azohoLine(['name' => 'Third'])]];
        $format = function (): void { DB::table('azoho_accepted_differences')->update(['hash_version' => 0]); ($this->zoho)([]); ($this->check)(); };
        $delete = function (): void { $this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'] = []; $this->fake->advance(8 * 86400); ($this->check)(); };
        $reopen = function (): void { ($this->zoho)(['status' => 'void']); ($this->check)(); ($this->zoho)(['status' => 'sent']); ($this->check)(); };

        yield 'another total: paid in part' => ['total', $zoho(['status' => 'partially_paid', 'balance' => 33.0]), null, true, 'accepted'];
        yield 'another total: the same again' => ['total', function (): void { ($this->again)(); }, null, true, 'accepted'];
        yield 'another total: accepted anew before the check' => ['total', function (): void { ($this->zoho)(($this->line)(['name' => 'Third'])); $this->fake->advance(600); ($this->again)(); }, 'invoice_changed', true, 'accepted'];
        yield 'another total: a third one' => ['total', $zoho(['total' => 140.0]), 'invoice_changed', true, 'differs'];
        yield 'another total: equal in Zoho' => ['total', $zoho(['total' => 123.0]), 'equal', false, 'none'];
        yield 'another total: equal but for the rounding' => ['total', $zoho(['total' => 123.02]), 'equal', false, 'none'];
        yield 'another total: the order takes it' => ['total', $order(['total' => new \Elcreator\aFina\Events\Money(13300, 'EUR')]), 'equal', true, 'differs'];
        yield 'another total: the order changes' => ['total', $order(['total' => new \Elcreator\aFina\Events\Money(12000, 'EUR')]), 'order_changed', true, 'differs'];
        yield 'a draft: the order changes, its total was edited in Zoho' => ['draft', $order($third), 'order_changed', true, 'differs'];
        yield 'another language: the order is as it was invoiced again' => ['language', $order([]), 'equal', false, 'none'];

        foreach (['lines', 'sent by hand'] as $kind) {
            yield "{$kind}: nothing happens" => [$kind, fn () => ($this->check)(), null, true, 'accepted'];
            yield "{$kind}: another line in Zoho" => [$kind, $line, 'invoice_changed', true, 'differs'];
            yield "{$kind}: one cent in Zoho" => [$kind, $zoho(['total' => 123.01]), 'invoice_changed', true, 'differs'];
            yield "{$kind}: another total in Zoho" => [$kind, $zoho(['total' => 140.0]), 'invoice_changed', true, 'differs'];
            yield "{$kind}: another line of the order" => [$kind, $order($third), 'order_changed', true, 'differs'];
            yield "{$kind}: another total of the order" => [$kind, $order(['total' => new \Elcreator\aFina\Events\Money(12000, 'EUR')]), 'order_changed', true, 'differs'];
            yield "{$kind}: another line of the failed order" => [$kind, $order(['status' => 13] + $third), 'order_changed', true, 'differs'];
            yield "{$kind}: the order is as it was invoiced again" => [$kind, $order([]), 'order_changed', false, 'none'];
            yield "{$kind}: another version of aZoho" => [$kind, $format, 'format', true, 'differs'];
            yield "{$kind}: void" => [$kind, $zoho(['status' => 'void']), 'void', true, 'none'];
            yield "{$kind}: void and open again" => [$kind, $reopen, 'void', true, 'differs'];
        }

        // The status check does not read a paid one again.
        yield 'lines: deleted' => ['lines', $delete, 'deleted', true, 'none'];
    });

    it('asks nothing about a void or deleted invoice', function (string $status) {
        ($this->differ)();
        DB::table(InvoiceDocuments::TABLE)->update(['status' => $status]);

        expect(($this->list)())->not->toContain('The total was changed')->not->toContain('accept-difference')
            ->and(substr_count(($this->list)('differs'), '<tr'))->toBe(0);
    })->with([InvoiceDocuments::VOID, InvoiceDocuments::DELETED]);

    it('is refused without the permission, a reason or what was shown, and promises no retry', function () {
        ($this->differ)();
        $post = function (...$arguments): array {
            $response = ($this->act)('accept-difference', ...$arguments);

            return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)['error']];
        };

        expect($post(user: 8, body: $this->form))->toBe([403, 'azoho.access.forbidden'])
            ->and(($this->list)('', 8))->toContain('The total was changed in Zoho')->not->toContain('accept-difference')
            ->and($post(body: ['reason' => ' '] + $this->form))->toBe([422, 'azoho.order.reason_missing'])
            ->and($post(body: ['reason' => 'R']))->toBe([409, 'azoho.difference.changed'])
            ->and($post(body: ['invoice_total' => ['133']] + $this->form))->toBe([409, 'azoho.difference.changed'])
            ->and($post(order: '999', body: $this->form))->toBe([404, 'azoho.order.not_found']);

        $this->fake->inject(\Elcreator\aZoho\Testing\Fault::serverError(), 'GET', '/books/v3/invoices/*', 10);
        expect(json_decode((string) ($this->act)('accept-difference', body: $this->form)->getContent(), true))->toBe(['ok' => false, 'error' => 'azoho.http.5xx', 'message' => 'Zoho had a server error.'])
            ->and(DB::table('azoho_accepted_differences')->count())->toBe(0);
    });

    it('keeps the name of the manager', function () {
        $access = new ManagerAccess(fn () => 7);
        expect($access->name(7))->toBeNull();
        Schema::create('users', function ($t) { $t->unsignedInteger('id'); $t->string('username'); });
        DB::table('users')->insert(['id' => 7, 'username' => 'eva']);
        expect($access->name(7))->toBe('eva');
        Schema::table('user_attributes', fn ($t) => $t->string('fullname')->default(''));
        DB::table('user_attributes')->where('internalKey', 7)->update(['fullname' => 'Eva Nová']);
        expect($access->name(7))->toBe('Eva Nová')->and($access->name(99))->toBeNull();
    });
});

describe('the sync log', function () {
    it('shows the writes without names, requests, answers or tokens', function () {
        ($this->invoice)();
        $grant = azohoConnections()->credentials($this->connection->id());
        $base = ['class' => 'NORMAL_WRITE', 'scope' => ZohoOperations::SCOPE, 'connection_id' => $this->connection->id(), 'created_at' => '2026-12-10 11:00:00', 'updated_at' => '2026-12-10 11:00:02'];
        $key = fn (string $operation, string $subject) => ZohoOperations::key($this->connection->id(), $operation, $subject);
        DB::table('afina_operations')->insert([
            $base + ['id' => 'a', 'idempotency_key' => $key('contact.create', 'user-5'), 'target' => 'contact.create', 'state' => 'succeeded', 'attempts' => 1, 'last_error' => null,
                'request' => '{"email":"jane@example.test"}', 'result' => '{"zoho_id":"777","name":"Jane"}', 'finished_at' => '2026-12-10 11:00:02'],
            $base + ['id' => 'b', 'idempotency_key' => $key('invoice.void', 'scommerce.order-9'), 'target' => 'invoice.void', 'state' => 'pending', 'attempts' => 3, 'result' => null, 'request' => null, 'finished_at' => null,
                'last_error' => 'OperationNotSentException: AZOHO_POLICY_CANCEL_REFUSED: Jane Doe <img> ' . $grant['access_token']],
            $base + ['id' => 'c', 'idempotency_key' => $key('item.create', 'sku-1'), 'target' => 'item.create', 'state' => 'succeeded', 'attempts' => 1, 'last_error' => null, 'request' => null, 'result' => '{"zoho_id":"<b>x</b>"}', 'finished_at' => null],
            ['connection_id' => $GLOBALS['azohoConnectionId']] + $base + ['id' => 'd', 'idempotency_key' => 'other', 'target' => 'other.write', 'state' => 'succeeded', 'attempts' => 1, 'last_error' => null, 'request' => null, 'result' => null, 'finished_at' => null],
        ]);
        $this->fake->clearJournal();
        $html = ($this->html)(['view' => 'log', 'connection' => $this->connection->id()], 8);

        expect($html)->toContain('Create contact')->toContain('777')->toContain('about 2 s')->toContain('user-5')->toContain('Create invoice')->toContain('INV-000001')
            ->toContain('<code>AZOHO_POLICY_CANCEL_REFUSED</code> Zoho refused to void')->toContain('order 9')
            ->not->toContain('Jane')->not->toContain('jane@')->not->toContain($grant['access_token'])->not->toContain('<b>')->not->toContain('<img')->not->toContain('other.write')->not->toContain('aZoho::global')
            ->and($this->fake->calls())->toBe([]);
    });

    it('finds the writes of one order only, and filters by state', function () {
        foreach (['81', '813', '8130'] as $order) {
            $this->shop->orders[$order] = azohoSimpleOrder(['localId' => $order, 'reference' => "SK-{$order}"]);
            ($this->invoice)($order);
        }

        $of = fn (array $filters) => ($this->html)($filters + ['view' => 'log', 'connection' => $this->connection->id()]);
        $found = $of(['q' => '813']);

        expect($found)->toContain('order 813<')->toContain('Create invoice')->toContain('Mark invoice as sent')->not->toContain('order 81<')->not->toContain('order 8130<')
            ->and($of(['q' => '8%']))->toContain('Nothing found.')
            ->and($of(['status' => 'unknown']))->toContain('Nothing found.')
            ->and($of(['status' => 'succeeded']))->toContain('order 8130<');
    });

    it('puts the last write of a second first, and shows no time it does not know', function () {
        $row = ['class' => 'NORMAL_WRITE', 'scope' => ZohoOperations::SCOPE, 'connection_id' => $this->connection->id(), 'state' => 'succeeded', 'created_at' => '2026-12-10 11:00:00'];
        $write = fn (string $id, string $operation, string $finished) => $row + ['id' => $id, 'idempotency_key' => $id, 'target' => $operation, 'finished_at' => $finished];
        DB::table('afina_operations')->insert([$write('1', 'invoice.mark_sent', '2026-12-10 11:00:01'), $write('2', 'invoice.create', '2026-12-10 11:00:01'), $write('3', 'contact.create', '2026-12-10 11:00:00')]);
        $html = ($this->html)(['view' => 'log', 'connection' => $this->connection->id()]);

        expect($html)->toMatch('/<td.*Mark invoice as sent.*<td.*Create invoice.*<td.*Create contact/s')->toContain('under 1 s')->toContain('about 1 s')->not->toContain('0.0 s');
    });

    it('says of a write that is not done what its deliveries say, and promises nothing', function () {
        ($this->publish)(azohoOrderEvent());
        DB::table('afina_deliveries')->update(['status' => 'dead', 'error_code' => 'AZOHO_HTTP_5XX']);
        $row = ['class' => 'NORMAL_WRITE', 'scope' => ZohoOperations::SCOPE, 'connection_id' => $this->connection->id(), 'target' => 'invoice.create', 'state' => 'pending', 'created_at' => '2026-12-10 11:00:00',
            'last_error' => 'OperationNotSentException: AZOHO_HTTP_5XX: x'];
        $add = fn (string $order) => DB::table('afina_operations')->insert($row + ['id' => $order, 'idempotency_key' => ZohoOperations::key($this->connection->id(), 'invoice.create', 'scommerce.order-' . $order)]);
        $of = function () {
            DB::connection()->flushQueryLog();
            DB::connection()->enableQueryLog();

            return [($this->html)(['view' => 'log', 'connection' => $this->connection->id()]), count(DB::connection()->getQueryLog())];
        };
        $add('813');
        [$dead, $one] = $of();
        DB::table('afina_deliveries')->update(['status' => 'retry']);
        [$retry] = $of();
        array_map($add, ['1', '2', '3']);
        [, $four] = $of();

        expect($dead)->toContain('Not done<')->toContain('Zoho had a server error.<')->toContain('A delivery of this order failed for good.')->toContain('delivery=' . DB::table('afina_deliveries')->value('id'))->not->toContain('tries again')->not->toContain('Not done yet')
            ->and($retry)->toContain('Not done<')->not->toContain('failed for good')->not->toContain('tries again')
            ->and($four)->toBe($one);
    });

    it('pages', function () {
        $row = ['class' => 'NORMAL_WRITE', 'scope' => ZohoOperations::SCOPE, 'connection_id' => $this->connection->id(), 'target' => 'item.create', 'state' => 'succeeded', 'created_at' => '2026-12-10 11:00:00'];
        DB::table('afina_operations')->insert(array_map(fn (int $n) => $row + ['id' => (string) $n, 'idempotency_key' => "k{$n}"], range(1, 51)));
        $of = fn (string $page) => ($this->html)(['view' => 'log', 'connection' => $this->connection->id(), 'page' => $page]);

        expect(substr_count($of('1'), '<tr'))->toBe(51)->and($of('1'))->toContain('Next')
            ->and(substr_count($of('2'), '<tr'))->toBe(2);
    });
});

it('lists the tasks that wait or failed with their reason, and offers a failed export again', function () {
    $none = ($this->html)(['view' => 'tasks']);
    ($this->act)('push');
    $this->jobs->enqueue(StatusJob::request($this->connection));
    DB::table(JobTable::TABLE)->where('job_type', PushJob::TYPE)->update(['status' => 'dead', 'attempts' => 1, 'last_error' => 'AZOHO_TAX_UNMAPPED: Jane <b>Doe</b>']);
    $html = ($this->html)(['view' => 'tasks']);
    $view = ($this->html)(['view' => 'tasks'], 8);
    DB::table(JobTable::TABLE)->update(['status' => 'succeeded']);

    expect($none)->toContain('No task waits or failed.')
        ->and($html)->toContain('Status check of the invoices')->toContain('Waiting')->toContain('<code>AZOHO_TAX_UNMAPPED</code>')->toContain('order 813<')->toContain('/orders/scommerce.order/813/push"')
            ->toContain('This task does not run again. Once the cause is solved, export the order again.')->not->toContain('the export runs again after that')->not->toContain('Jane')->not->toContain('aZoho::global')
        ->and($view)->toContain('AZOHO_TAX_UNMAPPED')->not->toContain('method="post"')
        ->and(($this->html)(['view' => 'tasks']))->toContain('No task waits or failed.')
        ->and($this->fake->calls())->toBe([]);
});

it('offers a failed export again only where the connection of that task takes orders', function () {
    $other = azohoConnection('shop-2', ['organization_id' => '20000000002', 'export_enabled' => true]);

    foreach (['813' => $this->connection, '900' => $other] as $order => $connection) {
        $this->jobs->enqueue(PushJob::request(azohoSimpleOrder(['localId' => (string) $order]), $connection));
    }

    DB::table(JobTable::TABLE)->update(['status' => 'dead', 'active_key' => null, 'last_error' => 'AZOHO_TAX_UNMAPPED: x']);
    $offered = fn (): array => preg_match_all('~/(\d+)/push"~', ($this->html)(['view' => 'tasks']), $m) ? collect($m[1])->sort()->values()->all() : [];
    $both = $offered();
    azohoConnections()->transitionStatus($this->connection->id(), 'degraded');

    expect($both)->toBe(['813', '900'])
        ->and($offered())->toBe(['900'])
        ->and(($this->html)(['view' => 'tasks']))->toContain('order 813<');
});

it('says that a list cannot be read instead of breaking the module', function () {
    Schema::drop('afina_operations');

    expect(($this->html)(['view' => 'log']))->toContain('This list could not be read (QueryException).')->toContain('af-tabs');
});
