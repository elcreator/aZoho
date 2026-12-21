<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Carbon\Carbon;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Delivery\Backoff;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Delivery\DeliveryWorker;
use Elcreator\aFina\Delivery\Heartbeat;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Documents\Issuers\IssuerDecision;
use Elcreator\aFina\Documents\Issuers\IssuerHolding;
use Elcreator\aFina\Documents\Issuers\IssuerRegistry;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aZoho\aZohoServiceProvider;
use Elcreator\aZoho\Console\IssuerCommand;
use Elcreator\aZoho\Delivery\OrdersSubscriber;
use Elcreator\aZoho\Delivery\PaymentsSubscriber;
use Elcreator\aZoho\Invoices\InvoiceDocuments;
use Elcreator\aZoho\Issuer\AnswerWatch;
use Elcreator\aZoho\Issuer\OrderClaims;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Mappings\Mappings;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Elcreator\aZoho\Testing\Fault;
use Illuminate\Config\Repository;
use Illuminate\Console\OutputStyle;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

require_once __DIR__ . '/../issuers.php';

// One invoicing service per order: Zoho as a DocumentIssuer of aFina, alone and next to a stub second service.

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $this->services = azohoServices($this->fake, azohoHttp($this->fake));
    $this->connection = azohoConnected($this->services, $this->fake);
    azohoInvoiceMappings($this->connection);
    $this->shop = azohoShop([azohoSimpleOrder(), azohoSimpleOrder(['localId' => '814', 'reference' => 'DEMO-814'])]);
    $this->set = azohoIssuers($this->services);
    $this->package = ['refund' => ['export' => true]];
    $this->delivery = fn () => azohoDelivery($this->services, $this->shop, $this->package);
    $this->order = fn (IntegrationEvent $event) => ($this->delivery)()->order($this->connection->id(), $event);
    $this->pay = fn (array $orders = ['813'], array $payload = []) => ($this->delivery)()->payment($this->connection->id(), azohoCapture($orders, $payload));
    $this->refund = fn () => ($this->delivery)()->refund($this->connection->id(), azohoRefund());
    $this->records = fn (string $of = 'invoices') => array_values($this->fake->records($of));
    $this->creates = fn () => count(array_filter($this->fake->calls('POST'), fn ($call) => $call->path === '/books/v3/invoices'));
    $this->rules = function (string ...$providers): void {
        $this->set->rules = $providers === [] ? [] : ['live' => array_map(static fn (string $provider) => ['provider' => $provider], $providers)];
    };
    // A second service, and rules that try the services in this order.
    $this->beside = function (string ...$providers): AzohoOtherIssuer {
        $this->set->registry->register($other = new AzohoOtherIssuer());
        ($this->rules)(...$providers);

        return $other;
    };
    $this->identity = fn (string $order = '813') => new OrderIdentity('live', 'scommerce', $order);
    $this->owner = fn (string $order = '813') => $this->set->issuers->assignment(($this->identity)($order))?->provider;
    $this->foreign = fn (string $order = '813') => $this->set->issuers->claim($this->shop->orders[$order], 'fakturoid', 'f-1');
    $this->assign = fn (string $to, string $order = '813') => $this->set->issuers->assign(($this->identity)($order), $to, 'manager:5', 'moved');
    $this->holds = fn () => $this->set->zoho->holds(($this->identity)());
    $this->update = fn (string $to, ?string $id = null) => DB::table('afina_connections')->where('id', $id ?? $this->connection->id())->update(['status' => $to]);
    $this->second = fn (string $status = 'active', bool $export = true) => azohoConnection('shop-us', ['organization_id' => '20000000002', 'export_enabled' => $export], $status);
    $this->route = fn (string $key, string $to) => azohoMapping(MappingDomains::ROUTE, $key, $to);
    $this->operation = fn (string $type, OperationState $state) => DB::table('afina_operations')->where('target', $type)->update(['state' => $state->value]);
    $this->cancelled = function (): IntegrationEvent {
        $event = azohoOrderEvent();
        $this->shop->orders['813'] = azohoSimpleOrder(['status' => 9]);
        DB::table('afina_source_journal')->insert(['source' => 'scommerce', 'environment' => 'live', 'aggregate_key' => 'order:813', 'revision' => 1, 'mutation_key' => 'm1',
            'event_id' => $event->event_id, 'fingerprint' => 'f1', 'before' => json_encode(['status' => 3]), 'after' => json_encode(['status' => 9])]);

        return $event;
    };
    $this->refundLine = fn () => azohoMapping(MappingDomains::ACCOUNT, 'refund_line', azohoRefundItem($this->services, $this->connection), $this->connection->id());
    $this->watch = new AnswerWatch($this->services['connections'], new Mappings(new MappingRepository()), new CheckpointRepository(), fn () => $this->set->issuers);
});

