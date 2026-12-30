<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Finance\External\ExternalOrigins;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aZoho\Payments\ExternalMoney;
use Elcreator\aZoho\Payments\PaymentImporter;
use Elcreator\aZoho\Sync\StatusPoller;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Support\Facades\DB;

/** Where aFina 0.1.87 keeps the days of a movement as the website has them. */
const AZOHO_SITE_DAY_COLUMNS = ['occurred_on', 'reported_on', 'settled_on', 'day_zone'];

beforeEach(function () {
    if (!class_exists(ExternalMoneyLedger::class)) {
        $this->markTestSkipped('This aFina has no ledger of external money.');
    }

    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $this->http = azohoHttp($this->fake);
    $this->services = azohoServices($this->fake, $this->http);
    $this->connection = azohoConnected($this->services, $this->fake);
    azohoInvoiceMappings($this->connection);
    $this->shop = azohoShop([azohoSimpleOrder()]);
    $registry = new ProviderRegistry();
    $registry->registerInternalSource(PaymentImporter::SOURCE);
    $this->finance = new InternalPayments($registry, new OutboxPublisher(new SubscriptionRegistry(), 'eu'));
    $this->legacy = false;
    $this->poll = function (array $package = [], int $seconds = 120): array {
        $this->fake->advance($seconds);

        return azohoPoller($this->services, $this->shop, $package, $this->finance, !$this->legacy)->poll(azohoConnections()->get($this->connection->id()));
    };
    $this->pay = fn ($event, array $package = []) => azohoDelivery($this->services, $this->shop, $package)->payment($this->connection->id(), $event);
    $this->export = function (string $order = '813'): string {
        $this->shop->orders[$order] ??= azohoSimpleOrder(['localId' => $order, 'reference' => 'SK-' . $order]);
        $id = azohoInvoices($this->services, $this->shop)['exporter']->export($this->shop->orders[$order], $this->connection, 'on_order')['invoice_id'];
        $this->fake->advance(3600);

        return $id;
    };
    $this->enter = function (array $applied, ?float $amount = null, array $o = []): string {
        $first = $this->fake->record('invoices', (string) array_key_first($applied));

        return (string) $this->services['clients']->forConnection($this->connection)->post('/customerpayments', $o + ['customer_id' => $first['customer_id'], 'payment_mode' => 'Bank Transfer',
            'amount' => $amount ?? array_sum($applied), 'date' => '2026-12-10', 'reference_number' => 'VS813',
            'invoices' => array_map(fn ($id, $sum) => ['invoice_id' => (string) $id, 'amount_applied' => $sum], array_keys($applied), $applied)])->json('payment.payment_id');
    };
    $this->edit = function (string $kind, string $id, array $values): void {
        $records = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID][$kind];
        $records[$id] = $values + $records[$id];
    };
    $this->touch = fn (string $invoice) => ($this->edit)('invoices', $invoice, ['last_modified_time' => $this->fake->now()->format('Y-m-d\TH:i:sO')]);
    $this->captures = fn (string $order = '813'): array => DB::table('afina_payments')->where(['provider' => 'zoho', 'order_local_id' => $order])->orderBy('id')
        ->pluck('captured_minor')->map(fn ($v) => (int) $v)->all();
    $this->movements = fn (): array => DB::table(ExternalMoneyLedger::TABLE)->orderBy('id')->get()->all();
    $this->open = fn (): array => DB::table('azoho_reviews')->where('status', 'open')->pluck('code')->all();
    $this->row = fn (?string $payment = null): ?object => DB::table('azoho_payments')->where('origin', 'zoho')->when($payment !== null, fn ($q) => $q->where('payment_id', $payment))->first();
    $this->ledger = fn (): ExternalMoneyLedger => azohoMoneyLedger($this->finance);
    $this->older = function (bool $older): void {
        ExternalMoney::olderKernel($older);

        if (!$older && !ExternalMoney::current()) {
            $this->markTestSkipped('This aFina has no ledger calls of 0.1.84.');
        }
    };
});

afterEach(fn () => ExternalMoney::olderKernel(false));

$kernels = ['aFina 0.1.84' => [false], 'older aFina' => [true]];

it('adopts a payment entered in Zoho once through aFina\'s ledger', function () {
    $invoice = ($this->export)();
    $payment = ($this->enter)([$invoice => 123.0]);

    expect(($this->poll)()['payments'])->toBe(1)->and(($this->poll)()['payments'])->toBe(0);
    ($this->touch)($invoice);
    ($this->poll)();

    [$movement] = ($this->movements)();
    $finance = DB::table('afina_payments')->first();

    expect(($this->captures)())->toBe([12300])->and(($this->movements)())->toHaveCount(1)
        ->and($movement)->toMatchObject(['source' => 'zoho', 'kind' => 'payment', 'remote_id' => $payment, 'allocation_id' => $invoice, 'state' => 'adopted',
            'organization' => (string) $this->connection->config()['organization_id'], 'order_local_type' => 'order', 'order_local_id' => '813', 'payment_uuid' => $finance->uuid])
        ->and(($this->row)())->toMatchObject(['status' => 'captured', 'money_id' => $movement->uuid, 'finance_payment_id' => $finance->uuid])
        ->and($finance)->toMatchObject(['provider' => 'zoho', 'order_local_type' => 'order', 'method_code' => 'bank_transfer', 'ledger_kind' => 'final'])
        ->and(app(ExternalOrigins::class)->adoptedFrom($finance->uuid))->toBe($this->connection->id())
        ->and(($this->open)())->toBe([]);
});

it('never reports a payment aZoho captured before the ledger, so it is not counted twice', function () {
    $invoice = ($this->export)();
    $payment = ($this->enter)([$invoice => 100.0]);
    $this->legacy = true;
    ($this->poll)();
    $this->legacy = false;
    ($this->touch)($invoice);
    ($this->poll)();

    expect(($this->captures)())->toBe([10000])->and(($this->movements)())->toBe([])->and(($this->row)()->money_id)->toBeNull();

    // Its changes stay aZoho's own questions.
    ($this->edit)('customerpayments', $payment, ['amount' => 90.0, 'invoices' => [['amount_applied' => 90.0] + $this->fake->record('customerpayments', $payment)['invoices'][0]]]);
    ($this->touch)($invoice);
    ($this->poll)();

    expect(($this->open)())->toBe(['ZOHO_PAYMENT_CHANGED'])->and(($this->movements)())->toBe([]);
});

it('adds up parts by itself, or leaves them to aFina\'s review with `payments.import_parts` off', function (bool $parts) {
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 23.0]);
    $package = ['payments' => ['import_parts' => $parts]];
    ($this->poll)($package);

    [$movement] = ($this->movements)();

    expect(($this->captures)())->toBe($parts ? [2300] : [])
        ->and($movement->state)->toBe($parts ? 'adopted' : 'review')
        ->and($movement->code)->toBe($parts ? null : ExternalMoneyLedger::PARTIAL)
        ->and($movement->ledger_kind)->toBe('deposit')
        ->and(($this->row)()->status)->toBe($parts ? 'captured' : 'external')
        ->and(($this->open)())->toBe([]);
})->with(['on' => [true], 'off' => [false]]);

