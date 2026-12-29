<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Carbon\Carbon;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Operations\DatabaseOperationRunner;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aZoho\Delivery\Consumers;
use Elcreator\aZoho\Payments\PaymentExporter;
use Elcreator\aZoho\Payments\PaymentImporter;
use Elcreator\aZoho\Payments\PaymentRows;
use Elcreator\aZoho\Review\Reviews;
use Elcreator\aZoho\Review\ZohoReviewSource;
use Elcreator\aZoho\Sync\StatusPoller;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Elcreator\aZoho\Testing\Fault;
use Elcreator\aZoho\aZohoServiceProvider;
use Illuminate\Container\Container;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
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
    // An aFina without the ledger of external money (`$this->legacy`) has aZoho capture the payments itself.
    $this->legacy = false;
    $this->poller = fn (array $package = []): StatusPoller => azohoPoller($this->services, $this->shop, $package, $this->finance, !$this->legacy);
    $this->poll = function (array $package = [], int $seconds = 120): array {
        $this->fake->advance($seconds);

        return ($this->poller)($package)->poll(azohoConnections()->get($this->connection->id()));
    };
    $this->pay = fn ($event, array $package = []) => azohoDelivery($this->services, $this->shop, $package)->payment($this->connection->id(), $event);
    $this->export = function (string $order = '813', array $o = []): string {
        $this->shop->orders[$order] ??= azohoSimpleOrder($o + ['localId' => $order, 'reference' => 'SK-' . $order]);
        $id = azohoInvoices($this->services, $this->shop)['exporter']->export($this->shop->orders[$order], $this->connection, 'on_order')['invoice_id'];
        $this->fake->advance(3600);

        return $id;
    };
    // A payment somebody enters in Zoho now.
    $this->enter = function (array $applied, ?float $amount = null, array $o = []): string {
        $books = $this->services['clients']->forConnection($this->connection);
        $first = $this->fake->record('invoices', (string) array_key_first($applied));

        return (string) $books->post('/customerpayments', $o + ['customer_id' => $first['customer_id'], 'payment_mode' => 'Bank Transfer', 'amount' => $amount ?? array_sum($applied), 'date' => '2026-12-10',
            'reference_number' => 'VS813', 'invoices' => array_map(fn ($id, $sum) => ['invoice_id' => (string) $id, 'amount_applied' => $sum], array_keys($applied), $applied)])->json('payment.payment_id');
    };
    $this->edit = function (string $kind, string $id, array $values): void {
        $records = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID][$kind];
        $records[$id] = $values + $records[$id];
    };
    $this->touch = fn (string $invoice) => ($this->edit)('invoices', $invoice, ['last_modified_time' => $this->fake->now()->format('Y-m-d\TH:i:sO')]);
    $this->delete = function (string $payment): void {
        unset($this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['customerpayments'][$payment]);
    };
    $this->captures = fn (string $order = '813'): array => DB::table('afina_payments')->where(['provider' => 'zoho', 'order_local_id' => $order])->orderBy('id')->pluck('captured_minor')->map(fn ($v) => (int) $v)->all();
    $this->row = fn (?string $payment = null): ?object => DB::table('azoho_payments')->when($payment !== null, fn ($q) => $q->where('payment_id', $payment))->first();
    $this->open = fn (): array => DB::table('azoho_reviews')->where('status', 'open')->orderBy('id')->get()
        ->map(fn (object $review) => [$review->code, ...((array) json_decode($review->details, true))['why'] ?? []])->all();
    $this->source = new ZohoReviewSource(fn () => new Reviews($this->services['clients']->clock()), fn () => new PaymentRows($this->services['clients']->clock()), fn () => $this->takes ?? true,
        function (string $id): void {
            $this->asked = $id;
        });
    $this->reads = fn (): array => array_values(array_filter(array_map(fn ($call) => $call->path, $this->fake->calls('GET')), fn (string $path) => !str_ends_with($path, '/invoices')));
    // Without the invoices the status check reads for their content.
    $this->money = fn (): array => array_values(array_filter(($this->reads)(), fn (string $path) => str_contains($path, 'payments')));
    // Runs once, right after Zoho answered the next such request.
    $this->after = function (string $path, Closure $step): void {
        $state = 'waiting';
        $this->http->globalRequestMiddleware(function ($request) use (&$state, $path) {
            $state !== 'waiting' || $request->getMethod() !== 'GET' || !fnmatch($path, $request->getUri()->getPath()) || $state = 'asked';

            return $request;
        });
        $this->http->globalResponseMiddleware(function ($response) use (&$state, $step) {
            if ($state === 'asked') {
                $state = 'done';
                $step();
            }

            return $response;
        });
    };
    // What Zoho answers to such requests from now on; null for a 404.
    $this->rewrite = function (string $path, ?Closure $change): void {
        $asked = false;
        $this->http->globalRequestMiddleware(function ($request) use (&$asked, $path) {
            $asked = $request->getMethod() === 'GET' && fnmatch($path, $request->getUri()->getPath());

            return $request;
        });
        $this->http->globalResponseMiddleware(function ($response) use (&$asked, $change) {
            return !$asked ? $response : new GuzzleHttp\Psr7\Response($change === null ? 404 : 200, ['Content-Type' => 'application/json'],
                json_encode($change === null ? ['code' => 1002, 'message' => 'not found'] : $change(json_decode((string) $response->getBody(), true))));
        });
    };
    $this->since = fn (string $at) => DB::table('azoho_payment_imports')->insert(['connection_id' => $this->connection->id(), 'since' => $at]);
});