afterEach(fn () => Carbon::setTestNow());

describe('alone', function () {
    it('invoices every order as before without any rule, and keeps the order', function (array $order) {
        $this->shop->orders['813'] = azohoSimpleOrder($order);
        $outcome = ($this->pay)();
        $stored = $this->set->issuers->assignment(($this->identity)());

        expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
            ->and($outcome->receipt)->toHaveKeys(['invoice_id', 'payment'])
            ->and([$stored->provider, $stored->rule, $stored->connectionId])->toBe(['zoho', 'only', $this->connection->id()]);
    })->with(['an order' => [[]], 'an order without a domain' => [['domain' => null]]]);

    it('waits for its route and for its connection as before', function () {
        ($this->route)('country:CZ', 'shop-new');
        $unrouted = ($this->pay)();
        DB::table('afina_mappings')->where('domain', MappingDomains::ROUTE)->delete();
        ($this->update)('needs_reauth');
        $inactive = ($this->pay)();

        expect([$unrouted->waits, $unrouted->code])->toBe([true, DeliveryOutcome::DEFERRED])
            ->and($inactive->waits)->toBeTrue()
            ->and(($this->creates)())->toBe(0);
    });
});

describe('what Zoho answers', function () {
    it('issues where a connection exports and is not disabled, whatever its state', function (string $status, bool $issues) {
        ($this->update)($status);

        expect([$this->set->zoho->issuesIn('live'), $this->set->zoho->issuesIn('test')])->toBe([$issues, false]);
    })->with([['active', true], ['pending_auth', true], ['needs_reauth', true], ['degraded', true], ['paused', true], ['disabled', false]]);

    it('does not count a connection without exports', function () {
        ($this->update)('disabled');
        ($this->second)(export: false);

        expect($this->set->zoho->issuesIn('live'))->toBeFalse();
    });

    it('takes the answer from the routes, and leaves a missing or contradictory fact to a person', function (array $routes, array $order, string $answer) {
        foreach ($routes as $key => $to) {
            ($this->route)($key, $to);
        }

        $given = $this->set->zoho->accepts(azohoSimpleOrder($order));

        expect($given->answer)->toBe($answer)->and($given->reason === '')->toBe($answer === 'yes');
    })->with([
        'no routes' => [[], [], 'yes'],
        'the country' => [['country:SK' => 'shop-new'], [], 'yes'],
        'another country' => [['country:CZ' => 'shop-new'], [], 'no'],
        'no domain, and the country matches' => [['domain:shop' => 'shop-new', 'country:SK' => 'shop-new'], ['domain' => null], 'unclear'],
        'no domain, and nothing matches' => [['domain:shop' => 'shop-new'], ['domain' => ' '], 'unclear'],
        'no country, and the default matches' => [['country:CZ' => 'shop-new', 'default' => 'shop-new'], ['billing' => ['country' => null]], 'unclear'],
        'no buyer address' => [['country:CZ' => 'shop-new', 'currency:EUR' => 'shop-new'], ['billing' => null], 'unclear'],
        'a country that is none' => [['country:CZ' => 'shop-new', 'default' => 'shop-new'], ['billing' => ['country' => 'XX']], 'unclear'],
        'two countries' => [['country:CZ' => 'shop-new', 'default' => 'shop-new'], ['billing' => ['country' => 'SK', 'countryText' => 'Germany']], 'unclear'],
        'one country said twice' => [['country:SK' => 'shop-new'], ['billing' => ['country' => 'SK', 'countryText' => 'Slovakia']], 'yes'],
        'no country, which no route needs' => [['default' => 'shop-new'], ['billing' => ['country' => null]], 'yes'],
        'the order itself, before all that' => [['order:813' => 'shop-new', 'country:CZ' => 'shop-new'], ['billing' => ['country' => null]], 'yes'],
        'two currencies' => [['currency:CZK' => 'shop-new', 'default' => 'shop-new'], ['total' => new Money(12300, 'CZK')], 'unclear'],
        'a connection that is not there' => [['country:SK' => 'gone', 'default' => 'shop-new'], [], 'unclear'],
    ]);

    it('answers yes while its connection cannot export, and unclear for a disabled one or one of several', function () {
        ($this->update)('needs_reauth');
        $down = $this->set->zoho->accepts(azohoSimpleOrder())->answer;
        $us = ($this->second)();
        $oneActive = $this->set->zoho->accepts(azohoSimpleOrder())->answer;
        ($this->update)('active');
        $several = $this->set->zoho->accepts(azohoSimpleOrder())->answer;
        ($this->route)('default', 'shop-us');
        ($this->update)('disabled', $us->id());

        expect([$down, $oneActive, $several, $this->set->zoho->accepts(azohoSimpleOrder())->answer])->toBe(['yes', 'yes', 'unclear', 'unclear']);
    });

    it('sees a route beyond the first page of mappings', function () {
        ($this->route)('country:00000', 'x');
        $row = (array) DB::table('afina_mappings')->where('source_key', 'country:00000')->first();

        foreach (array_chunk(range(1, MappingRepository::MAX_PAGE + 5), 50) as $chunk) {
            DB::table('afina_mappings')->insert(array_map(static fn (int $n) => ['id' => IntegrationEvent::newId(), 'source_key' => sprintf('country:%05d', $n)] + $row, $chunk));
        }

        $first = $this->watch->refresh();
        $same = $this->watch->refresh();
        ($this->route)('domain:shop', 'shop-new');

        expect($first)->toContain('live')->and($same)->toBe([])
            ->and($this->watch->refresh())->toBe(['live'])
            ->and($this->set->zoho->accepts(azohoSimpleOrder(['domain' => null]))->answer)->toBe('unclear')
            ->and(DB::table('afina_mappings')->where('source_key', 'domain:shop')->delete())->toBe(1)
            ->and($this->watch->refresh())->toBe(['live']);
    });

    it('tells aFina when a route or connection changed, and nothing while they stay', function (Closure $change) {
        $this->watch->refresh();
        $idle = $this->watch->refresh();
        $change($this);

        expect([$idle, $this->watch->refresh(), $this->watch->refresh()])->toBe([[], ['live'], []]);
    })->with([
        'a route' => [fn ($t) => ($t->route)('default', 'shop-new')],
        'a connection goes down' => [fn ($t) => ($t->update)('needs_reauth')],
        'a connection is disabled' => [fn ($t) => ($t->update)('disabled')],
        'a connection more' => [fn ($t) => ($t->second)()],
    ]);

    it('wakes an undecided order after a change of its routes', function () {
        ($this->beside)('zoho', 'fakturoid');
        ($this->route)('domain:shop', 'shop-new');
        ($this->watch)->refresh();
        $this->shop->orders['813'] = azohoSimpleOrder(['domain' => null]);
        $parked = ($this->pay)();
        $before = $this->set->issuers->assignment(($this->identity)());
        DB::table('afina_mappings')->where('domain', MappingDomains::ROUTE)->update(['source_key' => 'default']);
        ($this->watch)->refresh();

        expect($parked->code)->toBe('ISSUER_UNCLEAR')
            ->and($before?->provider)->not->toBe('zoho')
            ->and(($this->pay)()->kind)->toBe(DeliveryOutcome::SUCCEEDED)
            ->and(($this->owner)())->toBe('zoho');
    });
});