it('closes the review of a payment that no longer passes the import checks, and opens it again when it does', function (array $edit, bool $older) {
    ($this->older)($older);
    $invoice = ($this->export)();
    $payment = ($this->enter)([$invoice => 23.0]);
    $package = ['payments' => ['import_parts' => false]];
    ($this->poll)($package);

    expect(($this->movements)()[0])->toMatchObject(['state' => 'review', 'code' => ExternalMoneyLedger::PARTIAL])->and(($this->row)()->status)->toBe('external');

    $back = array_intersect_key($this->fake->record('customerpayments', $payment), $edit);
    ($this->edit)('customerpayments', $payment, $edit);
    ($this->touch)($invoice);
    ($this->poll)($package);

    // Nobody can approve what Zoho no longer shows as a payment of this invoice; aZoho asks about it itself, an older aFina leaves it.
    expect(($this->movements)()[0])->toMatchObject(['state' => 'deallocated', 'code' => null])->and(($this->row)()->status)->toBe($older ? 'gone' : 'held')
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->pluck('kind')->all())->toContain('deallocated')
        ->and(($this->open)())->toBe($older ? [] : ['ZOHO_PAYMENT_DECISION']);

    ($this->touch)($invoice);
    ($this->poll)($package);

    expect(($this->movements)()[0]->state)->toBe('deallocated')->and(DB::table(ExternalMoneyLedger::EVENTS)->where('kind', 'deallocated')->count())->toBe(1)
        ->and(($this->open)())->toBe($older ? [] : ['ZOHO_PAYMENT_DECISION']);

    ($this->edit)('customerpayments', $payment, $back);
    ($this->touch)($invoice);
    ($this->poll)($package);

    expect(($this->movements)()[0])->toMatchObject(['state' => 'review', 'code' => ExternalMoneyLedger::PARTIAL])->and(($this->row)()->status)->toBe('external')
        ->and(($this->captures)())->toBe([])->and(($this->open)())->toBe([]);
})->with([
    'date ahead' => [['date' => '2026-12-31']],
    'other customer' => [['customer_id' => 'other-customer']],
])->with($kernels);

it('closes a review of aFina\'s ledger before aZoho holds the payment back for a cancelled order', function (bool $older) {
    ($this->older)($older);
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 23.0]);
    $package = ['payments' => ['import_parts' => false]];
    ($this->poll)($package);
    $this->shop->orders['813'] = azohoSimpleOrder(['status' => 0]);
    ($this->touch)($invoice);
    ($this->poll)($package);

    // An older aFina cannot be asked how it holds the payment, so its review stays open as before.
    expect(($this->movements)()[0])->toMatchObject($older ? ['state' => 'review', 'code' => ExternalMoneyLedger::PARTIAL] : ['state' => 'deallocated', 'code' => null])
        ->and(($this->row)()->status)->toBe($older ? 'external' : 'held')
        ->and(($this->open)())->toBe($older ? [] : ['ZOHO_PAYMENT_DECISION'])
        ->and(($this->captures)())->toBe([]);
})->with($kernels);

it('closes the review of a payment moved to another customer also while the invoice\'s list of payments came back short', function (bool $older) {
    ($this->older)($older);
    $invoice = ($this->export)();
    $payment = ($this->enter)([$invoice => 23.0]);
    $package = ['payments' => ['import_parts' => false]];
    ($this->poll)($package);
    $this->http->globalResponseMiddleware(function ($response) {
        $body = json_decode((string) $response->getBody(), true);

        return is_array($body) && isset($body['payments']) ? new GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json'],
            json_encode(['page_context' => ['has_more_page' => true]] + $body)) : $response;
    });
    ($this->edit)('customerpayments', $payment, ['customer_id' => 'other-customer']);
    ($this->touch)($invoice);
    ($this->poll)($package);

    expect(($this->movements)()[0])->toMatchObject(['state' => 'deallocated', 'code' => null])->and(($this->row)()->status)->toBe('gone');
})->with($kernels);

it('closes a review of aFina\'s ledger that aZoho\'s row lost track of before it holds the payment back', function () {
    ($this->older)(false);
    $invoice = ($this->export)();
    $payment = ($this->enter)([$invoice => 23.0]);
    $package = ['payments' => ['import_parts' => false]];
    ($this->poll)($package);
    DB::table('azoho_payments')->where('payment_id', $payment)->update(['money_id' => null, 'status' => 'waiting']);
    ($this->edit)('customerpayments', $payment, ['customer_id' => 'other-customer']);
    ($this->touch)($invoice);
    ($this->poll)($package);

    expect(($this->movements)()[0])->toMatchObject(['state' => 'deallocated', 'code' => null])->and(($this->row)()->status)->toBe('held')
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->where('kind', 'deallocated')->value('evidence'))->toBe('zoho:customer');
});

it('binds a payment to the invoice reference itself, and keeps the alias references written before', function () {
    $invoice = ($this->export)('813');
    $second = ($this->export)('814');
    $aliases = fn (): int => DB::table('afina_external_refs')->where('entity_type', ExternalMoney::BINDING)->count();
    ExternalMoney::olderKernel(true);
    $payment = ($this->enter)([$invoice => 100.0]);
    ($this->poll)();

    expect($aliases())->toBe(1)->and(($this->movements)()[0]->state)->toBe('adopted');

    ($this->older)(false);
    ($this->enter)([$second => 123.0]);
    ($this->edit)('customerpayments', $payment, ['amount' => 90.0, 'invoices' => [['amount_applied' => 90.0] + $this->fake->record('customerpayments', $payment)['invoices'][0]]]);
    ($this->touch)($invoice);
    ($this->poll)();

    expect($aliases())->toBe(1)->and(array_column(($this->movements)(), 'state'))->toBe(['adopted', 'adopted'])
        ->and(($this->movements)()[0]->code)->toBe(ExternalMoneyLedger::CASH_CHANGED)
        ->and(($this->captures)('814'))->toBe([12300]);
});

it('leaves a payment above what the order owes to aFina\'s own question', function (bool $legacy) {
    $this->legacy = $legacy;
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 123.0]);
    ($this->poll)();
    // The accountant opened the paid invoice for more.
    ($this->edit)('invoices', $invoice, ['balance' => 50.0]);
    $payment = ($this->enter)([$invoice => 50.0]);
    ($this->touch)($invoice);
    ($this->poll)();

    expect(($this->captures)())->toBe([12300])
        ->and(($this->open)())->toBe($legacy ? ['ZOHO_PAYMENT_DECISION'] : [])
        ->and(($this->row)($payment)->status)->toBe($legacy ? 'held' : 'external')
        ->and(array_column(($this->movements)(), 'code'))->toBe($legacy ? [] : [null, ExternalMoneyLedger::EXCESS]);
})->with(['with the ledger' => [false], 'without it' => [true]]);

it('closes the question about an overpayment an earlier version asked, once aFina asks it', function () {
    $this->legacy = true;
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 123.0]);
    ($this->poll)();
    ($this->edit)('invoices', $invoice, ['balance' => 50.0]);
    ($this->enter)([$invoice => 50.0]);
    ($this->touch)($invoice);
    ($this->poll)();
    expect(($this->open)())->toBe(['ZOHO_PAYMENT_DECISION']);

    $this->legacy = false;
    ($this->poll)(seconds: 90000);
    expect(($this->open)())->toBe([])->and(array_column(($this->movements)(), 'code'))->toBe([ExternalMoneyLedger::EXCESS])->and(($this->captures)())->toBe([12300]);
});

