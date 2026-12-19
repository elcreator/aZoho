<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Events\Money;
use Elcreator\aZoho\Delivery\Consumers;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Payments\PaymentExporter;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Elcreator\aZoho\Testing\Fault;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $this->services = azohoServices($this->fake, azohoHttp($this->fake));
    $this->connection = azohoConnected($this->services, $this->fake);
    azohoInvoiceMappings($this->connection);
    $this->shop = azohoShop([azohoSimpleOrder()]);
    $this->pay = fn ($event, array $package = []) => azohoDelivery($this->services, $this->shop, $package)->payment($this->connection->id(), $event);
    $this->map = fn (string $domain, string $key, string $value) => azohoMapping($domain, $key, $value, $this->connection->id());
    $this->invoices = fn () => array_values($this->fake->records('invoices'));
    $this->payments = fn () => array_values($this->fake->records('customerpayments'));
    $this->posts = fn () => count(array_filter($this->fake->writes('/books/v3/customerpayments'), fn ($call) => $call->method === 'POST'));
});

/** A capture of order 813 with another identity and amount. */
function azohoPart(int $minor, string $fact, array $payload = []): Elcreator\aFina\Events\IntegrationEvent
{
    return azohoCapture(['813'], $payload + ['fact_id' => $fact, 'provider_ref' => 'ch_' . $fact, 'amount_minor' => $minor,
        'allocations' => [['commerce_source' => 'scommerce', 'order_local_id' => '813', 'amount_minor' => $minor]]]);
}

it('records a payment on the invoice, which is paid then', function () {
    ($this->map)(MappingDomains::PAYMENT_MODE, 'stripe', 'creditcard');
    ($this->map)(MappingDomains::DEPOSIT_ACCOUNT, 'stripe', '9000000000902');
    $outcome = ($this->pay)(azohoCapture());
    [$invoice] = ($this->invoices)();
    [$payment] = ($this->payments)();

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and([$invoice['status'], $invoice['balance']])->toEqual(['paid', 0.0])
        ->and($payment)->toMatchArray([
            'customer_id' => $invoice['customer_id'],
            'payment_mode' => 'creditcard',
            'account_id' => '9000000000902',
            'amount' => 123.0,
            'unused_amount' => 0.0,
            'reference_number' => 'ch_demo_1',
            'description' => 'stripe ch_demo_1 / order DEMO-813 #f82d3f030039',
            // Captured at 23:30 UTC on the 9th, which is the 10th in Bratislava.
            'date' => '2026-12-10',
        ])
        ->and($payment['invoices'][0])->toMatchArray(['invoice_id' => $invoice['invoice_id'], 'amount_applied' => 123.0])
        ->and($payment)->not->toHaveKey('exchange_rate')
        ->and($outcome->receipt)->toMatchArray(['invoice_id' => $invoice['invoice_id'], 'status' => 'paid'])
        ->and($outcome->receipt['payment'])->toMatchArray(['payment_id' => $payment['payment_id'], 'amount' => '123.00', 'mode' => 'creditcard', 'excess' => null])
        ->and((float) DB::table('azoho_documents')->value('balance'))->toBe(0.0);
});

it('A4: records one payment however often and however interrupted it is delivered', function (Closure $interrupt) {
    $interrupt($this);
    $event = azohoCapture();

    foreach (range(1, 4) as $_) {
        $last = ($this->pay)($event);
    }

    expect($last->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->payments)())->toHaveCount(1)
        ->and(($this->invoices)()[0]['status'])->toBe('paid');
})->with([
    'repeated' => [fn () => null],
    'answer lost' => [fn ($t) => $t->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/customerpayments')],
    'the binding lost' => [function ($t) {
        ($t->pay)(azohoCapture());
        DB::table('afina_external_refs')->where('entity_type', PaymentExporter::ENTITY)->delete();
    }],
]);

it('does not send again while Zoho holds two payments that could be the lost one', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/customerpayments');
    ($this->pay)(azohoCapture());
    $org = FakeZohoBooks::ORGANIZATION_ID;
    $twin = ($this->payments)()[0];
    $this->fake->state()->organizations[$org]['customerpayments']['777'] = ['payment_id' => '777'] + $twin;
    $outcome = ($this->pay)(azohoCapture());

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_OPERATION_IN_DOUBT_AMBIGUOUS'])
        ->and(($this->posts)())->toBe(1);
});

it('tells two captures apart that share reference, day and amount', function () {
    $half = fn (string $fact) => azohoPart(6150, $fact, ['provider_ref' => 'ch_same']);
    ($this->pay)($half('first'));
    // Never reached Zoho, so what is there is the first one.
    $this->fake->inject(Fault::timeout(), 'POST', '/books/v3/customerpayments');
    ($this->pay)($half('second'));
    $outcome = ($this->pay)($half('second'));

    expect($outcome->receipt['payment']['adopted'])->toBeFalse()
        ->and(($this->payments)())->toHaveCount(2)
        ->and(($this->invoices)()[0]['status'])->toBe('paid');
});

it('asks before it sends again when a payment entered by hand may be the lost one', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/customerpayments');
    ($this->pay)(azohoCapture());
    $payments = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['customerpayments'];
    $payments[array_key_first($payments)]['description'] = 'by hand';
    $outcome = ($this->pay)(azohoCapture());

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_OPERATION_IN_DOUBT_AMBIGUOUS'])
        ->and(($this->posts)())->toBe(1);
});

it('runs again when Zoho does not answer for the paid invoice', function () {
    ($this->pay)(azohoCapture());
    DB::table('azoho_documents')->update(['status' => 'sent', 'balance' => 123]);
    $this->fake->inject(Fault::serverError(503), 'GET', '/books/v3/invoices/*', times: 10);
    $outcome = ($this->pay)(azohoCapture());
    $this->fake->clearFaults();

    expect($outcome->kind)->toBe(DeliveryOutcome::RETRY)
        ->and(($this->pay)(azohoCapture())->receipt['status'])->toBe('paid')
        ->and(($this->posts)())->toBe(1);
});

it('records the share of the other orders when one of them was cancelled before its invoice', function () {
    $this->shop->orders['814'] = azohoSimpleOrder(['localId' => '814', 'reference' => 'DEMO-814', 'status' => 9]);
    $outcome = ($this->pay)(azohoCapture(['813', '814']));

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt['orders'][1])->toBe(['skipped' => 'azoho.order.not_exportable', 'order' => '814'])
        ->and($outcome->receipt['payment'])->toMatchArray(['amount' => '123.00', 'excess' => null])
        ->and(($this->invoices)())->toHaveCount(1)
        ->and(($this->invoices)()[0]['status'])->toBe('paid');
});