describe('what Zoho holds', function () {
    it('holds an order with an invoice, also of a disabled connection, until it is void or deleted', function (string $status) {
        ($this->pay)();
        ($this->update)('disabled');
        $held = ($this->holds)();
        DB::table('azoho_documents')->update(['status' => $status]);

        expect($held)->toEqual(IssuerHolding::document($this->connection->id()))
            ->and(($this->holds)())->toBeNull();
    })->with([InvoiceDocuments::VOID, InvoiceDocuments::DELETED]);

    it('holds only its own orders', function () {
        ($this->pay)();

        expect($this->set->zoho->holds(new OrderIdentity('live', 'other', '813')))->toBeNull()
            ->and($this->set->zoho->holds(new OrderIdentity('test', 'scommerce', '813')))->toBeNull()
            ->and(($this->holds)())->not->toBeNull();
    });

    it('holds an order while its create has no answer, not once Zoho refused it', function () {
        $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/invoices');
        ($this->pay)();
        $unknown = ($this->holds)();
        ($this->operation)('invoice.create', OperationState::SUCCEEDED);
        $answered = ($this->holds)();
        ($this->operation)('invoice.create', OperationState::PENDING);
        $refused = ($this->holds)();
        DB::table('afina_operations')->where('target', 'invoice.create')->delete();

        expect($unknown)->toEqual(IssuerHolding::unfinished($this->connection->id()))
            ->and($answered)->toEqual(IssuerHolding::document($this->connection->id()))
            ->and($refused)->toBeNull()
            // It was sent, and nothing tells how that ended.
            ->and(($this->holds)())->toEqual(IssuerHolding::unfinished($this->connection->id()));
    });

    it('sends a create that may have reached Zoho again to the same connection, whatever the routes say by then', function (?OperationState $state, string $to) {
        $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/invoices');
        ($this->pay)();
        $state === null ? DB::table('afina_operations')->where('target', 'invoice.create')->delete() : ($this->operation)('invoice.create', $state);
        ($this->second)();
        ($this->route)('default', 'shop-us');

        expect(DB::table('azoho_documents')->count())->toBe(0)
            ->and(azohoResolvers($this->services)['router']->forOrder($this->shop->orders['813'])->accountKey())->toBe($to);
    })->with([
        'being sent' => [OperationState::RUNNING, 'shop-new'],
        'without an answer' => [OperationState::UNKNOWN, 'shop-new'],
        'created, not linked yet' => [OperationState::SUCCEEDED, 'shop-new'],
        'sent, its operation gone' => [null, 'shop-new'],
        'refused' => [OperationState::PENDING, 'shop-us'],
    ]);

    it('holds an order with a void invoice while a payment of it is on its way', function (OperationState $state, bool $held) {
        $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/customerpayments');
        ($this->pay)();
        DB::table('azoho_documents')->update(['status' => 'void']);
        ($this->operation)('payment.create', $state);

        expect(($this->holds)())->toEqual($held ? IssuerHolding::unfinished($this->connection->id()) : null);
    })->with([
        'being sent' => [OperationState::RUNNING, true],
        'without an answer' => [OperationState::UNKNOWN, true],
        'answered, not linked yet' => [OperationState::SUCCEEDED, true],
        'refused' => [OperationState::PENDING, false],
    ]);

    it('holds nothing before its migrations have run, instead of stopping every other service', function () {
        Schema::drop('azoho_payments');
        Schema::drop('azoho_documents');

        expect(($this->holds)())->toBeNull()->and($this->set->zoho->accepts(azohoSimpleOrder())->answer)->toBe('yes');
    });

    it('stays with the connection whose create got no answer when the routes change', function () {
        $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/invoices');
        ($this->pay)();
        ($this->second)();
        ($this->route)('default', 'shop-us');
        $router = azohoRouter($this->services['connections']);
        $open = $router->forOrder(azohoSimpleOrder())->accountKey();
        ($this->operation)('invoice.create', OperationState::PENDING);

        expect([$open, $router->forOrder(azohoSimpleOrder())->accountKey()])->toBe(['shop-new', 'shop-us']);
    });
});