it('records a payment entered in Zoho once, as money for the order', function () {
    $this->legacy = true;
    $invoice = ($this->export)();
    $payment = ($this->enter)([$invoice => 123.0]);

    expect(($this->poll)()['payments'])->toBe(1)
        ->and(($this->poll)()['payments'])->toBe(0)
        ->and(($this->captures)())->toBe([12300]);
    $row = ($this->row)($payment);
    $finance = DB::table('afina_payments')->first();
    $event = json_decode((string) DB::table('afina_events')->where('event_type', 'PaymentCaptured')->value('payload'), true);

    expect($row)->toMatchObject(['origin' => 'zoho', 'status' => 'captured', 'local_id' => '813', 'invoice_id' => $invoice, 'amount_minor' => 12300, 'currency' => 'EUR', 'paid_on' => '2026-12-10',
        'method_code' => 'bank_transfer', 'ledger_kind' => 'final', 'finance_payment_id' => $finance->uuid, 'application_id' => $payment . '0'])
        ->and($finance)->toMatchObject(['provider' => 'zoho', 'environment' => 'live', 'commerce_source' => 'scommerce', 'method_code' => 'bank_transfer', 'ledger_kind' => 'final',
            'remote_payment_id' => 'zoho:live:o' . FakeZohoBooks::ORGANIZATION_ID . ":p{$payment}:i{$invoice}"])
        ->and($event)->toMatchArray(['provider' => 'zoho', 'method_code' => 'bank_transfer', 'amount_minor' => 12300])
        ->and(($this->open)())->toBe([]);
});

it('adds up partial payments to the cent', function () {
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 41.1]);
    ($this->poll)();
    ($this->enter)([$invoice => 0.1]);
    ($this->enter)([$invoice => 81.8]);
    ($this->poll)();

    expect(($this->captures)())->toBe([4110, 10, 8180])
        ->and(DB::table('azoho_payments')->orderBy('id')->pluck('ledger_kind')->all())->toBe(['deposit', 'deposit', 'final'])
        ->and(($this->open)())->toBe([]);
});

it('gives each order its share of one payment', function () {
    [$one, $two] = [($this->export)(), ($this->export)('900')];
    $customer = $this->fake->record('invoices', (string) $one)['customer_id'];
    ($this->edit)('invoices', $two, ['customer_id' => $customer]);
    ($this->enter)([$one => 123.0, $two => 60.0]);
    ($this->poll)();

    expect(($this->captures)())->toBe([12300])->and(($this->captures)('900'))->toBe([6000])
        ->and(DB::table('azoho_payments')->where('status', 'captured')->count())->toBe(2);
});

