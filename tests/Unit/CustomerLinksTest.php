<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Elcreator\aZoho\Contacts\CustomerLinks;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Payments\PaymentImporter;
use Elcreator\aZoho\Payments\PaymentRows;
use Elcreator\aZoho\Review\Reviews;
use Elcreator\aZoho\Review\ZohoReviewSource;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Support\Facades\DB;

const AZOHO_MERGED = '9000000000999';

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $this->services = azohoServices($this->fake, azohoHttp($this->fake));
    $this->connection = azohoConnected($this->services, $this->fake);
    azohoInvoiceMappings($this->connection);
    azohoMapping(MappingDomains::PAYMENT_MODE, 'stripe', 'creditcard', $this->connection->id());
    azohoMapping(MappingDomains::DEPOSIT_ACCOUNT, 'stripe', '9000000000902', $this->connection->id());
    $this->shop = azohoShop([azohoSimpleOrder(), azohoSimpleOrder(['localId' => '814', 'reference' => 'DEMO-814'])]);
    $this->export = fn (string $order): array => azohoInvoices($this->services, $this->shop)['exporter']->export($this->shop->orders[$order], $this->connection, 'on_order');
    $this->pay = fn (string $order = '813'): DeliveryOutcome => azohoDelivery($this->services, $this->shop)->payment($this->connection->id(), azohoCapture([$order]));
    $this->edit = function (string $kind, string $id, array $values): void {
        $records = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID][$kind];
        $records[$id] = $values + ($records[$id] ?? []);
    };
    // Two contacts merged in Zoho: the invoices of the one are the other's, and it is gone.
    $this->merge = function (array $into = [], bool $gone = true): string {
        $contacts = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['contacts'];
        $before = (string) ($this->link)()->external_id;
        $contacts[AZOHO_MERGED] = $into + ['contact_id' => AZOHO_MERGED, 'contact_name' => 'Merged'] + $contacts[$before];

        if ($gone) {
            unset($contacts[$before]);
        }

        foreach ($this->fake->records('invoices') as $invoice) {
            ($this->edit)('invoices', (string) $invoice['invoice_id'], ['customer_id' => AZOHO_MERGED]);
        }

        return $before;
    };
    $this->links = fn (): array => DB::table('afina_external_refs')->where('entity_type', 'zoho.books.contact')->where('detached_key', '')->orderBy('created_at')->get()->all();
    $this->link = fn (): object => ($this->links)()[0];
    $this->reviews = fn (string $status = 'open'): array => DB::table('azoho_reviews')->where(['code' => Reviews::CUSTOMER_CHANGED, 'status' => $status])->orderBy('id')->get()->all();
    $this->checked = [];
    $clock = $this->services['clients']->clock();
    $this->source = new ZohoReviewSource(static fn () => new Reviews($clock), static fn () => new PaymentRows($clock), fn () => true, function (string $id): void { $this->checked[] = $id; },
        relink: fn (string $id, array $details, string $actor, Closure $close) => azohoLinks($this->services, $this->shop)->relink(azohoConnections()->get($id), $details, $actor, $close));
    $this->decide = fn (string $action = ZohoReviewSource::RELINK, string $actor = 'manager:7') => $this->source->resolveWith($this->source->open(1)[0]->id, $action, $actor, 'merged by the accountant');
});