describe('beside another service', function () {
    it('leaves its order alone: skipped, and no request to Zoho', function (string $trigger, Closure $deliver) {
        ($this->beside)('fakturoid', 'zoho');
        $this->package['invoice'] = ['trigger' => $trigger];
        $calls = count($this->fake->calls());
        $outcome = $deliver($this);

        expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
            ->and($outcome->receipt)->toMatchArray(['skipped' => 'other_issuer', 'issuer' => 'fakturoid'])
            ->and(count($this->fake->calls()))->toBe($calls)
            ->and(($this->owner)())->toBe('fakturoid');
    })->with([
        'on payment' => ['on_payment', fn ($t) => ($t->pay)()],
        'on order' => ['on_order', fn ($t) => ($t->order)(azohoOrderEvent('OrderCreated'))],
        'the payment of an order invoiced on order' => ['on_order', fn ($t) => [($t->foreign)(), ($t->pay)()][1]],
        'a refund' => ['on_payment', fn ($t) => [($t->foreign)(), ($t->refund)()][1]],
        'a refund of a cancelled order' => ['on_payment', fn ($t) => [($t->foreign)(), ($t->cancelled)(), ($t->refund)()][2]],
        'its cancellation' => ['on_payment', fn ($t) => [($t->foreign)(), ($t->order)(($t->cancelled)())][1]],
    ]);

    it('neither waits nor pauses for an order that is not its own', function (Closure $break, string $event) {
        ($this->beside)('fakturoid', 'zoho');
        ($this->foreign)();
        $break($this);
        $outcome = $event === 'payment' ? ($this->pay)() : ($this->order)(azohoOrderEvent());

        expect([$outcome->kind, $outcome->receipt['skipped'] ?? null])->toBe([DeliveryOutcome::SUCCEEDED, 'other_issuer']);
    })->with([
        'no route' => [fn ($t) => ($t->route)('country:CZ', 'shop-new')],
        'a connection that is down' => [fn ($t) => ($t->update)('needs_reauth')],
    ])->with(['payment', 'update']);

    it('chooses no service before its trigger has fired', function () {
        ($this->beside)('zoho', 'fakturoid');
        $this->package['invoice'] = ['trigger' => 'on_order'];
        ($this->pay)();
        ($this->refund)();
        ($this->update)('needs_reauth');
        ($this->pay)();

        expect(($this->owner)())->toBeNull();
    });

    it('ends the wait for an invoice once another service has the order', function (string $event, string $code) {
        ($this->beside)('fakturoid', 'zoho');
        $this->package['invoice'] = ['trigger' => 'manual'];
        $waits = $this->$event instanceof Closure ? ($this->$event)() : null;
        ($this->foreign)();

        expect($waits->code)->toBe($code)
            ->and(array_map(static fn (Subject $s) => $s->toArray(), $waits->wakeOn))->toContain(OrderClaims::subject($this->shop->orders['813']))
            ->and(($this->$event)()->receipt['skipped'])->toBe('other_issuer');
    })->with([['pay', 'AZOHO_PAYMENT_INVOICE_MISSING'], ['refund', 'AZOHO_REFUND_INVOICE_MISSING']]);

    it('parks an undecided order with the outcome of aFina, and invoices it after the decision', function () {
        ($this->beside)();
        $calls = count($this->fake->calls());
        $parked = ($this->pay)();
        $expected = $this->set->issuers->claim($this->shop->orders['813'], 'zoho', $this->connection->id())->outcome();
        $sent = count($this->fake->calls()) - $calls;
        ($this->assign)('zoho');

        expect($parked)->toEqual($expected)->and($parked->code)->toBe('ISSUER_NOT_CHOSEN')
            ->and($sent)->toBe(0)
            ->and(($this->pay)()->receipt['payment']['amount'])->toBe('123.00');
    });

    it('asks a person about an order that a route above may send elsewhere', function () {
        ($this->beside)('zoho', 'fakturoid');
        ($this->route)('domain:shop', 'shop-new');
        ($this->route)('default', 'shop-new');
        $this->shop->orders['813'] = azohoSimpleOrder(['domain' => null]);

        expect(($this->pay)()->code)->toBe('ISSUER_UNCLEAR')->and(($this->creates)())->toBe(0);
    });

    it('refuses an export by hand of its order, and claims its own in the name of the person', function () {
        ($this->beside)('fakturoid', 'zoho');
        $refused = ($this->delivery)()->push($this->connection->id(), 'scommerce', '813', 'manager:5');
        ($this->rules)('zoho');
        ($this->delivery)()->push($this->connection->id(), 'scommerce', '814', 'manager:5');

        expect($refused->receipt['skipped'])->toBe('other_issuer')
            ->and(($this->records)())->toHaveCount(1)
            ->and($this->set->issuers->assignment(($this->identity)('814'))->assignedBy)->toBe('manager:5');
    });
});