it('takes no status, lowered balance, credit or write-off for a payment', function (array $values) {
    $invoice = ($this->export)();
    $this->fake->advance(60);
    ($this->edit)('invoices', $invoice, $values);
    ($this->touch)($invoice);

    expect(($this->poll)()['payments'])->toBe(0)
        ->and(DB::table('afina_payments')->count() + DB::table('azoho_payments')->count() + DB::table('azoho_reviews')->count())->toBe(0);
})->with([
    'paid' => [['status' => 'paid', 'balance' => 0.0]],
    'lowered balance' => [['status' => 'partially_paid', 'balance' => 23.0]],
    'credit' => [['status' => 'paid', 'balance' => 0.0, 'credits_applied' => 123.0]],
    'write-off' => [['status' => 'paid', 'balance' => 0.0, 'write_off_amount' => 123.0]],
]);

it('does not record what aZoho sent itself, and asks Zoho nothing about it', function () {
    ($this->pay)(azohoCapture());
    $this->fake->advance(3600);
    $this->fake->clearJournal();
    ($this->poll)();

    expect(($this->captures)())->toBe([])
        ->and(($this->row)())->toMatchObject(['origin' => 'shop', 'status' => 'linked', 'amount_minor' => 12300, 'fact_id' => 'f0c1d2e3-0000-4000-8000-000000000001'])
        ->and(($this->money)())->toBe([]);
});

it('recognises a payment an older version of aZoho sent', function () {
    ($this->pay)(azohoCapture());
    DB::table('azoho_payments')->delete();
    ($this->poll)();

    expect(($this->captures)())->toBe([])->and(($this->row)())->toMatchObject(['origin' => 'shop', 'status' => 'linked'])->and(($this->open)())->toBe([]);
});

it('waits for the outcome of a payment whose answer was lost', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/customerpayments');
    ($this->pay)(azohoCapture());
    ($this->poll)();

    expect(($this->captures)())->toBe([])->and(($this->open)())->toBe([])
        ->and(DB::table('azoho_payments')->orderBy('id')->pluck('status')->all())->toBe(['sending', 'waiting']);

    // The next delivery finds it.
    ($this->pay)(azohoCapture());
    ($this->poll)(seconds: 700);

    expect(DB::table('azoho_payments')->pluck('status')->all())->toBe(['linked'])->and(($this->captures)())->toBe([])->and(($this->open)())->toBe([]);
});

it('asks a person when the outcome stays unknown for a day', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/customerpayments');
    ($this->pay)(azohoCapture());
    ($this->poll)();
    ($this->poll)(seconds: 90000);

    expect(($this->captures)())->toBe([])->and(($this->open)()[0])->toContain(Reviews::PAYMENT_DECISION, 'copy', 'export');
});

it('does not record a payment that is sent while the invoice is read', function (string $path) {
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 1.0], o: ['description' => 'part']);
    $event = azohoCapture(payload: ['amount_minor' => 5000, 'allocations' => [['commerce_source' => 'scommerce', 'order_local_id' => '813', 'amount_minor' => 5000]]]);
    ($this->after)($path, fn () => ($this->pay)($event));
    ($this->poll)();
    ($this->poll)(seconds: 700);

    expect(($this->captures)())->toBe([100])
        ->and(DB::table('azoho_payments')->where('origin', 'shop')->pluck('status')->all())->toBe(['linked'])
        ->and(($this->open)())->toBe([]);
})->with(['after the list of invoices' => ['/books/v3/invoices'], 'after its payments' => ['/books/v3/invoices/*/payments'], 'after one of them' => ['/books/v3/customerpayments/*']]);

it('records a payment once when two checks read it at the same time', function (string $path) {
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 100.0]);
    ($this->after)($path, fn () => ($this->poller)()->poll(azohoConnections()->get($this->connection->id())));
    ($this->poll)();

    expect(($this->captures)())->toBe([10000])->and(DB::table('azoho_payments')->count())->toBe(1)->and(($this->open)())->toBe([]);
})->with([['/books/v3/invoices/*/payments'], ['/books/v3/customerpayments/*']]);

it('lets Zoho know of a refund of a recorded payment', function (?string $provider) {
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 123.0]);
    ($this->poll)();
    $event = azohoEvent('PaymentRefunded', 'afina', 'payment', ($this->row)()->finance_payment_id, ['provider' => $provider, 'provider_ref' => 're_1', 'method_code' => 'bank_transfer'] + azohoRefund()->payload);
    $outcome = azohoDelivery($this->services, $this->shop, ['refund' => ['export' => true]])->refund($this->connection->id(), $event);

    expect($outcome->receipt['skipped'] ?? null)->toBeNull()->and($outcome->kind)->toBe('succeeded')->and($this->fake->records('creditnotes'))->toHaveCount(1);
})->with(['zoho', null]);