it('takes over the order a person chose in aFina\'s review on the next read', function () {
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 23.0]);
    $package = ['payments' => ['import_parts' => false]];
    ($this->poll)($package);
    [$movement] = ($this->movements)();
    ($this->ledger)()->decide((int) $movement->id, (int) $movement->revision, ExternalMoneyLedger::ADOPT, 'manager:1', 'bank statement', ['target' => 'scommerce:order:813', 'confirm' => true]);
    ($this->touch)($invoice);
    ($this->poll)($package);

    expect(($this->captures)())->toBe([2300])
        ->and(($this->row)())->toMatchObject(['status' => 'captured', 'finance_payment_id' => DB::table('afina_payments')->value('uuid')]);
});

it('does not count a payment a person adopted in aFina twice when the next one is read', function () {
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 23.0]);
    $package = ['payments' => ['import_parts' => false]];
    ($this->poll)($package);
    [$movement] = ($this->movements)();
    ($this->ledger)()->decide((int) $movement->id, (int) $movement->revision, ExternalMoneyLedger::ADOPT, 'manager:1', 'bank statement', ['target' => 'scommerce:order:813', 'confirm' => true]);
    ($this->enter)([$invoice => 100.0]);
    ($this->touch)($invoice);
    ($this->poll)(['payments' => ['import_parts' => true]]);

    expect(($this->captures)())->toBe([2300, 10000])->and(($this->open)())->toBe([]);
});

it('does not skip a refund of a payment a person counted in aFina before aZoho read it again', function () {
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 23.0]);
    ($this->poll)(['payments' => ['import_parts' => false]]);
    [$movement] = ($this->movements)();
    ($this->ledger)()->decide((int) $movement->id, (int) $movement->revision, ExternalMoneyLedger::ADOPT, 'manager:1', '', ['target' => 'scommerce:order:813', 'confirm' => true]);
    $event = azohoEvent('PaymentRefunded', 'afina', 'payment', (string) DB::table('afina_payments')->value('uuid'), ['provider' => 'zoho', 'provider_ref' => 're_1',
        'method_code' => 'bank_transfer'] + azohoRefund(2300)->payload);
    $outcome = azohoDelivery($this->services, $this->shop, ['refund' => ['export' => true]])->refund($this->connection->id(), $event);

    // Not skipped as money Zoho collected: it goes to the credit note, which needs the lines of a part.
    expect(($this->row)()->status)->toBe('external')->and($outcome->receipt['skipped'] ?? null)->toBeNull()
        ->and($outcome->code)->toBe('AZOHO_CREDITNOTE_PARTIAL_NEEDS_DECISION');
});

it('adopts two equal payments each for the order of its invoice', function () {
    $first = ($this->export)('813');
    $second = ($this->export)('814');
    ($this->enter)([$first => 123.0]);
    ($this->enter)([$second => 123.0]);
    ($this->poll)();

    expect(($this->captures)('813'))->toBe([12300])->and(($this->captures)('814'))->toBe([12300])
        ->and(array_column(($this->movements)(), 'state'))->toBe(['adopted', 'adopted']);
});

it('reports a payment split over two invoices as one movement per invoice', function () {
    $first = ($this->export)('813');
    $second = ($this->export)('814');
    $payment = ($this->enter)([$first => 123.0, $second => 100.0]);
    ($this->poll)();

    expect(($this->captures)('813'))->toBe([12300])->and(($this->captures)('814'))->toBe([10000])
        ->and(array_map(fn ($m) => [$m->remote_id, $m->allocation_id, (int) $m->amount_minor], ($this->movements)()))
        ->toEqualCanonicalizing([[$payment, $first, 12300], [$payment, $second, 10000]]);
});

it('withdraws a payment deleted in Zoho and leaves Finance to the accountant', function () {
    $invoice = ($this->export)();
    $payment = ($this->enter)([$invoice => 123.0]);
    ($this->poll)();
    $finance = DB::table('afina_payments')->get()->all();
    unset($this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['customerpayments'][$payment]);
    ($this->touch)($invoice);
    ($this->poll)();
    ($this->touch)($invoice);
    ($this->poll)();

    [$movement] = ($this->movements)();

    expect($movement)->toMatchObject(['state' => 'reversed', 'code' => ExternalMoneyLedger::CASH_REVERSED])
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->where('money_id', $movement->id)->pluck('kind')->all())->toBe(['adopted', 'reversed'])
        ->and(DB::table('afina_payments')->get()->all())->toEqual($finance)
        ->and(($this->row)())->toMatchObject(['status' => 'captured', 'problem' => 'removed'])
        ->and(($this->open)())->toBe([]);
});

it('withdraws a payment taken off the invoice as deallocated, and counts it again when it comes back', function () {
    $first = ($this->export)('813');
    $second = ($this->export)('814');
    $payment = ($this->enter)([$first => 123.0]);
    ($this->poll)();
    $applied = $this->fake->record('customerpayments', $payment)['invoices'][0];
    ($this->edit)('customerpayments', $payment, ['invoices' => [['invoice_id' => $second, 'amount_applied' => 123.0] + $applied]]);
    ($this->touch)($first);
    ($this->poll)();

    expect(($this->movements)()[0])->toMatchObject(['allocation_id' => $first, 'state' => 'deallocated', 'code' => ExternalMoneyLedger::CASH_DEALLOCATED]);

    ($this->edit)('customerpayments', $payment, ['invoices' => [$applied]]);
    ($this->touch)($first);
    ($this->poll)();

    expect(($this->movements)()[0])->toMatchObject(['state' => 'adopted', 'code' => null])->and(($this->captures)())->toBe([12300])
        ->and(($this->row)($payment)->problem)->toBeNull();
});

it('keeps a payment the invoice no longer lists when Zoho answers it without a valid list of invoices, and reads it again soon', function (?array $invoices) {
    $first = ($this->export)('813');
    $second = ($this->export)('814');
    $payment = ($this->enter)([$first => 123.0]);
    ($this->poll)();
    $applied = $this->fake->record('customerpayments', $payment)['invoices'][0];
    ($this->edit)('customerpayments', $payment, ['invoices' => [['invoice_id' => $second, 'amount_applied' => 123.0] + $applied]]);
    $asked = false;
    $this->http->globalRequestMiddleware(function ($request) use (&$asked, $payment) {
        $asked = $request->getMethod() === 'GET' && $request->getUri()->getPath() === "/books/v3/customerpayments/{$payment}";

        return $request;
    });
    $this->http->globalResponseMiddleware(function ($response) use (&$asked, $invoices) {
        if (!$asked) {
            return $response;
        }

        $body = json_decode((string) $response->getBody(), true);
        $body['payment']['invoices'] = $invoices;

        return new GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json'], json_encode($body));
    });
    ($this->touch)($first);
    ($this->poll)();

    expect(($this->movements)()[0])->toMatchObject(['allocation_id' => $first, 'state' => 'adopted', 'code' => null])
        ->and(DB::table('azoho_documents')->where('zoho_id', $first)->value('payments_next_at'))->not->toBeNull();
})->with(['missing' => [null], 'without invoice ids' => [[['amount_applied' => 123.0]]]]);