describe('a payment of several orders', function () {
    it('records the share of its own orders, and that of one given to Zoho later as a payment of its own', function (bool $lost) {
        ($this->beside)('zoho');
        $this->set->issuers->assign(($this->identity)(), 'fakturoid', 'manager:5', 'theirs');
        $outcome = ($this->pay)(['813', '814']);
        $first = ($this->records)('customerpayments');
        $numbers = array_column(($this->records)(), 'reference_number');
        ($this->assign)('zoho');
        !$lost || $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/customerpayments');
        $last = azohoLater(0, fn () => ($this->pay)(['813', '814']));
        $last = $lost ? azohoLater(7200, fn () => ($this->pay)(['813', '814'])) : $last;
        $again = azohoLater(7300, fn () => ($this->pay)(['813', '814']));

        expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
            ->and($numbers)->toBe(['DEMO-814'])
            ->and([count($first), $first[0]['amount'], $first[0]['unused_amount'] ?? 0.0])->toEqual([1, 123.0, 0.0])
            ->and($last->kind)->toBe(DeliveryOutcome::SUCCEEDED)
            ->and($last->receipt['payment']['added'])->toHaveCount(1)
            ->and($again->kind)->toBe(DeliveryOutcome::SUCCEEDED)
            ->and(array_column(($this->records)('customerpayments'), 'amount'))->toEqual([123.0, 123.0])
            ->and(array_column(($this->records)(), 'status'))->toBe(['paid', 'paid'])
            ->and(DB::table('azoho_payments')->where('status', 'linked')->pluck('local_id')->sort()->values()->all())->toEqual(['813', '814']);
    })->with(['at once' => [false], 'after a lost answer' => [true]]);

    it('keeps to what it sent when the order is given to Zoho before a lost answer was found', function () {
        ($this->beside)('zoho');
        $this->set->issuers->assign(($this->identity)(), 'fakturoid', 'manager:5', 'theirs');
        $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/customerpayments');
        ($this->pay)(['813', '814']);
        ($this->assign)('zoho');
        $outcome = azohoLater(7200, fn () => ($this->pay)(['813', '814']));

        expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
            ->and(array_column(($this->records)('customerpayments'), 'amount'))->toEqual([123.0, 123.0])
            ->and(array_column(($this->records)(), 'status'))->toBe(['paid', 'paid']);
    });

    it('records nothing while one of them is undecided, and refuses one of another Zoho connection as before', function () {
        ($this->beside)();
        $this->set->rules = ['live' => [['match' => ['domain' => 'shop.example.test'], 'provider' => 'zoho']]];
        $this->shop->orders['813'] = azohoSimpleOrder(['domain' => 'shop.example.test']);
        $this->shop->orders['814'] = azohoSimpleOrder(['localId' => '814', 'reference' => 'DEMO-814', 'domain' => 'b.example.test']);
        $undecided = ($this->pay)(['813', '814']);
        $payments = ($this->records)('customerpayments');
        ($this->second)();
        ($this->route)('domain:b.example.test', 'shop-us');
        ($this->route)('default', 'shop-new');
        ($this->assign)('zoho', '814');

        expect($undecided->code)->toBe('ISSUER_NO_RULE')->and($payments)->toBe([])
            ->and(($this->pay)(['813', '814'])->code)->toBe('AZOHO_POLICY_SPLIT_PAYMENT');
    });
});