it('does not send a recorded payment back to Zoho', function (array $payload) {
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 123.0]);
    ($this->poll)();
    $stored = DB::table('afina_events')->where('event_type', 'PaymentCaptured')->first();
    $event = azohoEvent('PaymentCaptured', 'afina', 'payment', (string) ($stored->source_entity_id ?? ($this->row)()->finance_payment_id), $payload + json_decode((string) $stored->payload, true));
    $writes = count($this->fake->writes());
    ($this->pay)($event);

    expect($this->fake->writes())->toHaveCount($writes)->and($this->fake->records('customerpayments'))->toHaveCount(1)
        ->and(Consumers::PAYMENTS_ALLOW['PaymentCaptured'] ?? Consumers::PAYMENTS_ALLOW)->toContain('/provider');
})->with(['as published' => [[]], 'its provider hidden by a policy' => [['provider' => null]]]);

it('holds what is not certain, and records it when a person calls it real', function (array $o, array $why, ?float $amount = null) {
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 23.0], $amount, $o);
    ($this->poll)();

    expect(($this->captures)())->toBe([])->and(($this->open)())->toBe([[Reviews::PAYMENT_DECISION, ...$why]])->and(($this->row)()->status)->toBe('held');

    $item = $this->source->open(1)[0];
    $this->source->resolveWith($item->id, ZohoReviewSource::REAL, 'manager:1', 'seen on the statement');
    expect($this->asked)->toBe($this->connection->id())->and(($this->captures)())->toBe([]);
    ($this->poll)();

    expect(($this->captures)())->toBe([2300])->and(($this->open)())->toBe([])
        ->and(DB::table('azoho_reviews')->first())->toMatchObject(['status' => 'resolved', 'action' => 'real', 'closed_by' => 'manager:1', 'reason' => 'seen on the statement']);
})->with([
    'unknown method' => [['payment_mode' => 'cash'], ['method']],
    'excess' => [[], ['excess:700'], 30.0],
    'a mark of aZoho it does not know' => [['description' => 'stripe ch_1 / order SK-813 #0123456789ab'], ['origin']],
]);

it('counts only the payments of the order itself, not those of a record of another type with the same id', function () {
    azohoShopPayment(2300, 0);
    azohoShopPayment(12300, 0, 'subscription');
    $app = Container::getInstance();
    $app->singleton(SubscriptionRegistry::class);
    $app->singleton(EventPublisher::class, fn () => new OutboxPublisher(new SubscriptionRegistry(), 'eu'));
    $app->bind(OperationRunner::class, fn () => new DatabaseOperationRunner());
    $app->instance(Factory::class, new Factory());
    (new aZohoServiceProvider($app))->register();
    // The query is wired in the service provider.
    $payments = (new ReflectionProperty(PaymentImporter::class, 'financePayments'))->getValue($app->make(PaymentImporter::class));

    expect(array_column($payments($this->shop->orders['813']), 'capturedMinor'))->toBe([2300]);
});

it('never records a payment a person called a duplicate', function (bool $legacy) {
    $this->legacy = $legacy;
    azohoShopPayment(12300, 0);
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 123.0]);
    ($this->poll)();
    expect(($this->open)())->toBe([[Reviews::PAYMENT_DECISION, ...($legacy ? ['paid:12300'] : []), 'shop:12300']]);

    $this->source->resolveWith($this->source->open(1)[0]->id, ZohoReviewSource::DUPLICATE, 'manager:1', '');
    ($this->touch)($invoice);
    ($this->poll)();
    ($this->poll)(seconds: 90000);

    expect(($this->captures)())->toBe([])->and(($this->open)())->toBe([])->and(($this->row)()->status)->toBe('dismissed');
})->with(['aFina with the ledger' => [false], 'aFina without it' => [true]]);

it('asks again when the payment is not what the person saw', function () {
    $invoice = ($this->export)();
    $payment = ($this->enter)([$invoice => 23.0], o: ['payment_mode' => 'cash']);
    ($this->poll)();
    $this->source->resolveWith($this->source->open(1)[0]->id, ZohoReviewSource::REAL, 'manager:1', '');
    ($this->edit)('customerpayments', $payment, ['date' => '2026-12-09']);
    ($this->poll)();

    expect(($this->captures)())->toBe([])->and(($this->open)())->toBe([[Reviews::PAYMENT_DECISION, 'method']]);
});