it('takes a payment of another amount, day or customer for no answer of its own', function (array $other) {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/customerpayments');
    ($this->pay)(azohoCapture());
    $payments = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['customerpayments'];
    $mine = array_key_first($payments);
    $payments['777'] = $other + ['payment_id' => '777'] + $payments[$mine];
    $outcome = ($this->pay)(azohoCapture());

    expect($outcome->receipt['payment'])->toMatchArray(['payment_id' => (string) $mine, 'adopted' => true])
        ->and(($this->posts)())->toBe(1);
})->with(['amount' => [['amount' => 5.0]], 'day' => [['date' => '2026-12-01']], 'customer' => [['customer_id' => '42']]]);

it('records a deposit and the rest as two payments of one invoice', function () {
    ($this->pay)(azohoPart(4000, 'deposit-1', ['ledger_kind' => 'deposit']));
    $half = ($this->invoices)()[0];
    ($this->pay)(azohoPart(8300, 'final-1'));

    expect([$half['status'], $half['balance']])->toEqual(['partially_paid', 83.0])
        ->and(($this->invoices)())->toHaveCount(1)
        ->and(($this->invoices)()[0]['status'])->toBe('paid')
        ->and(array_column(($this->payments)(), 'amount'))->toEqual([40.0, 83.0]);
});

it('keeps what was paid too much as credit of the customer, or parks it', function (string $policy, string $kind, int $payments) {
    $outcome = ($this->pay)(azohoPart(13000, 'much'), ['payments' => ['on_overpayment' => $policy]]);

    expect($outcome->kind)->toBe($kind)
        ->and(($this->payments)())->toHaveCount($payments);

    if ($payments === 1) {
        expect(($this->payments)()[0]['unused_amount'])->toEqual(7.0)
            ->and($outcome->receipt['payment']['excess'])->toBe('7.00');
    } else {
        expect($outcome->code)->toBe('AZOHO_POLICY_OVERPAYMENT');
    }
})->with([['record_excess', DeliveryOutcome::SUCCEEDED, 1], ['park', DeliveryOutcome::PARKED, 0]]);

it('parks a payment for an invoice that is paid already, e.g. by hand', function () {
    ($this->pay)(azohoCapture());
    $outcome = ($this->pay)(azohoPart(12300, 'again'));

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_OVERPAYMENT'])
        ->and(($this->payments)())->toHaveCount(1);
});

it('replays a recorded payment even when excess is to be parked', function () {
    $package = ['payments' => ['on_overpayment' => 'park']];
    ($this->pay)(azohoCapture(), $package);
    DB::table('afina_external_refs')->where('entity_type', PaymentExporter::ENTITY)->delete();

    expect(($this->pay)(azohoCapture(), $package)->kind)->toBe(DeliveryOutcome::SUCCEEDED);
});

it('keeps the invoice and parks the payment until the mode and the account are mapped', function (string $domain, string $code) {
    $row = DB::table('afina_mappings')->where('domain', $domain);
    $row->delete();
    $outcome = ($this->pay)(azohoCapture());

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, $code])
        ->and(array_map(fn ($s) => $s->toArray(), $outcome->wakeOn))->toContain(Consumers::mappingSubject('live'))
        ->and(($this->invoices)()[0]['status'])->toBe('sent');

    ($this->map)($domain, 'stripe', $domain === MappingDomains::PAYMENT_MODE ? 'creditcard' : '9000000000901');
    expect(($this->pay)(azohoCapture())->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->invoices)())->toHaveCount(1)
        ->and(($this->invoices)()[0]['status'])->toBe('paid');
})->with([
    [MappingDomains::PAYMENT_MODE, 'AZOHO_PAYMENT_MODE_UNMAPPED'],
    [MappingDomains::DEPOSIT_ACCOUNT, 'AZOHO_DEPOSIT_ACCOUNT_UNMAPPED'],
]);

it('lets Zoho or the configured account take the money when the owner allows it', function (?string $default) {
    DB::table('afina_mappings')->where('domain', MappingDomains::DEPOSIT_ACCOUNT)->delete();
    ($this->pay)(azohoCapture(), ['payments' => ['allow_default_account' => true, 'default_account_id' => $default]]);

    expect(($this->payments)()[0]['account_id'] ?? null)->toBe($default);
})->with([null, '9000000000902']);

it('waits for the invoice of an order that is invoiced later', function () {
    $manual = ['invoice' => ['trigger' => 'manual'], 'payments' => ['defer_max_days' => 10]];
    $outcome = ($this->pay)(azohoCapture(), $manual);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_PAYMENT_INVOICE_MISSING'])
        ->and($outcome->until?->format('Y-m-d'))->toBe('2026-12-20')
        ->and(array_map(fn ($s) => $s->toArray(), $outcome->wakeOn))->toContain(Consumers::invoiceSubject('scommerce', '813'));

    azohoInvoices($this->services, $this->shop)['exporter']->export(azohoSimpleOrder(), $this->connection, 'manual');
    expect(($this->invoices)()[0]['status'])->toBe('draft')
        ->and(($this->pay)(azohoCapture(), $manual)->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->invoices)()[0]['status'])->toBe('paid');
});

it('never waits for an invoice its own run exported, which would wake it at once', function (array $orders, ?string $unmapped, array $waits) {
    $this->shop->orders['814'] = azohoSimpleOrder(['localId' => '814', 'reference' => 'DEMO-814']);
    $unmapped === null ?: DB::table('afina_mappings')->where('domain', $unmapped)->delete();
    // Only the first order has an invoice, when the trigger is by hand.
    $package = $unmapped === null ? ['invoice' => ['trigger' => 'manual']] : [];
    $unmapped !== null ?: azohoInvoices($this->services, $this->shop)['exporter']->export(azohoSimpleOrder(), $this->connection, 'manual');
    $outcome = ($this->pay)(azohoCapture($orders), $package);
    $invoices = array_values(array_filter(array_map(fn ($s) => $s->toArray(), $outcome->wakeOn), fn ($s) => $s['entity_type'] === 'azoho_order_invoice'));

    expect($outcome->kind)->toBe(DeliveryOutcome::PARKED)
        ->and(array_column($invoices, 'entity_id'))->toBe($waits);
})->with([
    'a mapping is missing' => [['813'], MappingDomains::PAYMENT_MODE, []],
    'another order has no invoice' => [['813', '814'], null, ['scommerce-814']],
]);