describe('a payment of several orders over two Zoho connections', function () {
    beforeEach(function () {
        ($this->beside)();
        $this->set->rules = ['live' => [['match' => ['domain' => 'b.example.test'], 'provider' => 'fakturoid'], ['provider' => 'zoho']]];
        $this->shop->orders['814'] = azohoSimpleOrder(['localId' => '814', 'reference' => 'DEMO-814', 'domain' => 'b.example.test']);
        ($this->second)();
        ($this->route)('domain:b.example.test', 'shop-us');
        ($this->route)('default', 'shop-new');
    });

    it('records its share when the other order is of another service, although the routes lead that one to the other connection', function (bool $claimed) {
        !$claimed || ($this->foreign)('814');
        $outcome = ($this->pay)(['813', '814']);

        expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
            ->and($outcome->receipt['orders'][1])->toMatchArray(['skipped' => 'other_issuer', 'issuer' => 'fakturoid', 'order' => '814'])
            ->and(array_column(($this->records)('customerpayments'), 'amount'))->toEqual([123.0])
            ->and(($this->owner)('814'))->toBe('fakturoid');
    })->with(['chosen before' => [true], 'chosen now' => [false]]);

    it('waits while nobody is chosen for the other order, and goes on once another service is', function () {
        $this->set->rules = ['live' => [['match' => ['domain' => 'shop.example.test'], 'provider' => 'zoho']]];
        $this->shop->orders['813'] = azohoSimpleOrder(['domain' => 'shop.example.test']);
        $waits = ($this->pay)(['813', '814']);
        $this->set->issuers->assign(($this->identity)('814'), 'fakturoid', 'manager:5', 'theirs');

        expect($waits->kind)->toBe(DeliveryOutcome::PARKED)
            ->and(array_map(static fn (Subject $s) => $s->toArray(), $waits->wakeOn))->toContain(OrderClaims::subject($this->shop->orders['814']))
            ->and(($this->pay)(['813', '814'])->kind)->toBe(DeliveryOutcome::SUCCEEDED);
    });
});