it('asks once for two merged contacts, and links the customer to the new one when a person says so', function () {
    $invoice = (string) ($this->export)('813')['invoice_id'];
    ($this->export)('814');
    $before = ($this->merge)();

    expect(($this->pay)()->code)->toBe('AZOHO_POLICY_INVOICE_CUSTOMER')->and(($this->pay)('814')->code)->toBe('AZOHO_POLICY_INVOICE_CUSTOMER');
    [$item] = $this->source->open(1);

    expect(($this->reviews)())->toHaveCount(1)
        ->and($item->details)->toMatchArray(['order' => '813', 'invoice_id' => $invoice, 'contact_before' => $before, 'contact_now' => AZOHO_MERGED])
        ->and($item->title . $item->remedy . implode('', array_map(fn ($a) => $a->label . $a->confirm, $item->actions)))->not->toContain('aZoho::')
        ->and($item->closableBy)->toBe(ReviewItem::CLOSABLE_ACTIONS_ONLY)
        ->and(array_column($item->actions, 'key'))->toBe([ZohoReviewSource::RELINK, ZohoReviewSource::KEEP])
        // Nothing follows Zoho by itself.
        ->and(($this->link)()->external_id)->toBe($before);

    $writes = count($this->fake->writes('/books/v3/*'));
    ($this->decide)();

    expect(count($this->fake->writes('/books/v3/*')))->toBe($writes)
        ->and(($this->links)())->toHaveCount(1)
        ->and(($this->link)()->external_id)->toBe(AZOHO_MERGED)
        ->and(json_decode(($this->link)()->metadata, true))->toBe(['currency' => 'EUR', 'adopted' => true, 'relinked_from' => $before, 'relinked_by' => 'manager:7'])
        ->and(DB::table('afina_external_refs')->where('external_id', $before)->value('detach_reason'))->toBe(CustomerLinks::RELINKED)
        ->and(($this->reviews)('resolved')[0])->toMatchObject(['action' => 'relink', 'closed_by' => 'manager:7', 'reason' => 'merged by the accountant'])
        ->and($this->checked)->toBe([$this->connection->id()])
        // The payments of both invoices go on, and a new invoice goes to the new contact.
        ->and([($this->pay)()->kind, ($this->pay)('814')->kind])->toBe([DeliveryOutcome::SUCCEEDED, DeliveryOutcome::SUCCEEDED]);

    $this->shop->orders['815'] = azohoSimpleOrder(['localId' => '815', 'reference' => 'DEMO-815']);
    expect($this->fake->record('invoices', (string) ($this->export)('815')['invoice_id'])['customer_id'])->toBe(AZOHO_MERGED)->and(($this->reviews)())->toBe([]);
});

it('links two customers of the shop to one contact when theirs were merged', function () {
    $this->shop->orders['814'] = azohoSimpleOrder(['localId' => '814', 'reference' => 'DEMO-814', 'customerId' => '99']);
    ($this->export)('813');
    ($this->export)('814');
    $second = (string) $this->fake->record('invoices', (string) DB::table('azoho_documents')->where('local_id', '814')->value('zoho_id'))['customer_id'];
    // The fake finds the first contact by its e-mail; the second customer had one of its own.
    if ($second === ($this->link)()->external_id) {
        DB::table('afina_external_refs')->where('entity_type', 'zoho.books.contact')->where('local_id', '99')->update(['external_id' => '9000000000888']);
    }
    ($this->merge)();
    ($this->pay)();
    ($this->pay)('814');
    expect(($this->reviews)())->toHaveCount(2);
    ($this->decide)();
    ($this->decide)();

    expect(array_column(($this->links)(), 'external_id'))->toBe([AZOHO_MERGED, AZOHO_MERGED])
        ->and([($this->pay)()->kind, ($this->pay)('814')->kind])->toBe([DeliveryOutcome::SUCCEEDED, DeliveryOutcome::SUCCEEDED]);
});

it('links the customer again where the contact was kept before contacts.per_currency was switched', function () {
    ($this->export)('813');
    $role = ($this->link)()->role;
    DB::table('afina_external_refs')->where('id', ($this->link)()->id)->update(['role' => '']);
    ($this->merge)();
    ($this->pay)();
    ($this->decide)();

    expect($role)->not->toBe('')
        ->and(array_column(($this->links)(), 'external_id', 'role'))->toEqualCanonicalizing(['' => AZOHO_MERGED, $role => AZOHO_MERGED])
        ->and(($this->pay)()->kind)->toBe(DeliveryOutcome::SUCCEEDED);

    // The next invoice takes that contact, and no other is made.
    $this->shop->orders['815'] = azohoSimpleOrder(['localId' => '815', 'reference' => 'DEMO-815']);
    $contacts = count($this->fake->records('contacts'));
    expect($this->fake->record('invoices', (string) ($this->export)('815')['invoice_id'])['customer_id'])->toBe(AZOHO_MERGED)->and($this->fake->records('contacts'))->toHaveCount($contacts);
});