it('waits for the invoice of an order with the longest id aFina takes', function () {
    [$one, $two] = array_map(fn (string $end) => Consumers::invoiceSubject('scommerce', str_repeat('9', 190) . $end), ['1', '2']);

    expect(Elcreator\aFina\Delivery\Subject::of($one)->toArray())->toBe($one)
        ->and($one)->not->toBe($two)
        ->and(Consumers::invoiceSubject('scommerce', '813')['entity_id'])->toBe('scommerce-813');
});

it('tells on every export that the order has its invoice, so a waiting payment goes on even after a crash', function () {
    $orders = [];
    $exporter = azohoInvoices($this->services, $this->shop, onCreated: function ($order) use (&$orders) { $orders[] = $order->localId; })['exporter'];
    $exporter->export(azohoSimpleOrder(), $this->connection, 'on_order');
    $exporter->export(azohoSimpleOrder(), $this->connection, 'on_order');

    expect($orders)->toBe(['813', '813']);
});

it('leaves a draft to the accountant', function (array $package, ?Closure $change) {
    $exporter = azohoInvoices($this->services, $this->shop)['exporter'];
    $exporter->export(azohoSimpleOrder(), $this->connection, 'manual');
    $change === null ?: $change();
    $outcome = ($this->pay)(azohoCapture(), $package + ['invoice' => ['trigger' => 'manual']]);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_PAYMENT_ON_DRAFT'])
        ->and(($this->invoices)()[0]['status'])->toBe('draft')
        ->and(($this->payments)())->toBe([]);
})->with([
    'not allowed' => [['payments' => ['finalize_draft_on_payment' => false]], null],
    'differs from the order' => [[], fn () => DB::table('azoho_documents')->update(['drift_flag' => true])],
]);

it('brings a draft up to its order before it is sent and paid', function () {
    azohoInvoices($this->services, $this->shop)['exporter']->export(azohoSimpleOrder(), $this->connection, 'manual');
    // The payment overtakes the OrderUpdated of this change.
    $this->shop->orders['813'] = azohoSimpleOrder(['total' => new Money(22300, 'EUR'), 'lines' => [azohoLine(['quantity' => '2', 'lineTotal' => new Money(20000, 'EUR')])]]);
    $outcome = ($this->pay)(azohoPart(22300, 'all'), ['invoice' => ['trigger' => 'manual']]);
    [$invoice] = ($this->invoices)();

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and([$invoice['total'], $invoice['status']])->toEqual([223.0, 'paid']);
});

it('sends none of the drafts of a payment when one of them was edited in Zoho to another total', function () {
    $this->shop->orders['814'] = azohoSimpleOrder(['localId' => '814', 'reference' => 'DEMO-814']);
    $exporter = azohoInvoices($this->services, $this->shop)['exporter'];
    array_map(fn ($order) => $exporter->export($order, $this->connection, 'manual'), $this->shop->orders);
    $invoices = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'];
    $edited = array_key_last($invoices);
    $invoices[$edited] = ['total' => 100.0, 'balance' => 100.0] + $invoices[$edited];
    $outcome = ($this->pay)(azohoCapture(['813', '814']), ['invoice' => ['trigger' => 'manual']]);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_PAYMENT_ON_DRAFT'])
        ->and(array_column(($this->invoices)(), 'status'))->toBe(['draft', 'draft'])
        ->and(($this->payments)())->toBe([]);
});

it('shows an invoice the accountant edited and sent before its payment as issued in aFina', function () {
    azohoInvoices($this->services, $this->shop)['exporter']->export(azohoSimpleOrder(), $this->connection, 'manual');
    $invoices = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'];
    $id = array_key_first($invoices);
    $invoices[$id] = ['status' => 'sent', 'total' => 120.0, 'balance' => 120.0] + $invoices[$id];
    $outcome = ($this->pay)(azohoPart(12000, 'all'), ['invoice' => ['trigger' => 'manual']]);
    $document = DB::table('afina_documents')->first();

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($invoices[$id]['status'])->toBe('paid')
        ->and($document->lifecycle)->toBe('issued')
        ->and((float) DB::table('azoho_documents')->value('total'))->toBe(120.0);
});

it('goes on with a draft edited in Zoho once its total is the one of the order again', function () {
    azohoInvoices($this->services, $this->shop)['exporter']->export(azohoSimpleOrder(), $this->connection, 'manual');
    $invoices = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'];
    $id = array_key_first($invoices);
    $kinds = [];

    foreach ([100.0, 123.0] as $total) {
        $invoices[$id] = ['total' => $total, 'balance' => $total] + $invoices[$id];
        $kinds[] = ($this->pay)(azohoCapture(), ['invoice' => ['trigger' => 'manual']])->kind;
    }

    expect($kinds)->toBe([DeliveryOutcome::PARKED, DeliveryOutcome::SUCCEEDED])
        ->and($invoices[$id]['status'])->toBe('paid')
        ->and(($this->payments)())->toHaveCount(1);
});

it('keeps what the accountant changed in a draft whose order changed too', function () {
    azohoInvoices($this->services, $this->shop)['exporter']->export(azohoSimpleOrder(), $this->connection, 'manual');
    $invoices = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'];
    $id = array_key_first($invoices);
    $invoices[$id] = ['total' => 100.0, 'balance' => 100.0] + $invoices[$id];
    $this->shop->orders['813'] = azohoSimpleOrder(['total' => new Money(22300, 'EUR'), 'lines' => [azohoLine(['quantity' => '2', 'lineTotal' => new Money(20000, 'EUR')])]]);

    foreach (range(1, 2) as $_) {
        $outcome = ($this->pay)(azohoPart(22300, 'all'), ['invoice' => ['trigger' => 'manual']]);

        expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_PAYMENT_ON_DRAFT'])
            ->and([$invoices[$id]['total'], $invoices[$id]['status']])->toBe([100.0, 'draft']);
    }
});

it('keeps a draft that differs from its order when drafts are not updated', function () {
    azohoInvoices($this->services, $this->shop)['exporter']->export(azohoSimpleOrder(), $this->connection, 'manual');
    $this->shop->orders['813'] = azohoSimpleOrder(['total' => new Money(22300, 'EUR'), 'lines' => [azohoLine(['quantity' => '2', 'lineTotal' => new Money(20000, 'EUR')])]]);
    $outcome = ($this->pay)(azohoPart(22300, 'all'), ['invoice' => ['trigger' => 'manual'], 'policy' => ['update_draft' => false]]);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_PAYMENT_ON_DRAFT'])
        ->and(($this->invoices)()[0]['status'])->toBe('draft');
});