describe('an order between two services', function () {
    it('claims again after a lost answer and recovers the same invoice', function () {
        ($this->beside)('zoho');
        $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/invoices');
        $first = ($this->pay)();
        $refused = azohoCatch(fn () => ($this->assign)('fakturoid'));
        $outcome = azohoLater(7200, fn () => ($this->pay)());

        expect($first->kind)->toBe(DeliveryOutcome::RETRY)
            ->and($refused->getMessage())->toContain('zoho')
            ->and($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
            ->and(($this->creates)())->toBe(1);
    });

    it('only looks up a create without an answer once another service has a document, too', function (bool $landed) {
        $other = ($this->beside)('zoho');
        $this->fake->inject($landed ? Fault::timeoutAfterWrite() : Fault::timeout(), 'POST', '/books/v3/invoices');
        ($this->pay)();
        DB::table('afina_document_issuers')->delete();
        $other->holdings['813'] = IssuerHolding::document('f-1');
        $outcome = azohoLater(7200, fn () => ($this->pay)());

        expect(($this->creates)())->toBe(1)
            ->and(($this->records)())->toHaveCount($landed ? 1 : 0)
            ->and($landed ? $outcome->kind : $outcome->code)->toBe($landed ? DeliveryOutcome::SUCCEEDED : 'ISSUER_CONFLICT');
    })->with(['it is there' => [true], 'it is not' => [false]]);

    it('looks after its own invoice while the order is in conflict or another service\'s', function (bool $decided) {
        $other = ($this->beside)('zoho');
        $this->package['invoice'] = ['trigger' => 'on_order'];
        ($this->order)(azohoOrderEvent('OrderCreated'));
        DB::table('afina_document_issuers')->delete();
        $other->holdings['813'] = IssuerHolding::document('f-1');
        ($this->foreign)();
        !$decided || ($this->assign)('fakturoid');
        ($this->refundLine)();
        $paid = ($this->pay)();
        $refunded = ($this->refund)();

        expect($this->set->issuers->assignment(($this->identity)())->state)->toBe($decided ? 'assigned' : 'conflict')
            ->and($paid->receipt['payment']['amount'])->toBe('123.00')
            ->and($refunded->kind)->toBe(DeliveryOutcome::SUCCEEDED)
            ->and(($this->records)('creditnotes'))->toHaveCount(1)
            ->and(($this->creates)())->toBe(1);
    })->with(['conflict' => [false], 'decided' => [true]]);

    it('voids its own invoice of a cancelled order that another service has, too', function () {
        $other = ($this->beside)('zoho');
        $this->package['invoice'] = ['trigger' => 'on_order'];
        ($this->order)(azohoOrderEvent('OrderCreated'));
        DB::table('afina_document_issuers')->delete();
        $other->holdings['813'] = IssuerHolding::document('f-1');
        $outcome = ($this->order)(($this->cancelled)());

        expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)->and(($this->records)()[0]['status'])->toBe('void');
    });
});

describe('an invoice closed in Zoho', function () {
    it('frees the order for another service when it is void, not when it is deleted', function (bool $void) {
        ($this->beside)('zoho');
        $this->package['invoice'] = ['trigger' => 'on_order'];
        ($this->order)(azohoOrderEvent('OrderCreated'));
        $invoices = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'];
        $id = array_key_first($invoices);
        if ($void) {
            $invoices[$id] = ['status' => 'void', 'last_modified_time' => $this->fake->now()->format('Y-m-d\TH:i:sO')] + $invoices[$id];
        } else {
            unset($invoices[$id]);
        }
        // An open invoice nobody has seen for days is read by its id.
        DB::table('azoho_documents')->update(['last_seen_at' => '2026-11-01 10:00:00']);
        azohoPoller($this->services, $this->shop)->poll(azohoConnections()->get($this->connection->id()));
        Carbon::setTestNow(Carbon::now()->addHours(2));
        // aFina keeps the document of a deleted invoice as issued, so a person has to say what became of it.
        $refused = $void ? null : azohoCatch(fn () => ($this->assign)('fakturoid'));
        !$void || ($this->assign)('fakturoid');

        expect(($this->holds)())->toBeNull()
            ->and(($this->owner)())->toBe($void ? 'fakturoid' : 'zoho')
            ->and($refused === null)->toBe($void);
    })->with(['void' => [true], 'deleted' => [false]]);
});