it('refuses an answer given on a page that shows the payment as it was', function (string $path, array $change) {
    $invoice = ($this->export)();
    $payment = ($this->enter)([$invoice => 23.0], o: ['payment_mode' => 'cash']);
    ($this->poll)();
    $shown = $this->source->open(1)[0]->id;
    ($this->poll)(seconds: 90000);
    expect($this->source->open(1)[0]->id)->toBe($shown);

    ($this->edit)('customerpayments', $payment, $change);
    ($this->touch)($invoice);
    ($this->poll)();

    expect(fn () => $this->source->resolveWith($shown, $path, 'manager:1', ''))->toThrow(ReviewException::class)
        ->and(($this->row)()->status)->toBe('held')->and($this->source->openCount())->toBe(1)
        ->and($this->source->open(1)[0]->id)->not->toBe($shown);
})->with([
    'another day, called real' => [ZohoReviewSource::REAL, ['date' => '2026-12-09']],
    'another day, called a duplicate' => [ZohoReviewSource::DUPLICATE, ['date' => '2026-12-09']],
]);

it('cannot record what does not fit the order, whatever a person says', function (Closure $break, string $why) {
    $invoice = ($this->export)();
    $payment = ($this->enter)([$invoice => 123.0]);
    $break($this, $payment, $invoice);
    ($this->poll)();
    $item = $this->source->open(1)[0];

    expect(($this->captures)())->toBe([])->and(($this->open)())->toBe([[Reviews::PAYMENT_DECISION, $why]])
        ->and(array_column($item->actions, 'key'))->toBe([ZohoReviewSource::DUPLICATE])
        ->and(fn () => $this->source->resolveWith($item->id, ZohoReviewSource::REAL, 'manager:1', ''))->toThrow(ReviewException::class)
        ->and(fn () => $this->source->resolve($item->id, 'manager:1', ''))->toThrow(ReviewException::class);
})->with([
    'currency' => [fn ($t, $p) => ($t->edit)('customerpayments', $p, ['currency_code' => 'CZK']), 'currency'],
    'currency of the order' => [fn ($t) => $t->shop->orders['813'] = azohoSimpleOrder(['currency' => 'CZK', 'total' => new Money(12300, 'CZK')]), 'currency'],
    'no exact amount' => [fn ($t, $p) => ($t->edit)('customerpayments', $p, ['amount' => 'n/a']), 'amount'],
    'part of a cent' => [fn ($t, $p) => ($t->edit)('customerpayments', $p, ['amount' => 123.005]), 'amount'],
    'another customer' => [fn ($t, $p) => ($t->edit)('customerpayments', $p, ['customer_id' => '1']), 'customer'],
    'a day ahead' => [fn ($t, $p) => ($t->edit)('customerpayments', $p, ['date' => '2027-01-31']), 'date'],
    'no order' => [function ($t) {
        $t->shop->orders = [];
    }, 'order'],
]);

it('reports a recorded payment that is changed or removed in Zoho and leaves Finance alone', function () {
    $this->legacy = true;
    $invoice = ($this->export)();
    $payment = ($this->enter)([$invoice => 100.0]);
    ($this->poll)();
    $finance = DB::table('afina_payments')->get()->all();
    $row = $this->fake->record('customerpayments', (string) $payment);
    $change = function (float $sum) use ($payment, $invoice, $row): void {
        ($this->edit)('customerpayments', $payment, ['amount' => $sum, 'invoices' => [['amount_applied' => $sum] + $row['invoices'][0]]]);
        ($this->touch)($invoice);
        ($this->poll)();
    };
    $change(90.0);
    ($this->touch)($invoice);
    ($this->poll)();

    expect(($this->open)())->toBe([[Reviews::PAYMENT_CHANGED]])->and($this->source->open(1)[0]->details)->toMatchArray(['amount' => '100.00 EUR', 'now' => '90.00 EUR']);

    $change(100.0);
    expect(($this->open)())->toBe([]);

    ($this->delete)($payment);
    ($this->touch)($invoice);
    ($this->poll)();

    expect(($this->open)())->toBe([[Reviews::PAYMENT_REMOVED]])->and(DB::table('afina_payments')->get()->all())->toEqual($finance);
    $this->source->resolve($this->source->open(1)[0]->id, 'manager:1', 'money returned');
    ($this->touch)($invoice);
    ($this->poll)();
    expect(($this->open)())->toBe([]);
});