it('reports another amount to the ledger, which asks the accountant, and nothing when it is back', function () {
    $invoice = ($this->export)();
    $payment = ($this->enter)([$invoice => 100.0]);
    ($this->poll)();
    $row = $this->fake->record('customerpayments', $payment);
    $change = function (float $sum) use ($payment, $invoice, $row): void {
        ($this->edit)('customerpayments', $payment, ['amount' => $sum, 'invoices' => [['amount_applied' => $sum] + $row['invoices'][0]]]);
        ($this->touch)($invoice);
        ($this->poll)();
    };
    $change(90.0);

    expect(($this->movements)()[0])->toMatchObject(['state' => 'adopted', 'code' => ExternalMoneyLedger::CASH_CHANGED, 'amount_minor' => 9000])
        ->and(($this->captures)())->toBe([10000])->and(($this->open)())->toBe([]);

    $change(100.0);

    expect(($this->movements)()[0])->toMatchObject(['state' => 'adopted', 'code' => null, 'amount_minor' => 10000]);
});

it('drops a payment waiting in aFina\'s review when it is deleted in Zoho', function () {
    $invoice = ($this->export)();
    $payment = ($this->enter)([$invoice => 23.0]);
    $package = ['payments' => ['import_parts' => false]];
    ($this->poll)($package);
    unset($this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['customerpayments'][$payment]);
    ($this->touch)($invoice);
    ($this->poll)($package);

    expect(($this->movements)()[0])->toMatchObject(['state' => 'reversed', 'code' => null])->and(($this->row)()->status)->toBe('gone')->and(($this->captures)())->toBe([]);
});

it('records where a payment aZoho sends came from, and never sends one adopted from Zoho back', function () {
    ($this->pay)(azohoCapture());
    $sent = (string) $this->fake->records('customerpayments')[0]['payment_id'];
    $origin = DB::table(ExternalOrigins::TABLE)->first();

    expect($origin)->toMatchObject(['origin' => 'afina', 'state' => 'confirmed', 'local_kind' => 'payment', 'local_ref' => azohoCapture()->source_entity_id,
        'remote_kind' => 'payment', 'remote_id' => $sent, 'order_local_id' => '813', 'amount_minor' => 12300])
        ->and(app(ExternalOrigins::class)->isOwnExport('live', $this->connection->id(), (string) $this->connection->config()['organization_id'], 'payment', $sent))
        ->toBeTrue();

    // A shop payment of another order that a person matched in aFina to money already in Zoho, whose provider a policy hides.
    ($this->export)('814');
    app(ExternalOrigins::class)->adopted('live', $this->connection->id(), (string) $this->connection->config()['organization_id'], 'b0000000-0000-4000-8000-000000000002', 'payment',
        '1', new OrderIdentity('live', 'scommerce', '814'), new Money(12300, 'EUR'));
    $outcome = ($this->pay)(azohoEvent('PaymentCaptured', 'afina', 'payment', 'b0000000-0000-4000-8000-000000000002',
        ['provider' => null, 'fact_id' => 'f0c1d2e3-0000-4000-8000-000000000009'] + azohoCapture(['814'])->payload));

    expect($this->fake->records('customerpayments'))->toHaveCount(1)->and($outcome->kind)->toBe('succeeded')
        ->and(ExternalMoney::mayExport($this->connection->id(), 'b0000000-0000-4000-8000-000000000002'))->toBeFalse()
        ->and(ExternalMoney::mayExport($this->connection->id(), azohoCapture()->source_entity_id))->toBeTrue();
});

it('marks the attempt failed when Zoho refuses the payment', function () {
    $this->fake->inject(\Elcreator\aZoho\Testing\Fault::rateLimited(), 'POST', '/books/v3/customerpayments');
    ($this->pay)(azohoCapture());

    expect(DB::table(ExternalOrigins::TABLE)->pluck('state')->all())->toBe(['failed'])->and($this->fake->records('customerpayments'))->toBe([]);
});

it('sends no payment while an aFina that refuses to note it is not migrated, and sends it once it is', function () {
    if (!class_exists(\Elcreator\aFina\Documents\Corrections\MirroredRefunds::class)) {
        $this->markTestSkipped('This aFina notes nothing instead of refusing.');
    }

    Illuminate\Support\Facades\Schema::rename(ExternalOrigins::TABLE, 'origins_away');
    $waits = ($this->pay)(azohoCapture());
    $sent = $this->fake->records('customerpayments');
    Illuminate\Support\Facades\Schema::rename('origins_away', ExternalOrigins::TABLE);
    $done = ($this->pay)(azohoCapture());

    expect([$waits->kind, $waits->code, $waits->wakeAt !== null])->toBe(['parked', 'AZOHO_PAYMENT_AFINA_NOT_MIGRATED', true])
        ->and($sent)->toBe([])
        ->and($done->kind)->toBe('succeeded')
        ->and($this->fake->records('customerpayments'))->toHaveCount(1)
        ->and(DB::table(ExternalOrigins::TABLE)->pluck('state')->all())->toBe(['confirmed']);
});

it('works as before while aFina\'s migrations have not made the ledger\'s tables', function (bool $older) {
    ($this->older)($older);
    Illuminate\Support\Facades\Schema::drop(ExternalMoneyLedger::EVENTS);
    Illuminate\Support\Facades\Schema::drop(ExternalMoneyLedger::TABLE);
    Illuminate\Support\Facades\Schema::drop(ExternalOrigins::TABLE);

    if (ExternalMoney::refuses()) {
        $this->markTestSkipped('This aFina refuses to note an export without its tables.');
    }

    ($this->pay)(azohoCapture());
    $invoice = ($this->export)('814');
    ($this->enter)([$invoice => 123.0]);
    ($this->poll)();

    expect($this->fake->records('customerpayments'))->toHaveCount(2)->and(($this->captures)('814'))->toBe([12300])
        ->and(($this->row)())->toMatchObject(['status' => 'captured', 'money_id' => null])
        ->and(ExternalMoney::mayExport($this->connection->id(), azohoCapture()->source_entity_id))->toBeTrue()
        ->and(ExternalMoney::adoptedFrom($this->connection->id(), azohoCapture()->source_entity_id))->toBeFalse();
})->with($kernels);

it('holds every allocation of a payment aZoho sends to two invoices while Zoho\'s answer is lost', function (bool $older) {
    ($this->older)($older);
    ($this->export)('813');
    ($this->export)('814');
    $this->fake->inject(\Elcreator\aZoho\Testing\Fault::timeoutAfterWrite(), 'POST', '/books/v3/customerpayments');
    ($this->pay)(azohoCapture(['813', '814']));
    $origin = DB::table(ExternalOrigins::TABLE)->first();
    // An aFina before 0.1.84 has no allocations table.
    $parts = fn () => $older ? [] : DB::table(ExternalOrigins::ALLOCATIONS)->orderBy('seq')->get(['order_local_id', 'amount_minor'])->map(fn ($p) => [$p->order_local_id, (int) $p->amount_minor])->all();

    expect($this->fake->records('customerpayments'))->toHaveCount(1)->and($origin)->toMatchObject(['state' => 'attempt', 'order_local_id' => '813', 'amount_minor' => 12300])
        ->and($parts())->toBe($older ? [] : [['813', 12300], ['814', 12300]]);

    // The ledger holds money of each order of the payment that may be this one; an older aFina only that of the first.
    $held = fn (string $order): bool => app(ExternalOrigins::class)->openAttempt('live', $this->connection->id(), (string) $this->connection->config()['organization_id'], 'payment',
        [new OrderIdentity('live', 'scommerce', $order)], new Money(12300, 'EUR'));

    expect($held('813'))->toBeTrue()->and($held('814'))->toBe(!$older);
})->with($kernels);