it('does not link another customer who got the order after the question was asked', function () {
    ($this->export)('813');
    $before = ($this->merge)();
    ($this->pay)();
    // The other customer has the same old contact.
    DB::table('afina_external_refs')->insert(['local_id' => '99', 'id' => (string) \Illuminate\Support\Str::uuid()] + (array) ($this->link)());
    $this->shop->orders['813'] = azohoSimpleOrder(['customerId' => '99']);

    expect(fn () => ($this->decide)())->toThrow(ReviewException::class)
        ->and(array_column(($this->links)(), 'external_id'))->toBe([$before, $before]);

    // Asked anew about the customer the order has now, once.
    ($this->pay)();
    ($this->pay)();
    expect(($this->reviews)())->toHaveCount(1)->and(($this->reviews)('resolved'))->toHaveCount(1);
    ($this->decide)();
    expect(DB::table('afina_external_refs')->where('local_id', '99')->where('detached_key', '')->value('external_id'))->toBe(AZOHO_MERGED)
        ->and(DB::table('afina_external_refs')->where('external_id', $before)->where('detached_key', '')->count())->toBe(1);
});

it('does not close the question when a payment that is recorded already is told again', function () {
    ($this->export)('813');
    $paid = azohoCapture(['813']);
    $deliver = fn () => azohoDelivery($this->services, $this->shop)->payment($this->connection->id(), $paid);
    expect($deliver()->kind)->toBe(DeliveryOutcome::SUCCEEDED);
    ($this->merge)();
    // As a reading of the invoice asked.
    (new Reviews($this->services['clients']->clock()))->raise($this->connection, Reviews::CUSTOMER_CHANGED, 'zoho_contact:a:b', ['order' => '813']);

    expect($deliver()->kind)->toBe(DeliveryOutcome::SUCCEEDED)->and(($this->reviews)())->toHaveCount(1)->and(($this->reviews)('resolved'))->toBe([]);
});

it('leaves the decision to a person', function (string $action, string $actor) {
    ($this->export)('813');
    $before = ($this->merge)();
    ($this->pay)();

    expect(fn () => ($this->decide)($action, $actor))->toThrow(ReviewException::class, 'Only a person decides which contact')
        ->and(($this->reviews)())->toHaveCount(1)->and(($this->link)()->external_id)->toBe($before);

    foreach (['resolve', 'dismiss'] as $general) {
        expect(fn () => $this->source->{$general}($this->source->open(1)[0]->id, 'manager:7', ''))->toThrow(ReviewException::class);
    }
})->with([[ZohoReviewSource::RELINK, 'mcp:7'], [ZohoReviewSource::KEEP, 'mcp:7'], [ZohoReviewSource::RELINK, 'system']]);

it('keeps the link when a person says so, and asks again only about another invoice', function () {
    ($this->export)('813');
    ($this->export)('814');
    $before = ($this->merge)(gone: false);
    ($this->pay)();
    ($this->decide)(ZohoReviewSource::KEEP);

    expect(($this->pay)()->code)->toBe('AZOHO_POLICY_INVOICE_CUSTOMER')->and(($this->reviews)())->toBe([])->and(($this->link)()->external_id)->toBe($before);
    ($this->pay)('814');
    expect(($this->reviews)())->toHaveCount(1);
});

it('closes the question by itself once the invoice is given back in Zoho', function () {
    $invoice = (string) ($this->export)('813')['invoice_id'];
    $before = ($this->merge)(gone: false);
    ($this->pay)();
    ($this->edit)('invoices', $invoice, ['customer_id' => $before]);

    expect(($this->pay)()->kind)->toBe(DeliveryOutcome::SUCCEEDED)->and(($this->reviews)())->toBe([])->and(($this->reviews)('resolved')[0]->closed_by)->toBe(Reviews::ITSELF);
});