it('leaves the draft alone when its payment cannot be recorded', function (array $payment, array $package, ?string $unmapped, string $code) {
    azohoInvoices($this->services, $this->shop)['exporter']->export(azohoSimpleOrder(), $this->connection, 'manual');
    $unmapped === null ?: DB::table('afina_mappings')->where('domain', $unmapped)->delete();
    $outcome = ($this->pay)(azohoCapture(['813'], $payment), $package + ['invoice' => ['trigger' => 'manual']]);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, $code])
        ->and(($this->invoices)()[0]['status'])->toBe('draft')
        ->and(($this->payments)())->toBe([]);
})->with([
    'mode' => [[], [], MappingDomains::PAYMENT_MODE, 'AZOHO_PAYMENT_MODE_UNMAPPED'],
    'account' => [[], [], MappingDomains::DEPOSIT_ACCOUNT, 'AZOHO_DEPOSIT_ACCOUNT_UNMAPPED'],
    'currency' => [['currency' => 'CZK'], [], null, 'AZOHO_PAYMENT_CURRENCY_MISMATCH'],
    'too much' => [['amount_minor' => 13000], ['payments' => ['on_overpayment' => 'park']], null, 'AZOHO_POLICY_OVERPAYMENT'],
]);

it('records nothing on an invoice voided or deleted in Zoho', function (Closure $gone) {
    $exporter = azohoInvoices($this->services, $this->shop)['exporter'];
    $exporter->export(azohoSimpleOrder(), $this->connection, 'on_order');
    $gone($this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices']);
    $outcome = ($this->pay)(azohoCapture(), ['invoice' => ['trigger' => 'on_order']]);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_PAYMENT_ON_VOID'])
        ->and(($this->payments)())->toBe([]);
})->with([
    'void' => [function (array &$invoices) { $invoices[array_key_first($invoices)]['status'] = 'void'; }],
    'deleted' => [function (array &$invoices) { $invoices = []; }],
]);

it('parks money in another currency than the invoice', function () {
    $outcome = ($this->pay)(azohoCapture(['813'], ['currency' => 'CZK']));

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_PAYMENT_CURRENCY_MISMATCH'])
        ->and(($this->payments)())->toBe([]);
});

it('pays in a foreign currency at the rate of the invoice', function (string $source, bool $sent) {
    $this->shop->orders['813'] = azohoSimpleOrder(['currency' => 'CZK', 'total' => new Money(12300, 'CZK'), 'lines' => [azohoLine(['unitPrice' => new Money(10000, 'CZK'), 'lineTotal' => new Money(10000, 'CZK')])]]);
    ($this->pay)(azohoCapture(['813'], ['currency' => 'CZK']), ['fx' => ['source' => 'fixed', 'fixed_rates' => ['CZK' => 0.04], 'payment_rate_source' => $source]]);

    expect(array_key_exists('exchange_rate', ($this->payments)()[0]))->toBe($sent);

    if ($sent) {
        expect(($this->payments)()[0]['exchange_rate'])->toEqual(0.04);
    }
})->with([['invoice', true], ['zoho', false]]);

it('parks one foreign payment of invoices at different rates, unless Zoho chooses the rate', function (string $source, string $kind) {
    $czk = fn (string $id) => azohoSimpleOrder(['localId' => $id, 'reference' => 'DEMO-' . $id, 'currency' => 'CZK', 'total' => new Money(12300, 'CZK'),
        'lines' => [azohoLine(['unitPrice' => new Money(10000, 'CZK'), 'lineTotal' => new Money(10000, 'CZK')])]]);
    $fx = fn (float $rate) => ['fx' => ['source' => 'fixed', 'fixed_rates' => ['CZK' => $rate], 'payment_rate_source' => $source]];
    $this->shop->orders = ['813' => $czk('813'), '814' => $czk('814')];
    azohoInvoices($this->services, $this->shop, $fx(0.04))['exporter']->export($this->shop->orders['813'], $this->connection, 'on_order');
    $outcome = ($this->pay)(azohoCapture(['813', '814'], ['currency' => 'CZK']), $fx(0.05));

    expect($outcome->kind)->toBe($kind)
        ->and(($this->payments)())->toHaveCount($kind === DeliveryOutcome::PARKED ? 0 : 1);
})->with([['invoice', DeliveryOutcome::PARKED], ['zoho', DeliveryOutcome::SUCCEEDED]]);

it('parks a foreign payment when the rate of an invoice is unknown', function (array $unknown) {
    $czk = fn (string $id) => azohoSimpleOrder(['localId' => $id, 'reference' => 'DEMO-' . $id, 'currency' => 'CZK', 'total' => new Money(12300, 'CZK'),
        'lines' => [azohoLine(['unitPrice' => new Money(10000, 'CZK'), 'lineTotal' => new Money(10000, 'CZK')])]]);
    $fx = ['fx' => ['source' => 'fixed', 'fixed_rates' => ['CZK' => 0.04]]];
    $this->shop->orders = ['813' => $czk('813'), '814' => $czk('814')];
    $export = azohoInvoices($this->services, $this->shop, $fx)['exporter'];
    array_map(fn ($order) => $export->export($order, $this->connection, 'on_order'), $this->shop->orders);
    $invoices = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'];

    foreach ($unknown as $position) {
        unset($invoices[array_keys($invoices)[$position]]['exchange_rate']);
    }

    $outcome = ($this->pay)(azohoCapture(['813', '814'], ['currency' => 'CZK']), $fx);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_PAYMENT_RATE'])
        ->and(($this->payments)())->toBe([]);
})->with(['of the first' => [[0]], 'of the second' => [[1]], 'of both' => [[0, 1]]]);

it('parks a payment that does not say how much is for each of its orders', function (array $shares, array $other) {
    $this->shop->orders['814'] = azohoSimpleOrder($other + ['localId' => '814', 'reference' => 'DEMO-814']);
    $outcome = ($this->pay)(azohoCapture(['813', '814'], ['allocations' => array_map(
        static fn (string $id, ?int $share) => ['commerce_source' => 'scommerce', 'order_local_id' => $id] + ($share === null ? [] : ['amount_minor' => $share]), ['813', '814'], $shares)]));

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_SPLIT_PAYMENT'])
        ->and(($this->payments)())->toBe([]);
})->with(['one unknown' => [[12300, null]], 'both unknown' => [[null, null]]])->with(['both invoiced' => [[]], 'one cancelled' => [['status' => 9]]]);

it('takes all of the payment for its only order when the allocation has no amount', function () {
    ($this->pay)(azohoCapture(['813'], ['allocations' => [['commerce_source' => 'scommerce', 'order_local_id' => '813']]]));

    expect(($this->payments)()[0]['amount'])->toEqual(123.0)
        ->and(($this->invoices)()[0]['status'])->toBe('paid');
});

it('records one payment for several orders of one customer', function () {
    $this->shop->orders['814'] = azohoSimpleOrder(['localId' => '814', 'reference' => 'DEMO-814']);
    $outcome = ($this->pay)(azohoCapture(['813', '814']));

    expect(($this->payments)())->toHaveCount(1)
        ->and(($this->payments)()[0]['amount'])->toEqual(246.0)
        ->and(($this->payments)()[0]['invoices'])->toHaveCount(2)
        ->and(array_column(($this->invoices)(), 'status'))->toBe(['paid', 'paid'])
        ->and($outcome->receipt['orders'])->toHaveCount(2);
});

it('parks a payment it would have to split', function (array $other) {
    $this->shop->orders['814'] = azohoSimpleOrder($other + ['localId' => '814', 'reference' => 'DEMO-814']);
    $outcome = ($this->pay)(azohoCapture(['813', '814']));

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_SPLIT_PAYMENT'])
        ->and(($this->payments)())->toBe([]);
})->with(['of another system' => [['source' => 'other']], 'of another customer' => [['customerId' => '99', 'customer' => ['type' => 'person', 'name' => 'Other Buyer', 'email' => 'other.buyer@example.test']]]]);

it('invoices an order Zoho collected the money of, without recording that money again', function () {
    $outcome = ($this->pay)(azohoCapture(['813'], ['provider' => 'zoho']));

    expect($outcome->receipt)->toMatchArray(['trigger' => 'on_payment', 'status' => 'sent'])->not->toHaveKey('payment')
        ->and(($this->invoices)())->toHaveCount(1)
        ->and(($this->payments)())->toBe([]);
});

it('reads the invoice again on a repeat, when the run that recorded the payment ended before it', function () {
    ($this->pay)(azohoCapture());
    DB::table('azoho_documents')->update(['status' => 'sent', 'balance' => 123]);

    expect(($this->pay)(azohoCapture())->receipt['status'])->toBe('paid')
        ->and((float) DB::table('azoho_documents')->value('balance'))->toBe(0.0)
        ->and(($this->posts)())->toBe(1);
});

it('records no payment when that is off, and none of a cancelled order', function () {
    $this->shop->orders['813'] = azohoSimpleOrder(['status' => 9]);
    expect(($this->pay)(azohoCapture())->receipt)->toBe(['skipped' => 'azoho.order.not_exportable', 'order' => '813']);

    $this->shop->orders['813'] = azohoSimpleOrder();
    $outcome = ($this->pay)(azohoCapture(), ['payments' => ['export' => false]]);
    expect($outcome->receipt['status'])->toBe('sent')
        ->and($outcome->receipt)->not->toHaveKey('payment')
        ->and(($this->payments)())->toBe([]);
});

it('records every capture that has no identity of its own, each once', function () {
    $half = fn () => azohoPart(6150, 'x', ['fact_id' => null, 'provider_ref' => 'ch_same']);
    [$first, $second] = [$half(), $half()];

    foreach ([$first, $second, $first, $second] as $event) {
        expect(($this->pay)($event)->kind)->toBe(DeliveryOutcome::SUCCEEDED);
    }

    expect(($this->payments)())->toHaveCount(2)
        ->and(($this->invoices)()[0]['status'])->toBe('paid');
});

it('uses the identity of the payment when the reference of the provider is too long or missing', function (string $reference) {
    ($this->pay)(azohoCapture(['813'], ['provider_ref' => $reference]));

    expect(($this->payments)()[0]['reference_number'])->toBe('f0c1d2e3-0000-4000-8000-000000000001');
})->with([str_repeat('x', 51), '']);

describe('an invoice of another customer', function () {
    beforeEach(function () {
        $this->contact = '9000000000999';
        $this->shop->orders['814'] = azohoSimpleOrder(['localId' => '814', 'reference' => 'DEMO-814']);
        $this->export = function (string $trigger = 'manual', array $ids = ['813', '814']) {
            $exporter = azohoInvoices($this->services, $this->shop)['exporter'];
            array_map(fn (string $id) => $exporter->export($this->shop->orders[$id], $this->connection, $trigger), $ids);
        };
        // Moves the invoice at that position, or takes its customer out of the answer.
        $this->move = function (int $position, ?string $customer) {
            $invoices = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'];
            $id = array_keys($invoices)[$position];
            $before = $invoices[$id]['customer_id'] ?? '';
            $contacts = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['contacts'];
            $contacts[$this->contact] ??= ['contact_id' => $this->contact, 'contact_name' => 'Somebody Else', 'email' => 'else@example.test'] + $contacts[$before];

            if ($customer === null) {
                unset($invoices[$id]['customer_id']);
            } else {
                $invoices[$id]['customer_id'] = $customer;
            }

            return $before;
        };
        $this->contacts = fn () => DB::table('afina_external_refs')->where('entity_type', 'zoho.books.contact')->orderBy('id')->get(['local_id', 'external_id', 'metadata'])->toArray();
        // Everything that changes something in Zoho, apart from the sign-in.
        $this->wrote = fn () => count(array_filter($this->fake->writes('/books/v3/*'), fn ($call) => $call->method !== 'GET'));
        $this->code = 'AZOHO_POLICY_INVOICE_CUSTOMER';
    });

    it('is neither sent nor paid, and the payment goes on once it is given back', function (string $trigger, array $orders, int $position, bool $omit) {
        ($this->export)($trigger, $orders);
        $statuses = array_column(($this->invoices)(), 'status');
        $before = ($this->move)($position, $omit ? null : $this->contact);
        [$contacts, $wrote] = [($this->contacts)(), ($this->wrote)()];
        $package = ['invoice' => ['trigger' => $trigger]];

        foreach (range(1, 2) as $_) {
            $outcome = ($this->pay)(azohoCapture($orders), $package);

            expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, $this->code])
                ->and($outcome->error)->toContain(($this->invoices)()[$position]['invoice_number'])->not->toContain('example.test');
            $omit || expect($outcome->error)->toContain($this->contact)->toContain($before);
        }

        expect(array_column(($this->invoices)(), 'status'))->toBe($statuses)
            ->and(($this->payments)())->toBe([])
            ->and(($this->wrote)())->toBe($wrote)
            ->and(($this->contacts)())->toEqual($contacts);

        ($this->move)($position, $before);

        foreach (range(1, 2) as $_) {
            expect(($this->pay)(azohoCapture($orders), $package)->kind)->toBe(DeliveryOutcome::SUCCEEDED);
        }

        expect(($this->payments)())->toHaveCount(1)
            ->and(array_unique(array_column(($this->invoices)(), 'status')))->toBe(['paid']);
    })->with(['drafts' => ['manual'], 'sent' => ['on_order']])
        ->with(['the only one' => [['813'], 0], 'the last of a split payment' => [['813', '814'], 1]])
        ->with(['moved' => [false], 'not told' => [true]]);

    it('is not paid when all invoices of the payment were moved to the same one', function () {
        ($this->export)('on_order');
        array_map(fn (int $position) => ($this->move)($position, $this->contact), [0, 1]);

        expect(($this->pay)(azohoCapture(['813', '814']), ['invoice' => ['trigger' => 'on_order']])->code)->toBe($this->code)
            ->and(($this->payments)())->toBe([]);
    });

    it('holds an on_payment export before it sends the first draft of the payment', function () {
        $package = ['invoice' => ['trigger' => 'on_payment']];
        $this->fake->inject(Fault::serverError(503), 'POST', '/books/v3/invoices/*/status/sent', times: 20);
        ($this->pay)(azohoCapture(['813', '814']), $package);
        $this->fake->clearFaults();
        $before = ($this->move)(1, $this->contact);

        expect(array_column(($this->invoices)(), 'status'))->toBe(['draft', 'draft'])
            ->and(azohoLater(900, fn () => ($this->pay)(azohoCapture(['813', '814']), $package))->code)->toBe($this->code)
            ->and(array_column(($this->invoices)(), 'status'))->toBe(['draft', 'draft']);

        ($this->move)(1, $before);
        expect(azohoLater(1800, fn () => ($this->pay)(azohoCapture(['813', '814']), $package))->kind)->toBe(DeliveryOutcome::SUCCEEDED)
            ->and(($this->payments)())->toHaveCount(1);
    });

    it('holds the invoice another order of the payment still lacks', function () {
        ($this->export)('on_order', ['814']);
        $before = ($this->move)(0, $this->contact);
        $wrote = ($this->wrote)();

        expect(($this->pay)(azohoCapture(['813', '814']))->code)->toBe($this->code)
            ->and(($this->invoices)())->toHaveCount(1)
            ->and(($this->wrote)())->toBe($wrote);

        ($this->move)(0, $before);
        expect(($this->pay)(azohoCapture(['813', '814']))->kind)->toBe(DeliveryOutcome::SUCCEEDED)
            ->and(array_column(($this->invoices)(), 'status'))->toBe(['paid', 'paid'])
            ->and(($this->payments)())->toHaveCount(1);
    });

    it('is not paid when Zoho answers with another invoice or none', function (string $answered, string $trigger) {
        ($this->export)($trigger, ['813']);
        $invoices = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'];
        $id = array_key_first($invoices);
        $invoices[$id]['invoice_id'] = $answered;
        $wrote = ($this->wrote)();
        $outcome = ($this->pay)(azohoCapture(), ['invoice' => ['trigger' => $trigger]]);

        expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, $this->code])
            ->and($outcome->error)->toContain((string) $id)
            ->and(($this->wrote)())->toBe($wrote);
    })->with(['777', ''])->with(['manual', 'on_order']);

    it('is not marked as sent by an export either', function () {
        $this->fake->inject(Fault::serverError(503), 'POST', '/books/v3/invoices/*/status/sent', times: 10);
        azohoCatch(fn () => ($this->export)('on_order', ['813']));
        $this->fake->clearFaults();
        ($this->move)(0, $this->contact);
        $e = azohoLater(900, fn () => azohoCatch(fn () => ($this->export)('on_order', ['813'])));

        expect($e->errorCode)->toBe('azoho.policy.invoice_customer')
            ->and($e->context)->toMatchArray(['reason' => 'customer_changed', 'customer_id' => $this->contact])
            ->and(($this->invoices)()[0]['status'])->toBe('draft');
    });

    it('is paid when it was moved to the contact aZoho keeps for the customer now', function () {
        ($this->export)('on_order', ['813']);
        DB::table('afina_external_refs')->where('entity_type', 'zoho.books.contact')->update(['external_id' => $this->contact]);

        expect(($this->pay)(azohoCapture(), ['invoice' => ['trigger' => 'on_order']])->code)->toBe($this->code);

        ($this->move)(0, $this->contact);
        expect(($this->pay)(azohoCapture(), ['invoice' => ['trigger' => 'on_order']])->kind)->toBe(DeliveryOutcome::SUCCEEDED)
            ->and(($this->payments)()[0]['customer_id'])->toBe($this->contact);
    });

    it('is told by the contact of its export when aZoho keeps none for the customer', function (bool $exported, string $kind) {
        ($this->export)('on_order', ['813']);
        DB::table('afina_external_refs')->where('entity_type', 'zoho.books.contact')->delete();
        $exported ?: DB::table('afina_external_refs')->where('entity_type', 'zoho.books.invoice')->update(['metadata' => '{}']);
        $outcome = ($this->pay)(azohoCapture(), ['invoice' => ['trigger' => 'manual']]);

        expect($outcome->kind)->toBe($kind)->and(($this->payments)())->toHaveCount($exported ? 1 : 0);
    })->with(['known' => [true, DeliveryOutcome::SUCCEEDED], 'unknown' => [false, DeliveryOutcome::PARKED]]);

    describe('whose order changed', function () {
        beforeEach(function () {
            $this->buyer = ['customerId' => '99', 'customer' => ['type' => 'person', 'name' => 'Other Buyer', 'email' => 'other.buyer@example.test']];
            $this->forget = fn () => DB::table('afina_external_refs')->where('entity_type', 'zoho.books.contact')->delete();
            // As an export of an earlier version left it.
            $this->legacy = function () {
                $row = DB::table('afina_external_refs')->where('entity_type', 'zoho.books.invoice')->first();
                DB::table('afina_external_refs')->where('id', $row->id)->update(['metadata' => json_encode(array_diff_key(json_decode($row->metadata, true), ['customer_hash' => 1]))]);
            };
        });

        it('is not paid when the order got a customer without a contact', function (bool $erased, bool $legacy) {
            ($this->export)('on_order', ['813']);
            $erased && ($this->forget)();
            $legacy && ($this->legacy)();
            $order = $this->shop->orders['813'];
            $this->shop->orders['813'] = azohoSimpleOrder($this->buyer);
            [$contacts, $wrote] = [($this->contacts)(), ($this->wrote)()];

            foreach (range(1, 2) as $_) {
                $outcome = ($this->pay)(azohoCapture());

                expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, $this->code])
                    ->and($outcome->error)->toContain(($this->invoices)()[0]['customer_id'])->not->toContain('example.test');
            }

            expect(($this->wrote)())->toBe($wrote)->and(($this->contacts)())->toEqual($contacts);

            $this->shop->orders['813'] = $order;

            foreach (range(1, 2) as $_) {
                expect(($this->pay)(azohoCapture())->kind)->toBe(DeliveryOutcome::SUCCEEDED);
            }

            expect(($this->payments)())->toHaveCount(1);
        })->with(['contact kept' => [false], 'contact erased' => [true]])->with(['exported now' => [false], 'exported before' => [true]]);

        it('is paid after an erasure while the order has the same customer or names none', function (array $change, bool $legacy, string $kind) {
            ($this->export)('on_order', ['813']);
            ($this->forget)();
            $legacy && ($this->legacy)();
            $this->shop->orders['813'] = azohoSimpleOrder($change);

            expect(($this->pay)(azohoCapture())->kind)->toBe($kind);
        })->with([
            'renamed' => [['customer' => ['type' => 'person', 'name' => 'Erased', 'email' => 'erased@example.test']], false, DeliveryOutcome::SUCCEEDED],
            'made anonymous' => [['customerId' => null, 'customer' => null, 'contact' => []], false, DeliveryOutcome::SUCCEEDED],
            'renamed, exported before' => [['customer' => ['type' => 'person', 'name' => 'Erased', 'email' => 'erased@example.test']], true, DeliveryOutcome::PARKED],
        ]);

        it('follows its order as a draft to a customer without a contact before it is paid', function () {
            ($this->export)('manual', ['813']);
            $before = ($this->invoices)()[0]['customer_id'];
            $this->shop->orders['813'] = azohoSimpleOrder($this->buyer);

            expect(($this->pay)(azohoCapture())->kind)->toBe(DeliveryOutcome::SUCCEEDED)
                ->and(($this->payments)()[0]['customer_id'])->toBe(($this->invoices)()[0]['customer_id'])->not->toBe($before);

            // The customer it was rewritten for is the one it counts as exported for.
            ($this->forget)();
            $half = azohoPart(100, 'again');
            expect(($this->pay)($half)->code)->toBe('AZOHO_POLICY_OVERPAYMENT');
        });
    });

    it('is still paid after contacts per currency were switched', function () {
        ($this->export)('on_order', ['813']);
        $row = (array) DB::table('afina_external_refs')->where('entity_type', 'zoho.books.contact')->first();
        DB::table('afina_external_refs')->insert(['id' => Illuminate\Support\Str::uuid()->toString(), 'role' => '', 'external_id' => $this->contact] + $row);

        expect(($this->pay)(azohoCapture(), ['invoice' => ['trigger' => 'on_order'], 'contacts' => ['per_currency' => false]])->kind)->toBe(DeliveryOutcome::SUCCEEDED);
    });

    it('lets a draft follow its order to another customer before it is paid', function () {
        ($this->export)('manual', ['813']);
        $buyer = ['customerId' => '99', 'customer' => ['type' => 'person', 'name' => 'Other Buyer', 'email' => 'other.buyer@example.test']];
        $this->shop->orders['814'] = azohoSimpleOrder($buyer + ['localId' => '814', 'reference' => 'DEMO-814']);
        ($this->export)('manual', ['814']);
        $this->shop->orders['813'] = azohoSimpleOrder($buyer);
        $outcome = ($this->pay)(azohoCapture(), ['invoice' => ['trigger' => 'manual']]);

        expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
            ->and(($this->payments)()[0]['customer_id'])->toBe(($this->invoices)()[1]['customer_id']);
    });

    it('waits for a person also when it is moved right before the payment arrives', function () {
        ($this->export)('on_order', ['813']);
        // The attempt is stored between the last look at the invoice and the request.
        DB::listen(function ($query) {
            if (str_contains($query->sql, 'insert') && in_array('azoho.payment_attempt', $query->bindings, true)) {
                ($this->move)(0, $this->contact);
            }
        });

        expect(($this->pay)(azohoCapture(), ['invoice' => ['trigger' => 'on_order']])->code)->toBe($this->code);
    });
});