it('holds the first allocation as before while aFina\'s migrations have not made the allocations table', function () {
    ($this->older)(false);
    ($this->export)('814');
    Illuminate\Support\Facades\Schema::drop(ExternalOrigins::ALLOCATIONS);
    $this->fake->inject(\Elcreator\aZoho\Testing\Fault::timeoutAfterWrite(), 'POST', '/books/v3/customerpayments');
    ($this->pay)(azohoCapture(['813', '814']));

    expect($this->fake->records('customerpayments'))->toHaveCount(1)
        ->and(DB::table(ExternalOrigins::TABLE)->first())->toMatchObject(['state' => 'attempt', 'order_local_id' => '813', 'amount_minor' => 12300]);
});

it('reports an adopted payment moved to another customer in Zoho as taken off the invoice, and Finance keeps it', function (bool $older) {
    ($this->older)($older);
    $invoice = ($this->export)();
    $payment = ($this->enter)([$invoice => 123.0]);
    ($this->poll)();
    $finance = DB::table('afina_payments')->get()->all();
    $customer = $this->fake->record('customerpayments', $payment)['customer_id'];
    ($this->edit)('customerpayments', $payment, ['customer_id' => 'other-customer']);
    ($this->touch)($invoice);
    ($this->poll)();
    ($this->touch)($invoice);
    ($this->poll)();

    expect(($this->movements)()[0])->toMatchObject($older ? ['state' => 'adopted', 'code' => null] : ['state' => 'deallocated', 'code' => ExternalMoneyLedger::CASH_DEALLOCATED])
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->pluck('kind')->all())->toBe($older ? ['adopted'] : ['adopted', 'deallocated'])
        ->and(DB::table('afina_payments')->get()->all())->toEqual($finance)->and(($this->row)()->status)->toBe('captured');

    ($this->edit)('customerpayments', $payment, ['customer_id' => $customer]);
    ($this->touch)($invoice);
    ($this->poll)();

    expect(($this->movements)()[0])->toMatchObject(['state' => 'adopted', 'code' => null])->and(DB::table('afina_payments')->get()->all())->toEqual($finance);
})->with($kernels);

it('asks about an adopted payment whose day changed in Zoho once, itself or through aFina\'s ledger, and Finance keeps it', function (bool $older) {
    ($this->older)($older);
    // aFina 0.1.86 asks itself, whatever aZoho takes it for; with an older one, aZoho does, from aFina 0.1.84.
    $kernel = defined(ExternalMoneyLedger::class . '::CASH_REDATED');
    $invoice = ($this->export)();
    $payment = ($this->enter)([$invoice => 123.0]);
    ($this->poll)();
    $finance = DB::table('afina_payments')->get()->all();
    ($this->edit)('customerpayments', $payment, ['date' => '2026-12-08']);
    ($this->touch)($invoice);
    ($this->poll)();

    expect(($this->open)())->toBe($older || $kernel ? [] : ['ZOHO_PAYMENT_CHANGED'])
        ->and(($this->movements)()[0])->toMatchObject(['state' => 'adopted', 'code' => $kernel ? 'EXTERNAL_MONEY_CASH_REDATED' : null])
        ->and(DB::table('afina_payments')->get()->all())->toEqual($finance)->and(($this->row)()->problem)->toBe($older || $kernel ? null : 'day:2026-12-08');

    ($this->edit)('customerpayments', $payment, ['date' => '2026-12-10']);
    ($this->touch)($invoice);
    ($this->poll)();

    expect(($this->open)())->toBe([])->and(($this->row)()->problem)->toBeNull()->and(($this->movements)()[0]->code)->toBeNull();
})->with($kernels);

/** Reads at a moment, for the client's clock and the one Finance checks times against. */
function azohoReadAt(object $test, string $at, ?string $invoice, array $package = []): void
{
    \Illuminate\Support\Carbon::setTestNow($at);
    $test->fake->freeze($at);

    if ($invoice !== null) {
        ($test->touch)($invoice);
    }

    ($test->poll)($package, 0);
}

/** An organization ahead of UTC, so the local day starts before the UTC one. */
function azohoEast(object $test, string $zone = 'Australia/Sydney'): void
{
    $test->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['organization']['time_zone'] = $zone;
    $test->services['organizations']->refreshMetadata($test->connection->id());
}

it('reports the day Zoho shows however early the payment is read, so a later reading asks nothing', function (string $zone) {
    ($this->older)(false);
    azohoEast($this, $zone);
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 123.0], o: ['date' => '2026-12-11']);
    // East of UTC already the 11th there, still the 10th in UTC.
    azohoReadAt($this, '2026-12-10T22:00:00Z', $invoice);

    expect(($this->movements)())->toBe([])->and(($this->captures)())->toBe([])->and(($this->row)()->status)->toBe('waiting')->and(($this->open)())->toBe([]);

    azohoReadAt($this, '2026-12-11T00:30:00Z', $invoice);
    azohoReadAt($this, '2026-12-12T12:00:00Z', $invoice);

    expect(($this->captures)())->toBe([12300])->and(($this->movements)()[0])->toMatchObject(['state' => 'adopted', 'code' => null])
        ->and(substr((string) ($this->movements)()[0]->occurred_at, 0, 10))->toBe('2026-12-11')
        ->and(($this->open)())->toBe([])->and(($this->row)()->problem)->toBeNull();
})->with(['Australia/Sydney', 'noon there is the UTC day before' => 'Pacific/Auckland', 'UTC+14' => 'Pacific/Kiritimati'])
    ->after(fn () => \Illuminate\Support\Carbon::setTestNow());

it('reads again soon a payment the ledger holds that comes back before its day begins in UTC', function () {
    ($this->older)(false);
    azohoEast($this);
    $invoice = ($this->export)();
    $payment = ($this->enter)([$invoice => 23.0], o: ['date' => '2026-12-11']);
    $package = ['payments' => ['import_parts' => false]];
    azohoReadAt($this, '2026-12-11T00:30:00Z', $invoice, $package);
    $customer = $this->fake->record('customerpayments', $payment)['customer_id'];
    ($this->edit)('customerpayments', $payment, ['customer_id' => '1']);
    azohoReadAt($this, '2026-12-11T00:40:00Z', $invoice, $package);

    expect(($this->row)()->status)->not->toBe('external')->and(($this->movements)()[0]->state)->toBe('deallocated');

    ($this->edit)('customerpayments', $payment, ['customer_id' => $customer, 'date' => '2026-12-12']);
    // 09:00 on the 12th in Sydney.
    azohoReadAt($this, '2026-12-11T22:00:00Z', $invoice, $package);

    expect(($this->movements)()[0]->state)->toBe('deallocated')
        ->and((string) DB::table('azoho_documents')->where('zoho_id', $invoice)->value('payments_next_at'))->toStartWith('2026-12-11 22:10');

    // Nothing changes in Zoho: the scheduled reading alone brings it back.
    azohoReadAt($this, '2026-12-12T00:30:00Z', null, $package);

    expect(($this->movements)()[0]->state)->toBe('review')->and(($this->row)()->status)->toBe('external')->and(($this->captures)())->toBe([]);
})->after(fn () => \Illuminate\Support\Carbon::setTestNow());

