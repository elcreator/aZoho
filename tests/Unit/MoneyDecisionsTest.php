<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\Parking;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Hooks\SoftEvents;
use Elcreator\aFina\Jobs\DatabaseTaskQueue;
use Elcreator\aFina\Jobs\JobHandlerRegistry;
use Elcreator\aFina\Jobs\JobTable;
use Elcreator\aFina\Jobs\TaskQueue;
use Elcreator\aFina\Operations\DatabaseOperationRunner;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aZoho\aZohoServiceProvider;
use Elcreator\aZoho\Jobs\StatusJob;
use Elcreator\aZoho\Payments\ExternalMoney;
use Elcreator\aZoho\Payments\MoneyDecisions;
use Elcreator\aZoho\Payments\PaymentImporter;
use Elcreator\aZoho\Payments\PaymentRows;
use Elcreator\aZoho\Review\Reviews;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    if (!ExternalMoney::available() || !ExternalMoney::current()) {
        $this->markTestSkipped('This aFina has no ledger calls of 0.1.84.');
    }

    $this->app = azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $this->services = azohoServices($this->fake, azohoHttp($this->fake));
    $this->connection = azohoConnected($this->services, $this->fake);
    azohoInvoiceMappings($this->connection);
    $this->shop = azohoShop([azohoSimpleOrder()]);
    $registry = new ProviderRegistry();
    $registry->registerInternalSource(PaymentImporter::SOURCE);
    $this->finance = new InternalPayments($registry, new OutboxPublisher(new SubscriptionRegistry(), 'eu'));
    $this->reads = 0;
    $this->poll = function (bool $parts = false): array {
        $this->fake->advance(120);

        return azohoPoller($this->services, $this->shop, ['payments' => ['import_parts' => $parts]], $this->finance)->poll(azohoConnections()->get($this->connection->id()));
    };
    $this->export = function (string $order = '813'): string {
        $this->shop->orders[$order] ??= azohoSimpleOrder(['localId' => $order, 'reference' => 'SK-' . $order]);
        $id = azohoInvoices($this->services, $this->shop)['exporter']->export($this->shop->orders[$order], $this->connection, 'on_order')['invoice_id'];
        $this->fake->advance(3600);

        return $id;
    };
    $this->enter = fn (string $invoice, float $amount): string => (string) $this->services['clients']->forConnection($this->connection)->post('/customerpayments', [
        'customer_id' => $this->fake->record('invoices', $invoice)['customer_id'], 'payment_mode' => 'Bank Transfer', 'amount' => $amount, 'date' => '2026-12-10',
        'invoices' => [['invoice_id' => $invoice, 'amount_applied' => $amount]]])->json('payment.payment_id');
    $this->edit = function (string $kind, string $id, array $values): void {
        $records = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID][$kind];
        $records[$id] = $values + $records[$id];
    };
    $this->touch = fn (string $invoice) => ($this->edit)('invoices', $invoice, ['last_modified_time' => $this->fake->now()->format('Y-m-d\TH:i:sO')]);
    $this->movement = fn (string $payment, string $invoice): object => DB::table(ExternalMoneyLedger::TABLE)->where(['remote_id' => $payment, 'allocation_id' => $invoice])->first();
    $this->row = fn (string $payment, string $invoice): object => DB::table('azoho_payments')->where(['payment_id' => $payment, 'invoice_id' => $invoice])->first();
    $this->decide = function (string $payment, string $invoice, string $action, string $order = '813'): void {
        $movement = ($this->movement)($payment, $invoice);
        azohoMoneyLedger($this->finance)->decide((int) $movement->id, (int) $movement->revision, $action, 'manager:1', 'bank statement', ['target' => 'scommerce:order:' . $order, 'confirm' => true]);
    };
    $this->waked = fn (string $order = '813'): int => DB::table('afina_wake_signals')
        ->where('subject_key', Subject::of(['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => $order])->key())->count();
    $this->forget = fn () => DB::table('afina_wake_signals')->delete();
    // The importer as the poller has it.
    $this->listener = function (): MoneyDecisions {
        $poller = azohoPoller($this->services, $this->shop, [], $this->finance);
        $importer = (new ReflectionProperty($poller, 'payments'))->getValue($poller);

        return new MoneyDecisions(new PaymentRows($this->services['clients']->clock()), $importer, fn (string $id) => azohoConnections()->get($id),
            fn (string $source, string $order) => (new Parking())->wake(['source' => $source, 'entity_type' => 'order', 'entity_id' => $order]),
            function (): void {
                $this->reads++;
            });
    };
    $this->event = fn (string $payment, string $invoice, array $o = []): array => $o + ['source' => 'zoho', 'connection_id' => $this->connection->id(), 'environment' => $this->connection->environment(),
        'organization' => (string) $this->connection->config()['organization_id'], 'kind' => 'payment', 'remote_id' => $payment, 'allocation_id' => $invoice,
        'movement_id' => ($this->movement)($payment, $invoice)->uuid, 'decision' => 'adopt', 'state' => 'adopted'];
    // A payment of a part, which waits in aFina's review.
    $this->waiting = function (): array {
        $invoice = ($this->export)();
        $payment = ($this->enter)($invoice, 23.0);
        ($this->poll)();
        ($this->forget)();
        expect(($this->row)($payment, $invoice)->status)->toBe('external');

        return [$payment, $invoice];
    };
    // A counted payment moved to the invoice of another order in Zoho.
    $this->moved = function (): array {
        $first = ($this->export)('813');
        $second = ($this->export)('814');
        $payment = ($this->enter)($first, 123.0);
        ($this->poll)();
        $applied = $this->fake->record('customerpayments', $payment)['invoices'][0];
        ($this->edit)('customerpayments', $payment, ['invoices' => [['invoice_id' => $second] + $applied]]);
        ($this->edit)('invoices', $first, ['balance' => 123.0, 'payment_made' => 0.0, 'status' => 'sent']);
        ($this->edit)('invoices', $second, ['balance' => 0.0, 'payment_made' => 123.0, 'status' => 'paid']);
        ($this->touch)($first);
        ($this->touch)($second);
        ($this->poll)();
        ($this->forget)();
        expect(($this->row)($payment, $first))->toMatchObject(['status' => 'captured', 'problem' => 'removed'])
            ->and(($this->row)($payment, $second)->status)->toBe('held')->and(($this->row)($payment, $second)->doubts)->toContain('moved:12300');

        return [$payment, $first, $second];
    };
});

afterEach(fn () => ExternalMoney::olderKernel(false));

it('takes over a payment a person counted, once, without a request to Zoho', function () {
    [$payment, $invoice] = ($this->waiting)();
    ($this->decide)($payment, $invoice, ExternalMoneyLedger::ADOPT);
    $calls = count($this->fake->calls());
    ($this->listener)()->handle(($this->event)($payment, $invoice));
    $row = ($this->row)($payment, $invoice);

    expect($row)->toMatchObject(['status' => 'captured', 'finance_payment_id' => DB::table('afina_payments')->value('uuid'), 'ledger_kind' => 'deposit', 'doubts' => null])
        ->and(($this->waked)())->toBe(1)->and($this->reads)->toBe(0)->and(count($this->fake->calls()))->toBe($calls);

    ($this->forget)();
    ($this->listener)()->handle(($this->event)($payment, $invoice));

    expect(($this->row)($payment, $invoice))->toEqual($row)->and(($this->waked)())->toBe(0)->and($this->reads)->toBe(0);
});

it('ends the same when the event is lost', function (string $action, string $status, bool $heard) {
    [$payment, $invoice] = ($this->waiting)();
    ($this->decide)($payment, $invoice, $action);
    $heard && ($this->listener)()->handle(($this->event)($payment, $invoice));
    ($this->touch)($invoice);
    ($this->poll)();

    expect(($this->row)($payment, $invoice)->status)->toBe($status)->and(DB::table('afina_payments')->count())->toBe($status === 'captured' ? 1 : 0)
        ->and(DB::table('azoho_reviews')->where('status', 'open')->count())->toBe(0);
})->with(['counted' => ['adopt', 'captured'], 'declined' => ['decline', 'dismissed']])->with(['heard' => [true], 'lost' => [false]]);

it('believes the ledger, not the event', function () {
    [$payment, $invoice] = ($this->waiting)();
    ($this->listener)()->handle(($this->event)($payment, $invoice));

    expect(($this->row)($payment, $invoice)->status)->toBe('external')->and(($this->waked)())->toBe(0);

    ($this->decide)($payment, $invoice, ExternalMoneyLedger::DECLINE);
    ($this->listener)()->handle(($this->event)($payment, $invoice));

    expect(($this->row)($payment, $invoice)->status)->toBe('dismissed')->and(($this->waked)())->toBe(0);
});

it('leaves an event alone that is not of a payment it knows', function (array $o) {
    [$payment, $invoice] = ($this->waiting)();
    ($this->decide)($payment, $invoice, ExternalMoneyLedger::ADOPT);
    ($this->listener)()->handle(($this->event)($payment, $invoice, $o));

    expect(($this->row)($payment, $invoice)->status)->toBe('external')->and(($this->waked)())->toBe(0)->and($this->reads)->toBe(0);
})->with([
    'connection' => [['connection_id' => '999']], 'environment' => [['environment' => 'other']], 'organization' => [['organization' => '1']], 'kind' => [['kind' => 'refund']],
    'payment' => [['remote_id' => '1']], 'invoice' => [['allocation_id' => '']], 'malformed' => [['remote_id' => ['x']]],
]);

it('does nothing with an aFina that cannot tell what the ledger holds', function () {
    [$payment, $invoice] = ($this->waiting)();
    ($this->decide)($payment, $invoice, ExternalMoneyLedger::ADOPT);
    ExternalMoney::olderKernel(true);
    ($this->listener)()->handle(($this->event)($payment, $invoice));

    expect(($this->row)($payment, $invoice)->status)->toBe('external');
});

it('closes its own question about a payment a person counted in aFina', function () {
    [$payment, $invoice] = ($this->waiting)();
    $row = ($this->row)($payment, $invoice);
    DB::table('azoho_payments')->where('id', $row->id)->update(['status' => 'held', 'doubts' => '["block:finance"]']);
    (new Reviews($this->services['clients']->clock()))->raise($this->connection, Reviews::PAYMENT_DECISION, PaymentImporter::subject($invoice, $payment), ['payment_id' => $payment]);
    ($this->decide)($payment, $invoice, ExternalMoneyLedger::ADOPT);
    ($this->listener)()->handle(($this->event)($payment, $invoice));

    expect(($this->row)($payment, $invoice)->status)->toBe('captured')->and(DB::table('azoho_reviews')->pluck('status')->all())->toBe(['resolved']);
});

it('wakes both orders when a person counts the payment for another one, and has the payments that still wait read again', function () {
    [$payment, $invoice] = ($this->waiting)();
    $other = ($this->enter)($invoice, 10.0);
    ($this->touch)($invoice);
    ($this->poll)();
    ($this->forget)();
    DB::table('azoho_documents')->update(['payments_next_at' => null]);
    // The order the person chose, as aFina keeps it.
    ($this->decide)($payment, $invoice, ExternalMoneyLedger::ADOPT);
    DB::table(ExternalMoneyLedger::TABLE)->where('remote_id', $payment)->update(['order_local_id' => '814']);
    ($this->listener)()->handle(($this->event)($payment, $invoice));

    expect([($this->waked)('813'), ($this->waked)('814')])->toBe([1, 1])->and($this->reads)->toBe(1)
        ->and(($this->row)($other, $invoice)->status)->toBe('external')
        ->and(DB::table('azoho_documents')->where('zoho_id', $invoice)->value('payments_next_at'))->not->toBeNull();
});

it('records a moved payment for its new order once a person took it out of the old one, also when the event is lost', function (bool $heard) {
    if (!ExternalMoney::tells()) {
        $this->markTestSkipped('With this aFina a payment taken out keeps its row.');
    }

    [$payment, $first, $second] = ($this->moved)();
    ($this->decide)($payment, $first, ExternalMoneyLedger::TAKE_OUT);
    $heard && ($this->listener)()->handle(($this->event)($payment, $first));

    expect(($this->row)($payment, $first)->status)->toBe($heard ? 'gone' : 'captured')->and($this->reads)->toBe($heard ? 1 : 0)->and(($this->waked)())->toBe((int) $heard);

    $heard || ($this->touch)($second);
    ($this->poll)();

    expect(($this->row)($payment, $first)->status)->toBe('gone')->and(($this->row)($payment, $second)->status)->toBe('captured')->and([($this->waked)('813'), ($this->waked)('814')])->toBe([1, 1])
        ->and(DB::table('azoho_reviews')->where('status', 'open')->count())->toBe(0)
        ->and(DB::table('afina_payments')->where('order_local_id', '814')->value('captured_minor'))->toEqual(12300);
})->with(['heard' => [true], 'lost' => [false]]);

it('asks nothing more about a payment taken out that is still on the invoice', function (bool $heard) {
    $invoice = ($this->export)();
    $payment = ($this->enter)($invoice, 123.0);
    ($this->poll)();
    ($this->edit)('customerpayments', $payment, ['customer_id' => 'other-customer']);
    ($this->touch)($invoice);
    ($this->poll)();
    ($this->decide)($payment, $invoice, ExternalMoneyLedger::TAKE_OUT);
    $heard && ($this->listener)()->handle(($this->event)($payment, $invoice));
    ($this->touch)($invoice);
    ($this->poll)();

    expect(($this->row)($payment, $invoice)->status)->toBe('captured')->and(DB::table('azoho_reviews')->count())->toBe(0);
})->with(['heard' => [true], 'lost' => [false]]);

it('tells the ledger of an amount Zoho changed before the person decided', function (bool $heard) {
    [$payment, $invoice] = ($this->waiting)();
    ($this->edit)('customerpayments', $payment, ['amount' => 20.0, 'invoices' => [['amount_applied' => 20.0] + $this->fake->record('customerpayments', $payment)['invoices'][0]]]);
    ($this->decide)($payment, $invoice, ExternalMoneyLedger::ADOPT);
    $heard && ($this->listener)()->handle(($this->event)($payment, $invoice));
    ($this->touch)($invoice);
    ($this->poll)();

    expect(($this->row)($payment, $invoice))->toMatchObject(['status' => 'captured', 'finance_payment_id' => DB::table('afina_payments')->value('uuid')])
        ->and(($this->movement)($payment, $invoice)->code)->toBe(ExternalMoneyLedger::CASH_CHANGED)
        ->and(DB::table('afina_payments')->pluck('captured_minor')->map(fn ($v) => (int) $v)->all())->toBe([2300]);
})->with(['heard' => [true], 'lost' => [false]]);

it('keeps a payment as recorded that the accountant settled otherwise', function () {
    [$payment, $first] = ($this->moved)();
    $row = ($this->row)($payment, $first);
    ($this->decide)($payment, $first, ExternalMoneyLedger::SETTLED);
    ($this->listener)()->handle(($this->event)($payment, $first));

    expect(($this->row)($payment, $first))->toEqual($row);
});

it('is called by aFina for a decision in its reviews', function () {
    if (!method_exists(SoftEvents::class, 'externalMoneyDecided')) {
        $this->markTestSkipped('This aFina does not tell of a decision.');
    }

    [$payment, $invoice] = ($this->waiting)();
    ($this->enter)($invoice, 10.0);
    ($this->touch)($invoice);
    ($this->poll)();
    ($this->forget)();
    $app = Container::getInstance();
    $app->instance('events', new Dispatcher($app));
    $app->singleton(OperationRunner::class, DatabaseOperationRunner::class);
    $app->instance(ExternalMoneyLedger::class, azohoMoneyLedger($this->finance));
    $app->instance(Elcreator\aFina\Events\EventPublisher::class, new OutboxPublisher(new SubscriptionRegistry(), 'eu'));
    $jobs = new JobHandlerRegistry();
    $app->instance(JobHandlerRegistry::class, $jobs);
    $app->instance(TaskQueue::class, new DatabaseTaskQueue($jobs));
    $provider = new aZohoServiceProvider($app);
    $provider->register();
    $provider->boot();
    $calls = count($this->fake->calls());
    ($this->decide)($payment, $invoice, ExternalMoneyLedger::ADOPT);

    expect(MoneyDecisions::EVENT)->toBe(SoftEvents::EXTERNAL_MONEY_DECIDED . '.zoho')
        ->and(($this->row)($payment, $invoice)->status)->toBe('captured')->and(($this->waked)())->toBe(1)
        ->and(DB::table(JobTable::TABLE)->pluck('job_type')->all())->toBe([StatusJob::TYPE])->and(count($this->fake->calls()))->toBe($calls);
});