it('reports a recorded payment whose invoice was deleted', function () {
    $this->legacy = true;
    $invoice = ($this->export)();
    $payment = ($this->enter)([$invoice => 100.0]);
    ($this->poll)();
    ($this->delete)($payment);
    unset($this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'][$invoice]);
    // The check of invoices not seen for a week finds it, and the next run looks at its payments.
    ($this->poll)(seconds: 8 * 86400);
    ($this->poll)();

    expect(($this->open)())->toBe([[Reviews::PAYMENT_REMOVED]]);
});

it('drops the question when the payment is removed before it was recorded', function () {
    $invoice = ($this->export)();
    $payment = ($this->enter)([$invoice => 23.0], o: ['payment_mode' => 'cash']);
    ($this->poll)();
    ($this->delete)($payment);
    ($this->touch)($invoice);
    ($this->poll)();

    expect(($this->open)())->toBe([])->and(($this->row)()->status)->toBe('gone')->and(($this->captures)())->toBe([]);
});

it('asks for every payment with the setting `review`, and for a value it does not know', function (mixed $mode) {
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 123.0]);
    ($this->poll)(['payments' => ['import' => $mode]]);

    expect(($this->captures)())->toBe([])->and(($this->open)())->toBe([[Reviews::PAYMENT_DECISION, 'review']]);
})->with(['review', 'automatic']);

it('reads nothing with the setting `off` and records nothing of that time when it is switched on', function (mixed $off) {
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 23.0]);
    $this->fake->clearJournal();
    ($this->poll)(['payments' => ['import' => $off]]);
    expect(($this->money)())->toBe([])->and(DB::table('azoho_payments')->count())->toBe(0);

    ($this->poll)(seconds: 3600);
    ($this->enter)([$invoice => 100.0]);
    ($this->poll)();

    expect(($this->captures)())->toBe([10000])->and(($this->open)())->toBe([])
        ->and(DB::table('azoho_payments')->orderBy('id')->pluck('status')->all())->toBe(['history', 'captured']);

    $this->takes = false;
})->with(['off', false]);

it('reads payments back by default only where aZoho exports them', function (array $payments, bool $connection, string $mode, array $captures) {
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 123.0]);

    if ($connection) {
        $config = $this->connection->config();
        DB::table('afina_connections')->where('id', $this->connection->id())->update(['config' => json_encode(['azoho' => ['payments' => $payments] + ($config['azoho'] ?? [])] + $config)]);
    }

    $package = $connection ? [] : ['payments' => $payments];
    ($this->poll)($package);
    $importer = (new ReflectionProperty(StatusPoller::class, 'payments'))->getValue(($this->poller)($package));

    expect($importer->mode(azohoConnections()->get($this->connection->id())))->toBe($mode)
        ->and(($this->captures)())->toBe($captures)->and(($this->open)())->toBe([]);
})->with([
    'exported' => [['export' => true], false, 'auto', [12300]],
    'not exported' => [['export' => false], false, 'off', []],
    'not exported on this connection only' => [['export' => false], true, 'off', []],
    'not exported, read back on purpose' => [['export' => false, 'import' => 'auto'], false, 'auto', [12300]],
]);

it('does not record what was entered before the update', function () {
    $invoice = ($this->export)();
    $old = ($this->enter)([$invoice => 23.0]);
    $this->fake->advance(3600);
    ($this->since)($this->fake->now()->format('Y-m-d H:i:s'));
    ($this->touch)($invoice);
    ($this->poll)();
    expect(($this->row)($old)->status)->toBe('history')->and(($this->open)())->toBe([]);

    $close = ($this->enter)([$invoice => 10.0]);
    ($this->poll)(seconds: 3600);
    $new = ($this->enter)([$invoice => 90.0]);
    ($this->poll)();

    // Another clock may have entered it before.
    expect(($this->row)($close)->status)->toBe('held')->and(($this->open)())->toBe([[Reviews::PAYMENT_DECISION, 'before_update']])
        ->and(($this->captures)())->toBe([9000])->and(($this->row)($new)->status)->toBe('captured');
});