it('closes the open question about a payment while its new day has not begun in UTC, so nobody counts it with the old day', function () {
    ($this->older)(false);
    azohoEast($this);
    $invoice = ($this->export)();
    $payment = ($this->enter)([$invoice => 23.0], o: ['date' => '2026-12-11']);
    $package = ['payments' => ['import_parts' => false]];
    azohoReadAt($this, '2026-12-11T04:00:00Z', $invoice, $package);

    expect(($this->movements)()[0]->state)->toBe('review')->and(($this->row)()->status)->toBe('external');

    ($this->edit)('customerpayments', $payment, ['date' => '2026-12-12']);
    // 09:00 on the 12th in Sydney.
    azohoReadAt($this, '2026-12-11T22:00:00Z', $invoice, $package);

    expect(($this->movements)()[0]->state)->toBe('deallocated')->and(($this->captures)())->toBe([])->and(($this->open)())->toBe([])
        ->and((string) DB::table('azoho_documents')->where('zoho_id', $invoice)->value('payments_next_at'))->toStartWith('2026-12-11 22:10');

    // Read again before the day begins, then after: the scheduled reading alone asks again, with the new day.
    azohoReadAt($this, '2026-12-11T22:20:00Z', null, $package);
    expect(($this->movements)()[0]->state)->toBe('deallocated');
    azohoReadAt($this, '2026-12-12T00:30:00Z', null, $package);

    expect(($this->movements)()[0]->state)->toBe('review')
        // An aFina before 0.1.86 keeps the first day it was told of a payment that waits.
        ->and(substr((string) ($this->movements)()[0]->occurred_at, 0, 10))->toBe(defined(ExternalMoneyLedger::class . '::CASH_REDATED') ? '2026-12-12' : '2026-12-11')
        ->and(($this->row)()->status)->toBe('external')->and(($this->captures)())->toBe([]);
})->after(fn () => \Illuminate\Support\Carbon::setTestNow());

it('reports a payment moved to a day ahead with that day on every reading, so it is asked about once', function () {
    ($this->older)(false);
    $invoice = ($this->export)();
    $payment = ($this->enter)([$invoice => 123.0]);
    ($this->poll)();
    $kernel = defined(ExternalMoneyLedger::class . '::CASH_REDATED');
    ($this->edit)('customerpayments', $payment, ['date' => '2026-12-20']);
    azohoReadAt($this, '2026-12-12T08:00:00Z', $invoice);
    $first = ($this->movements)()[0];
    $reviews = DB::table('azoho_reviews')->get()->all();
    azohoReadAt($this, '2026-12-13T08:00:00Z', $invoice);
    $second = ($this->movements)()[0];

    expect($second->code)->toBe($kernel ? 'EXTERNAL_MONEY_CASH_REDATED' : null)->and(($this->open)())->toBe($kernel ? [] : ['ZOHO_PAYMENT_CHANGED'])
        ->and(DB::table('azoho_reviews')->count())->toBe(count($reviews))->and(($this->captures)())->toBe([12300]);

    if ($kernel) {
        expect(substr((string) $second->reported_occurred_at, 0, 10))->toBe('2026-12-20')->and($second->opened_at)->toBe($first->opened_at)
            ->and(DB::table(ExternalMoneyLedger::EVENTS)->where('kind', 'redated')->count())->toBe(1);
    }
})->after(fn () => \Illuminate\Support\Carbon::setTestNow());

it('closes its own question about a changed day once aFina has been told the day and asks itself', function () {
    ($this->older)(false);

    if (!defined(ExternalMoneyLedger::class . '::CASH_REDATED')) {
        $this->markTestSkipped('This aFina does not ask about a changed day.');
    }

    $invoice = ($this->export)();
    $payment = ($this->enter)([$invoice => 123.0]);
    ($this->poll)();
    ($this->edit)('customerpayments', $payment, ['date' => '2026-12-08']);
    // As before the upgrade: aZoho's question is open and the ledger has not heard of the day.
    $row = ($this->row)();
    DB::table('azoho_payments')->where('id', $row->id)->update(['problem' => 'day:2026-12-08']);
    (new \Elcreator\aZoho\Review\Reviews($this->services['clients']->clock()))->raise($this->connection, 'ZOHO_PAYMENT_CHANGED',
        PaymentImporter::subject($invoice, $payment), ['paid_on_now' => '2026-12-08']);
    ($this->touch)($invoice);
    ($this->poll)();

    expect(($this->open)())->toBe([])->and(($this->row)()->problem)->toBeNull()
        ->and(($this->movements)()[0]->code)->toBe('EXTERNAL_MONEY_CASH_REDATED');
});

/**
 * A movement as the previous version left it: read at 09:00 on the 11th in Sydney and dated by that moment, still the 10th
 * in UTC, while the row keeps the 11th of Zoho.
 */
function azohoDatedEarly(): void
{
    $columns = array_filter(AZOHO_SITE_DAY_COLUMNS, fn (string $column) => \Illuminate\Support\Facades\Schema::hasColumn(ExternalMoneyLedger::TABLE, $column));
    DB::table(ExternalMoneyLedger::TABLE)->update(['occurred_at' => '2026-12-10 22:00:00.000', 'reported_occurred_at' => null, 'settled_occurred_at' => null] + array_fill_keys($columns, null));
}

it('tells aFina no day of a payment counted a day early by an earlier version until Zoho shows another one', function () {
    ($this->older)(false);
    azohoEast($this);
    $invoice = ($this->export)();
    $payment = ($this->enter)([$invoice => 123.0], o: ['date' => '2026-12-11']);
    azohoReadAt($this, '2026-12-11T00:30:00Z', $invoice);
    azohoDatedEarly();
    $finance = DB::table('afina_payments')->get()->all();
    $redated = fn (): int => DB::table(ExternalMoneyLedger::EVENTS)->where('kind', 'redated')->count();
    azohoReadAt($this, '2026-12-11T03:00:00Z', $invoice);
    azohoReadAt($this, '2026-12-12T12:00:00Z', $invoice);
    // Moved to another customer and back: the payment returns to the ledger, still with no other day.
    $customer = $this->fake->record('customerpayments', $payment)['customer_id'];
    ($this->edit)('customerpayments', $payment, ['customer_id' => '1']);
    azohoReadAt($this, '2026-12-12T13:00:00Z', $invoice);
    ($this->edit)('customerpayments', $payment, ['customer_id' => $customer]);
    azohoReadAt($this, '2026-12-12T14:00:00Z', $invoice);

    expect(($this->movements)()[0])->toMatchObject(['state' => 'adopted', 'code' => null, 'reported_occurred_at' => null])
        ->and($redated())->toBe(0)->and(($this->open)())->toBe([]);

    ($this->edit)('customerpayments', $payment, ['date' => '2026-12-08']);
    azohoReadAt($this, '2026-12-13T08:00:00Z', $invoice);
    $first = ($this->movements)()[0];
    azohoReadAt($this, '2026-12-14T08:00:00Z', $invoice);

    expect(($this->movements)()[0])->toMatchObject(['code' => 'EXTERNAL_MONEY_CASH_REDATED', 'opened_at' => $first->opened_at])
        ->and($redated())->toBe(1)->and(($this->open)())->toBe([])->and(DB::table('afina_payments')->get()->all())->toEqual($finance);

    // Set back, aFina is still told: the day it counted is the earlier one, so its question stays.
    ($this->edit)('customerpayments', $payment, ['date' => '2026-12-11']);
    azohoReadAt($this, '2026-12-15T08:00:00Z', $invoice);

    expect(substr((string) ($this->movements)()[0]->reported_occurred_at, 0, 10))->toBe('2026-12-11')->and($redated())->toBe(2);
})->after(fn () => \Illuminate\Support\Carbon::setTestNow())
    ->skip(fn () => !class_exists(ExternalMoneyLedger::class) || !defined(ExternalMoneyLedger::class . '::CASH_REDATED'), 'This aFina does not ask about a changed day.');