describe('a payment whose answer was lost', function () {
    beforeEach(function () {
        $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/customerpayments');
        ($this->pay)(azohoCapture());
        $this->edit = function (array $change) {
            $payments = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['customerpayments'];
            $id = array_key_first($payments);
            $payments[$id] = $change + $payments[$id];
        };
    });

    it('is found also when the customer of the invoice changed since', function () {
        $invoices = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'];
        $invoices[array_key_first($invoices)]['customer_id'] = '42';
        $outcome = ($this->pay)(azohoCapture());

        expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
            ->and($outcome->receipt['payment']['adopted'])->toBeTrue()
            ->and(($this->posts)())->toBe(1);
    });

    it('waits while Zoho has it in another way than it was sent, and is never sent again', function (Closure $change, bool $listed) {
        $this->fake->listDescriptions = $listed;
        $sent = ($this->payments)()[0];
        ($this->edit)($change($sent));

        foreach (range(1, 2) as $_) {
            $outcome = ($this->pay)(azohoCapture());

            expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_PAYMENT_ALLOCATION'])
                ->and($outcome->error)->toContain($sent['payment_id'])
                ->and(($this->posts)())->toBe(1);
        }

        ($this->edit)($sent);
        expect(($this->pay)(azohoCapture())->receipt['payment'])->toMatchArray(['payment_id' => $sent['payment_id'], 'adopted' => true])
            ->and(($this->posts)())->toBe(1);
    })->with([
        'one cent less on the invoice' => [fn ($sent) => ['invoices' => [['amount_applied' => 122.99] + $sent['invoices'][0]]]],
        'on another invoice' => [fn ($sent) => ['invoices' => [['invoice_id' => '777'] + $sent['invoices'][0]]]],
        'on one more invoice' => [fn ($sent) => ['invoices' => [...$sent['invoices'], ['invoice_id' => '777', 'amount_applied' => 0.01]]]],
        'on no invoice' => [fn () => ['invoices' => []]],
        'of another customer' => [fn () => ['customer_id' => '42']],
        'of another amount' => [fn () => ['amount' => 122.99]],
        'of another day' => [fn () => ['date' => '2026-12-01']],
    ])->with(['description listed' => [true], 'description not listed' => [false]]);

    it('is looked for among the payments of the reference with few reads, and what was not read may be it', function (int $others, bool $told, ?string $code) {
        $this->fake->listDescriptions = false;
        ($this->edit)(['customer_id' => '42', 'created_time' => '2026-12-01T10:00:00+0000']);
        $payments = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['customerpayments'];

        foreach ($others > 0 ? range(1, $others) : [] as $id) {
            $payments[(string) $id] = ['payment_id' => (string) $id, 'customer_id' => '42', 'reference_number' => 'ch_demo_1', 'date' => '2026-12-10', 'amount' => 1.0,
                'created_time' => '2026-12-10T10:00:00+0000'] + ($told ? ['description' => 'by hand'] : []);
        }

        $reads = fn () => count($this->fake->calls('GET', '/books/v3/customerpayments/*'));
        $before = $reads();
        $outcome = ($this->pay)(azohoCapture());

        expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, $code])
            ->and($reads() - $before)->toBe(min(10, $others + 1))
            ->and(($this->posts)())->toBe(1);
    })->with([
        'the last one read' => [9, true, 'AZOHO_POLICY_PAYMENT_ALLOCATION'],
        'not read any more' => [10, true, 'AZOHO_OPERATION_IN_DOUBT_AMBIGUOUS'],
        'read, but the others do not tell' => [3, false, 'AZOHO_POLICY_PAYMENT_ALLOCATION'],
    ]);

    it('waits for a person when more payments look like it than are read', function () {
        $this->fake->listDescriptions = false;
        ($this->edit)(['created_time' => '2026-12-01T10:00:00+0000']);
        $payments = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['customerpayments'];
        $sent = $payments[array_key_first($payments)];

        foreach (range(1, 11) as $id) {
            $payments[(string) $id] = ['payment_id' => (string) $id, 'description' => 'by hand', 'created_time' => '2026-12-10T10:00:00+0000'] + $sent;
        }

        expect(($this->pay)(azohoCapture())->code)->toBe('AZOHO_OPERATION_IN_DOUBT_AMBIGUOUS')
            ->and($this->fake->calls('GET', '/books/v3/customerpayments/*'))->toHaveCount(10)
            ->and(($this->posts)())->toBe(1);
    });

    it('is not sent again while a payment of the reference cannot be read or does not tell', function (Closure $hide, string $kind) {
        $this->fake->listDescriptions = false;
        ($this->edit)(['customer_id' => '42']);
        $hide($this);

        expect(($this->pay)(azohoCapture())->kind)->toBe($kind)->and(($this->posts)())->toBe(1);
    })->with([
        'no answer' => [fn ($t) => $t->fake->inject(Fault::serverError(503), 'GET', '/books/v3/customerpayments/*', times: 10), DeliveryOutcome::RETRY],
        'no description' => [fn ($t) => ($t->edit)(['description' => null]), DeliveryOutcome::PARKED],
    ]);

    it('is sent again when the others of the reference are other captures', function () {
        $this->fake->listDescriptions = false;
        // One more capture with the reference, bound to its own fact, and one entered by hand for another amount.
        $payments = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['customerpayments'];
        $id = array_key_first($payments);
        $payments['778'] = ['payment_id' => '778', 'amount' => 5.0, 'description' => 'by hand'] + $payments[$id];
        $payments['779'] = ['payment_id' => '779', 'amount' => 6.0, 'description' => 'other #aaaaaaaaaaaa'] + $payments[$id];
        unset($payments[$id]);
        $invoices = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'];
        $invoices[array_key_first($invoices)] = ['balance' => 123.0, 'payment_made' => 0.0, 'status' => 'sent'] + $invoices[array_key_first($invoices)];

        expect(($this->pay)(azohoCapture())->kind)->toBe(DeliveryOutcome::SUCCEEDED)->and(($this->posts)())->toBe(2);
    });
});