it('asks about a payment of the day of the update when Zoho does not tell when it was entered', function (string $date, array $open) {
    $invoice = ($this->export)();
    ($this->since)('2026-12-09 12:00:00');
    $payment = ($this->enter)([$invoice => 123.0], o: ['date' => $date]);
    unset($this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['customerpayments'][$payment]['created_time']);
    ($this->poll)();

    expect(($this->open)())->toBe($open);
})->with([['2026-12-09', [[Reviews::PAYMENT_DECISION, 'before_update']]], ['2026-12-10', []]]);

it('records a payment whose id looks like the number of a card', function () {
    $invoice = ($this->export)();
    $payment = ($this->enter)([$invoice => 123.0]);
    $payments = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['customerpayments'];
    $payments['4000000000000002'] = ['payment_id' => '4000000000000002'] + $payments[$payment];
    unset($payments[$payment]);

    expect(($this->poll)()['payments'])->toBe(1);
});

it('asks about a payment for a cancelled order', function () {
    $invoice = ($this->export)();
    $this->shop->orders['813'] = azohoSimpleOrder(['status' => 9]);
    ($this->enter)([$invoice => 123.0]);
    ($this->poll)();

    expect(($this->captures)())->toBe([])->and(($this->open)())->toBe([[Reviews::PAYMENT_DECISION, 'cancelled']]);
});

it('goes on in the next run after a failure or at the limit of requests', function () {
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 123.0]);
    $this->fake->inject(Fault::serverError(503), 'GET', '/books/v3/customerpayments/*', times: 20);
    azohoCatch(fn () => ($this->poll)());
    $this->fake->clearFaults();
    expect(($this->captures)())->toBe([]);

    $allowed = 0;

    do {
        $left = ++$allowed;
        $result = ($this->poller)()->poll($this->connection, static function () use (&$left): bool {
            return $left-- > 0;
        });
        expect(($this->captures)())->toBe($result['payments'] === 1 ? [12300] : [])->and($result['payments'] === 1 || $result['stopped'] === 'cancelled')->toBeTrue();
    } while ($result['payments'] === 0 && $allowed < 10);

    // The list, the invoice with its payments, and the payment.
    expect($allowed)->toBe(3);
});

it('records nothing from an answer it cannot read, and goes on with the other invoices', function (string $path, ?Closure $change) {
    $bad = ($this->export)();
    $payment = ($this->enter)([$bad => 123.0]);
    ($this->enter)([($this->export)('900') => 123.0]);
    ($this->rewrite)(strtr($path, ['{invoice}' => $bad, '{payment}' => $payment]), $change);
    $result = ($this->poll)();

    expect($result)->toMatchArray(['payments' => 1, 'stopped' => null])->and(($this->captures)())->toBe([])->and(($this->captures)('900'))->toBe([12300])
        ->and(DB::table('azoho_payments')->where('invoice_id', $bad)->count())->toBe(0)->and(($this->open)())->toBe([])
        ->and(array_filter($this->services['logger']->records, fn ($record) => str_contains($record['message'], 'payments of an invoice cannot be read')))->toHaveCount(1);

    // Not again with every check, but after some hours.
    $this->fake->clearJournal();
    ($this->poll)();
    expect(($this->money)())->toBe([]);
    ($this->poll)(seconds: 22000);
    expect(($this->reads)())->not->toBe([]);
})->with([
    'no list of payments' => ['/books/v3/invoices/{invoice}/payments', fn ($json) => ['code' => 0]],
    'a 404 for the payments of an invoice that is there' => ['/books/v3/invoices/{invoice}/payments', null],
    'no invoice' => ['/books/v3/invoices/{invoice}', fn ($json) => ['code' => 0]],
    'another payment' => ['/books/v3/customerpayments/{payment}', fn ($json) => ['payment' => ['payment_id' => '1'] + $json['payment']] + $json],
]);

it('records nothing while the list of payments is not whole', function (Closure $change) {
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 123.0]);
    ($this->rewrite)("/books/v3/invoices/{$invoice}/payments", $change);
    ($this->poll)();

    expect(($this->captures)())->toBe([])->and(($this->open)())->toBe([[Reviews::PAYMENT_DECISION, 'list']]);
})->with([
    'more pages' => [fn ($json) => $json + ['page_context' => ['has_more_page' => true]]],
    'a row without an id' => [fn ($json) => ['payments' => [...$json['payments'], ['amount' => 1]]] + $json],
]);

