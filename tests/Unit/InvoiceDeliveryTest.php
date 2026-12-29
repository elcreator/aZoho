<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Commerce\PaymentMethod;
use Elcreator\aFina\Delivery\DeliveryOperations;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentRegistry;
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;
use Elcreator\aFina\Documents\Issuers\IssuerRegistry;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Mappings\MappingChange;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Operations\DatabaseOperationRunner;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aZoho\aZohoServiceProvider;
use Elcreator\aZoho\Delivery\Consumers;
use Elcreator\aZoho\Delivery\InvoiceDelivery;
use Elcreator\aZoho\Delivery\PaymentsSubscriber;
use Elcreator\aZoho\Invoices\InvoiceBuilder;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Elcreator\aZoho\Testing\Fault;
use Illuminate\Config\Repository;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->app = azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $this->services = azohoServices($this->fake, azohoHttp($this->fake));
    $this->connection = azohoConnected($this->services, $this->fake);
    azohoInvoiceMappings($this->connection);
    $this->shop = azohoShop([azohoSimpleOrder()]);
    $this->delivery = fn (array $package = []) => azohoDelivery($this->services, $this->shop, $package);
    $this->order = fn ($event, array $package = []) => ($this->delivery)($package)->order($this->connection->id(), $event);
    $this->payment = fn ($event, array $package = []) => ($this->delivery)($package)->payment($this->connection->id(), $event);
    $this->onOrder = ['invoice' => ['trigger' => 'on_order']];
});

it('A3: delivering one capture three times makes one invoice and one event', function () {
    $event = azohoCapture();
    $outcomes = array_map(fn () => ($this->payment)($event), range(1, 3));
    $posts = array_filter($this->fake->writes('/books/v3/invoices'), fn ($call) => $call->method === 'POST');

    expect(array_unique(array_map(fn ($o) => $o->kind, $outcomes)))->toBe([DeliveryOutcome::SUCCEEDED])
        ->and($outcomes[2]->receipt)->toBe($outcomes[0]->receipt)
        ->and($posts)->toHaveCount(1)
        ->and(DB::table('afina_events')->where('event_type', 'InvoiceCreated')->count())->toBe(1);
});

it('invoices on the configured trigger only', function () {
    $created = azohoOrderEvent('OrderCreated');

    expect(($this->order)($created)->receipt['skipped'])->toBe('trigger')
        ->and(($this->payment)(azohoCapture(), ['payments' => ['export' => false]] + $this->onOrder)->receipt['skipped'])->toBe('trigger')
        // The payment of an order that is invoiced by another event waits for that invoice.
        ->and(($this->payment)(azohoCapture(), $this->onOrder)->code)->toBe('AZOHO_PAYMENT_INVOICE_MISSING')
        ->and($this->fake->calls())->toBe([])
        ->and(($this->order)($created, $this->onOrder)->receipt['trigger'])->toBe('on_order');
});