it('links nothing when Zoho or the shop shows something else than the person saw', function (Closure $change) {
    $invoice = (string) ($this->export)('813')['invoice_id'];
    $before = ($this->merge)(gone: false);
    ($this->pay)();
    $change($this, $invoice, $before);
    $links = array_column(($this->links)(), 'external_id');

    expect(fn () => ($this->decide)())->toThrow(ReviewException::class, 'cannot be linked')
        ->and(($this->reviews)())->toHaveCount(1)
        ->and(array_column(($this->links)(), 'external_id'))->toBe($links)->not->toContain(AZOHO_MERGED);
})->with([
    'the invoice moved on' => [fn ($t, $invoice, $before) => ($t->edit)('invoices', $invoice, ['customer_id' => $before])],
    'the contact is inactive' => [fn ($t) => ($t->edit)('contacts', AZOHO_MERGED, ['status' => 'inactive'])],
    'the contact is a vendor' => [fn ($t) => ($t->edit)('contacts', AZOHO_MERGED, ['contact_type' => 'vendor'])],
    'the contact has another currency' => [fn ($t) => ($t->edit)('contacts', AZOHO_MERGED, ['currency_code' => 'CZK'])],
    'the contact was deleted' => [function ($t) { unset($t->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['contacts'][AZOHO_MERGED]); }],
    'the customer was linked to another one meanwhile' => [fn () => DB::table('afina_external_refs')->where('entity_type', 'zoho.books.contact')->update(['external_id' => '9000000000777'])],
    'the order has another customer now' => [fn ($t) => $t->shop->orders['813'] = azohoSimpleOrder(['customerId' => '99'])],
    'the contact was erased in aFina' => [fn () => (new Elcreator\aFina\Privacy\Erasures())->remember('e-1', [AZOHO_MERGED])],
]);

it('asks also when a payment is entered in Zoho on the invoice of merged contacts, and records it after the decision', function () {
    $registry = new ProviderRegistry();
    $registry->registerInternalSource(PaymentImporter::SOURCE);
    $finance = new InternalPayments($registry, new OutboxPublisher(new SubscriptionRegistry(), 'eu'));
    $poll = function () use ($finance): void {
        $this->fake->advance(120);
        azohoPoller($this->services, $this->shop, [], $finance)->poll(azohoConnections()->get($this->connection->id()));
    };
    $invoice = (string) ($this->export)('813')['invoice_id'];
    $this->fake->advance(3600);
    ($this->merge)();
    $this->services['clients']->forConnection($this->connection)->post('/customerpayments', ['customer_id' => AZOHO_MERGED, 'payment_mode' => 'Bank Transfer', 'amount' => 123.0, 'date' => '2026-12-10',
        'invoices' => [['invoice_id' => $invoice, 'amount_applied' => 123.0]]]);
    $poll();

    expect(DB::table('afina_payments')->count())->toBe(0)->and(($this->reviews)())->toHaveCount(1);
    $item = array_values(array_filter($this->source->open(1), fn ($item) => $item->code === Reviews::CUSTOMER_CHANGED))[0];
    $this->source->resolveWith($item->id, ZohoReviewSource::RELINK, 'manager:7', '');
    $poll();

    expect((int) DB::table('afina_payments')->value('captured_minor'))->toBe(12300)->and($this->source->openCount())->toBe(0);
});

it('leaves the invoice made for the old contact to a person when its order is cancelled', function () {
    ($this->export)('813');
    ($this->merge)();
    ($this->pay)();
    ($this->decide)();
    $event = azohoOrderEvent('OrderUpdated');
    $this->shop->orders['813'] = azohoSimpleOrder(['status' => 9]);
    DB::table('afina_source_journal')->insert(['source' => 'scommerce', 'environment' => 'live', 'aggregate_key' => 'order:813', 'revision' => 1, 'mutation_key' => 'm1', 'event_id' => $event->event_id,
        'fingerprint' => 'f1', 'before' => json_encode(['status' => 3]), 'after' => json_encode(['status' => 9])]);

    expect(azohoDelivery($this->services, $this->shop)->order($this->connection->id(), $event)->code)->toBe('AZOHO_POLICY_CANCEL_INVOICE_CHANGED');
});