it('does not record a payment deleted while the invoice is read', function () {
    $invoice = ($this->export)();
    $payment = ($this->enter)([$invoice => 123.0]);
    ($this->after)('/books/v3/invoices/*/payments', fn () => ($this->delete)($payment));

    expect(($this->poll)())->toMatchArray(['payments' => 0, 'stopped' => null])->and(($this->captures)())->toBe([])->and(($this->open)())->toBe([]);
});

it('reads an amount exactly or not at all', function (mixed $amount, string $currency, ?int $minor) {
    expect(Elcreator\aZoho\Support\Minor::of($amount, $currency))->toBe($minor);
})->with([[12.34, 'EUR', 1234], ['0', 'EUR', 0], [0.1, 'EUR', 10], [-5, 'EUR', -500], [1500, 'JPY', 1500], ['1.234', 'KWD', 1234], [0.5, 'JPY', null], ['12.345', 'EUR', null],
    ['1e3', 'EUR', null], [null, 'EUR', null], ['', 'EUR', null], ['1,5', 'EUR', null], [true, 'EUR', null], [1, 'XXQ', null], [1, '', null]]);

it('reads a limited number of invoices in a run, and quiet ones not at all', function () {
    for ($i = 0; $i < PaymentImporter::READS + 2; $i++) {
        ($this->enter)([($this->export)((string) (900 + $i)) => 123.0]);
    }

    $this->fake->clearJournal();
    expect(($this->poll)()['payments'])->toBe(PaymentImporter::READS)
        // The invoice, its payments and the payment itself.
        ->and(($this->reads)())->toHaveCount(3 * PaymentImporter::READS + StatusPoller::COMPARES)
        ->and(($this->poll)()['payments'])->toBe(2);

    $this->fake->clearJournal();
    ($this->poll)();
    expect(($this->reads)())->toBe([]);
});

it('wakes what waits for the money of the order', function () {
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 123.0]);
    $key = Elcreator\aFina\Delivery\Subject::of(['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => '813'])->key();
    ($this->poll)();

    expect(DB::table('afina_wake_signals')->where('subject_key', $key)->exists())->toBeTrue();
});

it('keeps old payments out on a site that exported invoices before', function () {
    ($this->export)();
    $migration = require azohoPath('database/migrations/2026_12_19_100010_create_azoho_payments.php');
    $migration->down();
    $migration->up();
    $migration->up();

    expect(DB::table('azoho_payment_imports')->pluck('connection_id')->all())->toBe([$this->connection->id()])
        ->and(DB::table('azoho_documents')->value('payments_read_at'))->toBe(DB::table('azoho_documents')->value('zoho_last_modified_at'));
});

it('refuses to record while payments are not taken over', function () {
    $invoice = ($this->export)();
    ($this->enter)([$invoice => 23.0], o: ['payment_mode' => 'cash']);
    ($this->poll)();
    $this->takes = false;
    $item = $this->source->open(1)[0];

    expect(fn () => $this->source->resolveWith($item->id, ZohoReviewSource::REAL, 'manager:1', ''))->toThrow(ReviewException::class, 'does not take over')
        ->and($this->source->openCount())->toBe(1)->and($item->title . $item->remedy . implode('', $item->details))->not->toContain('aZoho::');
});

it('has a text for every reason to hold a payment', function () {
    $source = file_get_contents(azohoPath('src/Payments/PaymentImporter.php'));
    preg_match_all("/^            '([a-z_]+)(?::' \. .*?)?'? => [^\n]+,$/m", substr($source, strpos($source, 'private function doubts'), 3500), $doubts);
    $lang = require azohoPath('lang/en/global.php');

    expect(array_diff([...$doubts[1], 'list', 'order', 'customer', 'currency', 'amount', 'date', 'shop_payments', 'finance'], array_map(fn ($key) => substr($key, 11), array_filter(array_keys($lang), fn ($key) => str_starts_with($key, 'review_why_')))))->toBe([])
        ->and(count($doubts[1]))->toBeGreaterThan(8);
});