it('stops only the order with paid delivery while no shipping item is mapped', function () {
    azohoUnmap(MappingDomains::ACCOUNT, 'shipping', $this->connection->id());
    $this->shop->orders['814'] = azohoSimpleOrder(['localId' => '814', 'reference' => 'DEMO-814', 'deliveryRequired' => false,
        'shipping' => ['cost' => '0'], 'total' => new Money(10000, 'EUR')]);
    $paid = fn () => ($this->order)(azohoOrderEvent('OrderCreated'), $this->onOrder);
    $stopped = $paid();
    $free = ($this->order)(azohoOrderEvent('OrderCreated', '814'), $this->onOrder);
    azohoMapping(MappingDomains::ACCOUNT, 'shipping', AZOHO_SHIPPING_ITEM, $this->connection->id());

    expect([$stopped->kind, $stopped->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_SHIPPING_UNMAPPED'])
        ->and($free->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($paid()->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($this->fake->records('invoices'))->toHaveCount(2);
});

it('takes the trigger of the payment method before the default one', function () {
    azohoMapping(MappingDomains::TRIGGER, 'cod', 'manual', $this->connection->id());
    azohoMapping(MappingDomains::TRIGGER, 'default', 'on_order', $this->connection->id());
    $this->shop->orders['813'] = azohoSimpleOrder(['paymentMethod' => new PaymentMethod('cod')]);
    $this->shop->orders['814'] = azohoSimpleOrder(['localId' => '814', 'reference' => 'DEMO-814']);

    expect(($this->order)(azohoOrderEvent('OrderCreated'))->receipt['skipped'])->toBe('trigger')
        ->and(($this->payment)(azohoCapture(['813'], ['method_code' => 'cod']))->code)->toBe('AZOHO_PAYMENT_INVOICE_MISSING')
        ->and(($this->order)(azohoOrderEvent('OrderCreated', '814'))->receipt['trigger'])->toBe('on_order');
});

it('does not invoice the old orders aFina imports', function () {
    expect(($this->order)(azohoOrderEvent('OrderCreated', '813', ['backfill' => true]), $this->onOrder)->receipt)->toBe(['skipped' => 'backfill'])
        ->and($this->shop->reads)->toBe(0);
});

it('dates the invoice by the capture', function () {
    ($this->payment)(azohoCapture(), ['invoice' => ['date_source' => 'payment_date']]);

    // Captured at 23:30 UTC on the 9th, which is the 10th in Bratislava.
    expect(array_values($this->fake->records('invoices'))[0]['date'])->toBe('2026-12-10');
});

it('skips events and orders that are not its own', function () {
    $this->shop->orders['820'] = azohoSimpleOrder(['localId' => '820', 'source' => 'other']);
    $this->shop->orders['821'] = azohoSimpleOrder(['localId' => '821', 'environment' => 'test']);
    $own = azohoEvent('OrderUpdated', 'azoho', 'order', '813', []);

    expect(($this->order)($own)->receipt)->toBe(['skipped' => 'not_an_order'])
        ->and(($this->payment)(azohoCapture(['820']))->receipt['skipped'])->toBe('other_source')
        ->and(($this->payment)(azohoCapture(['821']))->receipt['skipped'])->toBe('other_environment')
        ->and(($this->payment)(azohoCapture(['999']))->receipt['skipped'])->toBe('order_not_found')
        ->and(($this->payment)(azohoCapture([]))->receipt)->toBe(['skipped' => 'no_order'])
        ->and(($this->order)(azohoOrderEvent())->receipt)->toBe(['skipped' => 'no_invoice', 'order' => '813'])
        ->and($this->fake->calls())->toBe([]);
});

it('waits while the connection is not active', function () {
    azohoConnections()->transitionStatus($this->connection->id(), 'needs_reauth');
    $outcome = ($this->payment)(azohoCapture());

    expect([$outcome->waits, $outcome->code])->toBe([true, DeliveryOutcome::INACTIVE]);
});

it('parks what the owner has to correct until a mapping or the order changes', function () {
    $this->shop->orders['813'] = azohoSimpleOrder(['total' => new Money(11000, 'EUR')]);
    $outcome = ($this->payment)(azohoCapture());

    expect($outcome->kind)->toBe(DeliveryOutcome::PARKED)
        ->and($outcome->code)->toMatch('/^AZOHO_[A-Z0-9_]*COST_MISMATCH$/')
        ->and(array_map(fn ($subject) => $subject instanceof Subject ? $subject->toArray() : $subject, $outcome->wakeOn))->toEqualCanonicalizing([
            Consumers::mappingSubject('live'),
            ['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => '813'],
        ]);
});

it('exports the other orders of a payment when one cannot be', function () {
    $this->shop->orders['814'] = azohoSimpleOrder(['localId' => '814', 'reference' => 'DEMO-814', 'total' => new Money(1, 'EUR')]);
    $this->shop->orders['815'] = azohoSimpleOrder(['localId' => '815', 'reference' => 'DEMO-815']);
    $outcome = ($this->payment)(azohoCapture(['814', '813', '815']));

    expect($outcome->kind)->toBe(DeliveryOutcome::PARKED)
        ->and(array_values(array_column($this->fake->records('invoices'), 'reference_number')))->toEqualCanonicalizing(['DEMO-813', 'DEMO-815']);
});

it('retries a lost answer rather than parking or failing it', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/invoices');

    expect(($this->payment)(azohoCapture())->kind)->toBe(DeliveryOutcome::RETRY)
        ->and(($this->payment)(azohoCapture())->receipt['adopted'])->toBeTrue();
});

it('registers consumers for exporting connections only, each with a minimal view', function () {
    $off = azohoConnection('off', ['organization_id' => '9', 'export_enabled' => false]);
    $disabled = azohoConnection('gone', ['organization_id' => '8', 'export_enabled' => true], 'disabled');
    $prefix = 'azoho/' . $this->connection->id();
    $config = new Repository(['cms' => ['settings' => ['aFina' => ['minimisation' => ['recipients' => [$prefix . '/payments.v1' => ['mode' => 'full']]]]]]]);
    $registry = new SubscriptionRegistry();
    $ids = (new Consumers(fn () => ($this->delivery)()))->register($registry, $config, [$this->connection, $off, $disabled]);
    $recipients = $config->get('cms.settings.aFina.minimisation.recipients');

    expect($ids)->toBe([$prefix . '/orders.v1', $prefix . '/payments.v1'])
        ->and($registry->handledConsumers())->toEqualCanonicalizing($ids)
        ->and($recipients[$ids[0]]['allow'])->toBe(['/environment', '/backfill'])
        ->and($recipients[$ids[1]])->toBe(['mode' => 'full']);
});

it('wakes a parked delivery when an aZoho mapping is saved', function () {
    $registry = new SubscriptionRegistry();
    $registry->register(new PaymentsSubscriber($this->connection->id(), fn () => ($this->delivery)()), $this->connection->id(), 'live');
    (new OutboxPublisher(new SubscriptionRegistry(), 'eu'))->publish(azohoOrderEvent());
    $later = '2099-01-01 00:00:00';
    $id = IntegrationEvent::newId();
    $row = ['id' => $id, 'consumer_id' => 'azoho/' . $this->connection->id() . '/payments.v1', 'event_id' => DB::table('afina_events')->value('event_id'), 'status' => DeliveryStatus::PARKED,
        'next_at' => $later, 'aggregate_key' => 'x', 'connection_id' => $this->connection->id(), 'environment' => 'live', 'stream_seq' => 1, 'created_at' => $later, 'updated_at' => $later];
    DB::table('afina_deliveries')->insert(array_intersect_key($row, array_flip(Schema::getColumnListing('afina_deliveries'))));
    Parking::remember(DB::connection(), $id, Subject::list([Consumers::mappingSubject('live')]));
    $mappings = new MappingRepository();
    Consumers::wakeOnMapping($mappings, new Parking());

    $mappings->put(new MappingChange('other.domain', 'a', 'b', '', 'live'));
    $untouched = DB::table('afina_deliveries')->value('next_at');
    $mappings->put(new MappingChange(MappingDomains::ITEM, 'sku:A', '1', '', 'live'));

    expect($untouched)->toBe($later)
        ->and(DB::table('afina_deliveries')->value('next_at'))->not->toBe($later);
});

it('does not invoice the history of payments a provider imports', function () {
    $event = azohoCapture(['813'], ['backfill' => true]);

    expect(($this->payment)($event)->receipt['skipped'])->toBe('backfill')
        ->and(Consumers::PAYMENTS_ALLOW)->toContain('/backfill')
        ->and($this->fake->records('invoices'))->toBe([]);
});

it('gives the minimiser the policies of its consumers even when it is resolved first', function () {
    $this->app->instance('config', new Repository(['cms' => ['settings' => ['aZoho' => ['enabled' => true], 'aFina' => []]]]));
    $this->app->singleton(SubscriptionRegistry::class);
    $this->app->singleton(Minimiser::class, fn ($app) => Minimiser::fromConfig((array) $app['config']->get('cms.settings.aFina.minimisation', [])));
    (new aZohoServiceProvider($this->app))->register();
    $minimiser = $this->app->make(Minimiser::class);
    $event = azohoCapture();
    $view = $minimiser->project(new EventRecord($event, 1, EventValidator::aggregateKey($event->source, $event->source_entity_type, $event->source_entity_id), 1, EventValidator::payloadHash($event->payload), 'eu'), 'azoho/' . $this->connection->id() . '/payments.v1');

    expect($view->event->payload['allocations'])->toBe($event->payload['allocations']);
});

it('wires the export in the service provider, and nothing while the package is off', function (bool $enabled) {
    $this->app->instance('config', new Repository(['cms' => ['settings' => ['aZoho' => ['enabled' => $enabled], 'aFina' => []]]]));
    $this->app->singleton(SubscriptionRegistry::class);
    $this->app->singleton(MappingRepository::class);
    $this->app->singleton(Parking::class, fn () => new Parking());
    $this->app->singleton(EventPublisher::class, fn ($app) => new OutboxPublisher($app->make(SubscriptionRegistry::class), 'eu'));
    $this->app->singleton(DocumentRegistry::class, fn ($app) => new DocumentRegistry($app->make(EventPublisher::class)));
    $this->app->singleton(OperationRunner::class, fn () => new DatabaseOperationRunner());
    $this->app->bind(\Elcreator\aFina\Commerce\OrderStatusHistoryInterface::class, fn () => new \Elcreator\aFina\Commerce\JournalOrderStatusHistory());
    $this->app->instance(Factory::class, new Factory());
    $this->app->singleton(\Elcreator\aFina\Finance\ProviderRegistry::class);
    $this->app->singleton(\Elcreator\aFina\Review\ReviewSources::class);
    $this->app->singleton(\Elcreator\aFina\Reconciliation\ReconciliationSources::class);
    $this->app->singleton(IssuerRegistry::class);
    $this->app->singleton(DocumentIssuers::class, fn ($app) => new DocumentIssuers($app->make(IssuerRegistry::class), fn () => [], new DocumentQueries(), new DeliveryOperations(), new CheckpointRepository()));
    (new aZohoServiceProvider($this->app))->register();

    expect($this->app->make(SubscriptionRegistry::class)->handledConsumers())->toHaveCount($enabled ? 2 : 0)
        ->and($this->app->make(\Elcreator\aFina\Finance\ProviderRegistry::class)->hasInternalSource('zoho'))->toBe($enabled)
        ->and($this->app->make(\Elcreator\aFina\Review\ReviewSources::class)->get('zoho') !== null)->toBe($enabled)
        ->and($this->app->make(\Elcreator\aFina\Reconciliation\ReconciliationSources::class)->get('zoho') !== null)->toBe($enabled)
        ->and($this->app->make(\Elcreator\aZoho\Sync\StatusPoller::class))->toBeInstanceOf(\Elcreator\aZoho\Sync\StatusPoller::class)
        ->and($this->app->make(InvoiceDelivery::class))->toBeInstanceOf(InvoiceDelivery::class)
        ->and($this->app->make(\Elcreator\aZoho\Issuer\AnswerWatch::class)->refresh())->toContain('live')
        ->and($this->app->make(\Elcreator\aZoho\Differences\DifferenceAcceptor::class))->toBeInstanceOf(\Elcreator\aZoho\Differences\DifferenceAcceptor::class);

    // The question about a customer moved in Zoho is asked by both, and its answer is offered.
    foreach ([InvoiceDelivery::class, \Elcreator\aZoho\Payments\PaymentImporter::class] as $asks) {
        expect((new ReflectionProperty($asks, 'links'))->getValue($this->app->make($asks)))->toBeInstanceOf(\Elcreator\aZoho\Contacts\CustomerLinks::class);
    }

    if ($enabled) {
        (new \Elcreator\aZoho\Review\Reviews($this->services['clients']->clock()))->raise($this->connection, \Elcreator\aZoho\Review\Reviews::CUSTOMER_CHANGED, 'zoho_contact:1:2', ['order' => '813']);
        expect(array_column($this->app->make(\Elcreator\aFina\Review\ReviewSources::class)->get('zoho')->open(1)[0]->actions, 'key'))->toBe(['relink', 'keep']);
    }
})->with([true, false]);

it('stays parked for every order of a payment that can still be corrected', function () {
    foreach (['813', '814'] as $id) {
        $this->shop->orders[$id] = azohoSimpleOrder(['localId' => $id, 'reference' => 'DEMO-' . $id, 'total' => new Money(1, 'EUR')]);
    }
    $this->shop->orders['812'] = azohoSimpleOrder(['localId' => '812', 'reference' => 'DEMO-812']);
    $events = new Dispatcher();
    $events->listen(InvoiceBuilder::PAYLOAD_EVENT, function (array &$payload, $order) {
        // Refused for good.
        $order->localId !== '812' ?: throw new RuntimeException('refused');
    });
    $delivery = azohoDelivery($this->services, $this->shop, [], $events);
    $refused = $delivery->payment($this->connection->id(), azohoCapture(['812']));
    $outcome = $delivery->payment($this->connection->id(), azohoCapture(['812', '813', '814']));
    $orders = array_values(array_filter(array_map(fn ($s) => $s->toArray(), $outcome->wakeOn), fn ($s) => $s['entity_type'] === 'order'));

    expect($refused->kind)->toBe(DeliveryOutcome::PERMANENT)
        ->and($outcome->kind)->toBe(DeliveryOutcome::PARKED)
        ->and(array_column($orders, 'entity_id'))->toEqualCanonicalizing(['813', '814']);
});