describe('over the worker of aFina', function () {
    beforeEach(function () {
        $this->run = function (): void {
            foreach (range(1, 4) as $_) {
                Carbon::setTestNow(Carbon::now()->addHours(2));
                (new DeliveryWorker($this->registry, new EventStore(), Backoff::fromConfig([]), new Heartbeat(), 60, 50, minimiser: $this->full))->run(20);
            }
        };
        $this->registry = new SubscriptionRegistry();
        $this->registry->register(new OrdersSubscriber($this->connection->id(), $this->delivery), $this->connection->id(), 'live');
        $this->registry->register(new PaymentsSubscriber($this->connection->id(), $this->delivery), $this->connection->id(), 'live');
        $this->full = new Minimiser(array_fill_keys([OrdersSubscriber::consumer($this->connection->id()), PaymentsSubscriber::consumer($this->connection->id())], ['mode' => 'full']));
        $this->publish = fn (IntegrationEvent $event) => (new OutboxPublisher($this->registry, 'eu'))->publish($event);
        $this->states = fn () => DB::table('afina_deliveries')->pluck('status')->unique()->values()->all();
        ($this->refundLine)();
    });

    it('runs the skipped payment and refund again when the order is given to Zoho', function () {
        ($this->beside)('fakturoid', 'zoho');
        ($this->publish)(azohoCapture(payload: ['ledger_kind' => 'final', 'fees' => []]));
        ($this->publish)(azohoRefund(payload: ['ledger_kind' => 'final', 'fees' => []]));
        ($this->run)();
        $before = [($this->states)(), ($this->records)()];
        ($this->assign)('zoho');
        ($this->run)();

        expect($before)->toBe([[DeliveryStatus::SUCCEEDED], []])
            ->and(($this->states)())->toBe([DeliveryStatus::SUCCEEDED])
            ->and([count(($this->records)()), count(($this->records)('customerpayments')), count(($this->records)('creditnotes'))])->toBe([1, 1, 1]);
    });

    it('looks at a skipped cancellation again once the order is given to Zoho', function () {
        ($this->beside)('zoho');
        $this->set->issuers->assign(($this->identity)(), 'fakturoid', 'manager:5', 'theirs');
        ($this->publish)(($this->cancelled)());
        ($this->run)();
        $receipt = fn () => json_decode((string) DB::table('afina_deliveries')->value('remote_receipt'), true);
        $before = $receipt();
        ($this->assign)('zoho');
        ($this->run)();

        expect($before['skipped'])->toBe('other_issuer')
            ->and($receipt()['skipped'] ?? null)->not->toBe('other_issuer')
            ->and(($this->states)())->toBe([DeliveryStatus::SUCCEEDED]);
    });

    it('runs a payment of several orders again when one of them is given to Zoho', function () {
        ($this->beside)('zoho');
        $this->set->issuers->assign(($this->identity)(), 'fakturoid', 'manager:5', 'theirs');
        ($this->publish)(azohoCapture(['813', '814'], ['ledger_kind' => 'final', 'fees' => []]));
        ($this->run)();
        $before = array_column(($this->records)(), 'reference_number');
        ($this->assign)('zoho');
        ($this->run)();

        expect($before)->toBe(['DEMO-814'])
            ->and(array_column(($this->records)(), 'status'))->toBe(['paid', 'paid'])
            ->and(($this->records)('customerpayments'))->toHaveCount(2);
    });

    it('invoices an undecided order once it is given to Zoho, and ends it once it is another service\'s', function (string $to, int $invoices) {
        ($this->beside)();
        ($this->publish)(azohoCapture(payload: ['ledger_kind' => 'final', 'fees' => []]));
        ($this->run)();
        $parked = DB::table('afina_deliveries')->value('park_code');
        ($this->assign)($to);
        ($this->run)();

        expect($parked)->toBe('ISSUER_NOT_CHOSEN')
            ->and(($this->states)())->toBe([DeliveryStatus::SUCCEEDED])
            ->and(($this->records)())->toHaveCount($invoices);
    })->with([['zoho', 1], ['fakturoid', 0], [IssuerDecision::NOBODY, 0]]);
});

describe('the package', function () {
    it('is an issuer of aFina only while it is on', function (bool $enabled) {
        $app = new Container();
        $app->instance('config', new Repository(['cms' => ['settings' => ['aZoho' => ['enabled' => $enabled]]]]));
        $app->singleton(IssuerRegistry::class);
        $app->instance(ConnectionRepository::class, azohoConnections());
        (new aZohoServiceProvider($app))->register();
        $issuer = $app->make(IssuerRegistry::class)->get('zoho');

        expect($issuer?->label())->toBe($enabled ? 'Zoho Books' : null);
    })->with(['on' => [true], 'off' => [false]]);

    it('has aFina look again from the console, and says where something changed', function () {
        $this->app = Container::getInstance();
        $this->app->instance(AnswerWatch::class, $this->watch);
        $run = function (): string {
            $command = new IssuerCommand();
            $command->setLaravel($this->app);
            $command->setInput(new ArrayInput([], $command->getDefinition()));
            $command->setOutput(new OutputStyle(new ArrayInput([]), $output = new BufferedOutput()));
            $this->app->call([$command, 'handle']);

            return $output->fetch();
        };
        $run();

        expect($run())->toBe('')->and([($this->route)('default', 'shop-new'), $run()][1])->toContain('live: changed');
    });
});