it('does not send again while Zoho has more payments of the reference than it lists', function () {
    $this->fake->inject(Fault::timeout(), 'POST', '/books/v3/customerpayments');
    ($this->pay)(azohoCapture());
    $payments = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['customerpayments'];

    foreach (range(1, 201) as $id) {
        $payments[(string) $id] = ['payment_id' => (string) $id, 'customer_id' => '42', 'reference_number' => 'ch_demo_1', 'date' => '2026-12-10', 'amount' => 1.0, 'created_time' => '2026-12-10T10:00:00+0000'];
    }

    expect(($this->pay)(azohoCapture())->kind)->toBe(DeliveryOutcome::RETRY)
        ->and(($this->payments)())->toHaveCount(201);
});

it('asks Zoho again before it sends a payment that was held after a lost answer', function () {
    $this->fake->inject(Fault::timeout(), 'POST', '/books/v3/customerpayments');
    ($this->pay)(azohoCapture());
    $org = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID];
    $id = array_key_first($org['invoices']);
    $customer = $org['invoices'][$id]['customer_id'];
    $org['invoices'][$id]['customer_id'] = '42';
    expect(($this->pay)(azohoCapture())->code)->toBe('AZOHO_POLICY_INVOICE_CUSTOMER');

    // The first request arrives after all.
    $org['invoices'][$id]['customer_id'] = $customer;
    $org['customerpayments']['777'] = ['payment_id' => '777', 'payment_number' => '7', 'customer_id' => $customer, 'reference_number' => 'ch_demo_1', 'date' => '2026-12-10', 'amount' => 123.0,
        'description' => 'stripe ch_demo_1 / order DEMO-813 #f82d3f030039', 'invoices' => [['invoice_id' => $id, 'amount_applied' => 123.0]]];

    expect(($this->pay)(azohoCapture())->receipt['payment'])->toMatchArray(['payment_id' => '777', 'adopted' => true])
        ->and(($this->payments)())->toHaveCount(1);
});