it('tells aFina no other day of a payment a person counted a day early before aZoho read it again', function () {
    ($this->older)(false);
    azohoEast($this);
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 23.0], o: ['date' => '2026-12-11']);
    $package = ['payments' => ['import_parts' => false]];
    azohoReadAt($this, '2026-12-11T00:30:00Z', $invoice, $package);
    azohoDatedEarly();
    [$movement] = ($this->movements)();
    ($this->ledger)()->decide((int) $movement->id, (int) $movement->revision, ExternalMoneyLedger::ADOPT, 'manager:1', 'bank statement', ['target' => 'scommerce:order:813', 'confirm' => true]);
    azohoReadAt($this, '2026-12-12T12:00:00Z', $invoice, $package);

    expect(($this->row)()->status)->toBe('captured')->and(($this->captures)())->toBe([2300])
        ->and(($this->movements)()[0])->toMatchObject(['state' => 'adopted', 'code' => null, 'reported_occurred_at' => null]);
})->after(fn () => \Illuminate\Support\Carbon::setTestNow())
    ->skip(fn () => !class_exists(ExternalMoneyLedger::class) || !defined(ExternalMoneyLedger::class . '::CASH_REDATED'), 'This aFina does not ask about a changed day.');

it('tells aFina the day of a payment that still waits there, so it is counted with the day Zoho shows', function () {
    ($this->older)(false);
    azohoEast($this);
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 23.0], o: ['date' => '2026-12-11']);
    $package = ['payments' => ['import_parts' => false]];
    azohoReadAt($this, '2026-12-11T00:30:00Z', $invoice, $package);
    azohoDatedEarly();
    azohoReadAt($this, '2026-12-11T03:00:00Z', $invoice, $package);

    expect(($this->movements)()[0]->state)->toBe('review')->and(substr((string) ($this->movements)()[0]->occurred_at, 0, 10))->toBe('2026-12-11');
})->after(fn () => \Illuminate\Support\Carbon::setTestNow())
    ->skip(fn () => !class_exists(ExternalMoneyLedger::class) || !defined(ExternalMoneyLedger::class . '::CASH_REDATED'), 'This aFina does not ask about a changed day.');

/** An organization and a website in time zones of their own. Only for an aFina that counts days at the website. */
function azohoZones(object $test, string $organization, string $site): void
{
    ($test->older)(false);

    if (!class_exists(\Elcreator\aFina\Support\SiteDay::class)) {
        $test->markTestSkipped('This aFina counts days in UTC.');
    }

    AzohoTestCore::$config['site_timezone'] = $site;
    azohoEast($test, $organization);
}

it('counts a payment dated today at once when the day has begun on the site, whatever the organization\'s day is', function (string $organization, string $site, string $at) {
    azohoZones($this, $organization, $site);
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 123.0], o: ['date' => '2026-12-11']);
    azohoReadAt($this, $at, $invoice);

    expect(($this->captures)())->toBe([12300])->and(($this->row)()->status)->toBe('captured')
        ->and(($this->movements)()[0])->toMatchObject(['state' => 'adopted', 'code' => null, 'occurred_on' => '2026-12-11', 'day_zone' => $site]);

    azohoReadAt($this, '2026-12-11T12:00:00Z', $invoice);
    azohoReadAt($this, '2026-12-13T12:00:00Z', $invoice);

    expect(($this->movements)()[0])->toMatchObject(['state' => 'adopted', 'code' => null, 'reported_on' => null])->and(($this->captures)())->toBe([12300])
        ->and(($this->open)())->toBe([]);
})->with([
    'both east of UTC' => ['Australia/Sydney', 'Australia/Sydney', '2026-12-10T13:01:00Z'],
    'both at UTC+14' => ['Pacific/Kiritimati', 'Pacific/Kiritimati', '2026-12-10T10:01:00Z'],
    'the organization is still on the day before' => ['UTC', 'Pacific/Auckland', '2026-12-10T11:01:00Z'],
    'the site is behind' => ['Australia/Sydney', 'America/New_York', '2026-12-11T05:01:00Z'],
])->after(fn () => \Illuminate\Support\Carbon::setTestNow());

it('waits without a question for a payment whose day has begun for the organization but not on the site', function () {
    azohoZones($this, 'Australia/Sydney', 'America/New_York');
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 123.0], o: ['date' => '2026-12-11']);
    // The 11th in Sydney and in UTC, still 23:59 on the 10th in New York.
    azohoReadAt($this, '2026-12-11T04:59:00Z', $invoice);

    expect(($this->movements)())->toBe([])->and(($this->captures)())->toBe([])->and(($this->row)()->status)->toBe('waiting')->and(($this->open)())->toBe([])
        ->and((string) DB::table('azoho_documents')->where('zoho_id', $invoice)->value('payments_next_at'))->toStartWith('2026-12-11 05:09');

    // The scheduled reading alone counts it.
    azohoReadAt($this, '2026-12-11T05:10:00Z', null);

    expect(($this->captures)())->toBe([12300])->and(($this->movements)()[0]->occurred_on)->toBe('2026-12-11');
})->after(fn () => \Illuminate\Support\Carbon::setTestNow());

it('asks about a payment dated ahead both on the site and for the organization', function () {
    azohoZones($this, 'UTC', 'Pacific/Auckland');
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 123.0], o: ['date' => '2026-12-12']);
    azohoReadAt($this, '2026-12-10T12:00:00Z', $invoice);

    expect(($this->captures)())->toBe([])->and(($this->row)())->toMatchObject(['status' => 'held', 'doubts' => '["block:date"]'])
        ->and(($this->open)())->toBe(['ZOHO_PAYMENT_DECISION']);
})->after(fn () => \Illuminate\Support\Carbon::setTestNow());

it('closes the open question about a payment while its new day has not begun on the site', function () {
    azohoZones($this, 'Australia/Sydney', 'America/New_York');
    $invoice = ($this->export)();
    $payment = ($this->enter)([$invoice => 23.0], o: ['date' => '2026-12-11']);
    $package = ['payments' => ['import_parts' => false]];
    azohoReadAt($this, '2026-12-11T06:00:00Z', $invoice, $package);

    expect(($this->movements)()[0]->state)->toBe('review');

    ($this->edit)('customerpayments', $payment, ['date' => '2026-12-12']);
    azohoReadAt($this, '2026-12-12T04:00:00Z', $invoice, $package);

    expect(($this->movements)()[0]->state)->toBe('deallocated')->and(($this->captures)())->toBe([])->and(($this->open)())->toBe([]);

    azohoReadAt($this, '2026-12-12T05:30:00Z', null, $package);

    expect(($this->movements)()[0])->toMatchObject(['state' => 'review', 'occurred_on' => '2026-12-12'])->and(($this->captures)())->toBe([]);
})->after(fn () => \Illuminate\Support\Carbon::setTestNow());

it('raises no question after the upgrade about payments reported with noon before it', function (string $organization, string $site) {
    azohoZones($this, $organization, $site);
    $package = ['payments' => ['import_parts' => false]];
    // Before the kernel's migration aZoho reports noon of the organization, as earlier versions did.
    \Illuminate\Support\Facades\Schema::table(ExternalMoneyLedger::TABLE, fn ($table) => $table->dropColumn(AZOHO_SITE_DAY_COLUMNS));
    [$counted, $changed, $waiting] = [($this->export)(), ($this->export)('814'), ($this->export)('815')];
    ($this->enter)([$counted => 123.0], o: ['date' => '2026-12-11']);
    $moved = ($this->enter)([$changed => 123.0], o: ['date' => '2026-12-11']);
    ($this->enter)([$waiting => 23.0], o: ['date' => '2026-12-11']);
    $read = function (string $at) use ($counted, $changed, $waiting, $package): void {
        array_map($this->touch, [$counted, $changed]);
        azohoReadAt($this, $at, $waiting, $package);
        array_map($this->touch, [$counted, $changed, $waiting]);
        ($this->poll)($package, 0);
    };
    $read('2026-12-12T12:00:00Z');
    ($this->edit)('customerpayments', $moved, ['date' => '2026-12-10']);
    $read('2026-12-13T12:00:00Z');
    $states = fn (): array => array_map(fn (object $row) => [$row->state, $row->code, $row->opened_at], ($this->movements)());
    $events = fn (): int => DB::table(ExternalMoneyLedger::EVENTS)->count();
    [$before, $told, $captures] = [$states(), $events(), DB::table('afina_payments')->get()->all()];

    expect(array_column($before, 0))->toBe(['adopted', 'adopted', 'review'])->and(array_column($before, 1))->sequence(
        fn ($code) => $code->toBeNull(), fn ($code) => $code->toBe('EXTERNAL_MONEY_CASH_REDATED'), fn ($code) => $code->not->toBeNull());

    (require AZOHO_AFINA_PATH . '/database/migrations/2027_01_15_000001_add_afina_finance_external_money_site_days.php')->up();
    $read('2026-12-14T12:00:00Z');
    $read('2026-12-15T12:00:00Z');

    expect($states())->toBe($before)->and($events())->toBe($told)->and(($this->open)())->toBe([])->and(DB::table('afina_payments')->get()->all())->toEqual($captures);
})->with([['Australia/Sydney', 'America/New_York'], ['Pacific/Kiritimati', 'Pacific/Pago_Pago'], ['America/Los_Angeles', 'Pacific/Auckland']])
    ->after(fn () => \Illuminate\Support\Carbon::setTestNow());

it('asks nothing about a payment that an earlier aZoho reported to a new aFina with noon, on another day at the site', function (int $told, ?string $code, int $events) {
    azohoZones($this, 'Australia/Sydney', 'America/Los_Angeles');
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 123.0], o: ['date' => '2026-12-11']);
    azohoReadAt($this, '2026-12-12T12:00:00Z', $invoice);
    // Noon of the 11th in Sydney is still the 10th in Los Angeles.
    DB::table(ExternalMoneyLedger::TABLE)->update(['occurred_at' => '2026-12-11 01:00:00.000', 'occurred_on' => '2026-12-10']);
    DB::table('azoho_payments')->update(['day_changed' => $told]);
    azohoReadAt($this, '2026-12-13T12:00:00Z', $invoice);
    azohoReadAt($this, '2026-12-14T12:00:00Z', $invoice);

    expect(($this->movements)()[0])->toMatchObject(['state' => 'adopted', 'code' => $code])->and(($this->captures)())->toBe([12300])->and(($this->open)())->toBe([])
        ->and(DB::table(ExternalMoneyLedger::EVENTS)->where('kind', 'redated')->count())->toBe($events);
})->with([
    'its day never changed in Zoho' => [0, null, 0],
    // aFina kept the wrong day, so the day Zoho shows is asked about, once.
    'its day changed there and back' => [1, 'EXTERNAL_MONEY_CASH_REDATED', 1],
])->after(fn () => \Illuminate\Support\Carbon::setTestNow());

it('waits for the day in UTC while aFina\'s migration for the website\'s days has not run', function () {
    azohoZones($this, 'Australia/Sydney', 'Australia/Sydney');
    \Illuminate\Support\Facades\Schema::table(ExternalMoneyLedger::TABLE, fn ($table) => $table->dropColumn(AZOHO_SITE_DAY_COLUMNS));
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 123.0], o: ['date' => '2026-12-11']);
    azohoReadAt($this, '2026-12-10T22:00:00Z', $invoice);

    expect(($this->movements)())->toBe([])->and(($this->row)()->status)->toBe('waiting')->and(($this->open)())->toBe([]);

    azohoReadAt($this, '2026-12-11T00:30:00Z', $invoice);

    expect(($this->captures)())->toBe([12300])->and(($this->movements)()[0]->occurred_at)->toStartWith('2026-12-11 00:30');
})->after(fn () => \Illuminate\Support\Carbon::setTestNow());

it('asks about a changed day itself while aFina\'s migration for the days has not run', function () {
    ($this->older)(false);
    \Illuminate\Support\Facades\Schema::table(ExternalMoneyLedger::TABLE, fn ($table) => $table->dropColumn(['reported_occurred_at', 'settled_occurred_at']));
    $invoice = ($this->export)();
    $payment = ($this->enter)([$invoice => 123.0]);
    ($this->poll)();
    ($this->edit)('customerpayments', $payment, ['date' => '2026-12-08']);
    ($this->touch)($invoice);
    ($this->poll)();

    // Not marked as told: aFina kept no day, so a later upgrade must not be told the unchanged one.
    expect(($this->open)())->toBe(['ZOHO_PAYMENT_CHANGED'])->and(($this->row)()->problem)->toBe('day:2026-12-08')
        ->and((bool) (($this->row)()->day_changed ?? false))->toBeFalse();
})->skip(fn () => !class_exists(ExternalMoneyLedger::class) || !defined(ExternalMoneyLedger::class . '::CASH_REDATED'), 'This aFina has no columns for the days.');

it('keeps the attempt open when Zoho refuses a payment after an earlier request got no answer', function () {
    $this->fake->inject(\Elcreator\aZoho\Testing\Fault::timeout(), 'POST', '/books/v3/customerpayments');
    ($this->pay)(azohoCapture());
    $this->fake->inject(\Elcreator\aZoho\Testing\Fault::rateLimited(), 'POST', '/books/v3/customerpayments');
    ($this->pay)(azohoCapture());

    expect(DB::table(ExternalOrigins::TABLE)->pluck('state')->all())->toBe(['attempt']);
});

it('reads a payment of the ledger again soon when the invoice no longer lists it but the payment still names it', function () {
    $invoice = ($this->export)();
    $payment = ($this->enter)([$invoice => 123.0]);
    ($this->poll)();
    // The list leaves it out once; the payment itself still names the invoice.
    $state = 'waiting';
    $this->http->globalRequestMiddleware(function ($request) use (&$state, $invoice) {
        $state === 'waiting' && $request->getMethod() === 'GET' && $request->getUri()->getPath() === "/books/v3/invoices/{$invoice}/payments" && $state = 'asked';

        return $request;
    });
    $this->http->globalResponseMiddleware(function ($response) use (&$state) {
        if ($state !== 'asked') {
            return $response;
        }

        $state = 'done';

        return new GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json'], json_encode(['payments' => []] + json_decode((string) $response->getBody(), true)));
    });
    ($this->touch)($invoice);
    ($this->poll)();

    expect(($this->movements)()[0]->state)->toBe('adopted')
        ->and(DB::table('azoho_documents')->where('zoho_id', $invoice)->value('payments_next_at'))->not->toBeNull();
});
