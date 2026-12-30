<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Carbon\Carbon;
use Elcreator\aFina\Commerce\JournalOrderStatusHistory;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\Payments\PaymentQueries;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\SCommerce\OrderIngest;
use Elcreator\aZoho\Delivery\InvoiceDelivery;
use Elcreator\aZoho\Invoices\InvoiceExporter;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Elcreator\aZoho\Testing\Fault;
use Illuminate\Support\Facades\DB;

const AZOHO_VOID = '/books/v3/invoices/*/status/void';

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $this->http = azohoHttp($this->fake);
    $this->services = azohoServices($this->fake, $this->http);
    $this->connection = azohoConnected($this->services, $this->fake);
    azohoInvoiceMappings($this->connection);
    $this->shop = azohoShop([azohoSimpleOrder()]);
    $this->settled = [];
    $this->delivery = fn (array $package = []): InvoiceDelivery => azohoDelivery($this->services, $this->shop, array_replace_recursive(['refund' => ['export' => true]], $package), null,
        function ($order) { $this->settled[] = $order->localId; });
    $this->invoice = fn (string $trigger = 'on_order', array $package = []) => azohoInvoices($this->services, $this->shop, $package)['exporter']->export($this->shop->orders['813'], $this->connection, $trigger);
    // An order change as aFina's adapter publishes it: the event and the journal row with both states.
    $this->change = function (?int $before, int $after, array $order = [], string $type = 'OrderUpdated', bool $known = true): IntegrationEvent {
        $event = azohoOrderEvent($type);
        $this->shop->orders['813'] = azohoSimpleOrder($order + ['status' => $after]);
        $revision = DB::table('afina_source_journal')->count() + 1;
        !$known ?: DB::table('afina_source_journal')->insert(['source' => 'scommerce', 'environment' => 'live', 'aggregate_key' => 'order:813', 'revision' => $revision,
            'mutation_key' => "scommerce:live:order:813:{$revision}", 'event_id' => $event->event_id, 'fingerprint' => 'f' . $revision,
            'before' => $before === null ? null : json_encode(['status' => $before]), 'after' => json_encode(['status' => $after])]);

        return $event;
    };
    // Every way an order gets its invoice; each call is one more delivery of the same event.
    $this->exports = function (string $path, array $package = []): Closure {
        $events = ['order' => azohoOrderEvent('OrderCreated'), 'payment' => azohoCapture()];
        $package = array_replace_recursive(['invoice' => ['trigger' => $path === 'order' ? 'on_order' : 'on_payment']], $package);

        return fn () => $path === 'manual' ? ($this->invoice)('manual') : ($this->delivery)($package)->{$path}($this->connection->id(), $events[$path]);
    };
    $this->cancel = fn (array $order = []) => ($this->change)(3, 9, $order);
    $this->run = fn (IntegrationEvent $event, array $package = []): DeliveryOutcome => ($this->delivery)($package)->order($this->connection->id(), $event);
    $this->voids = fn (): int => count(array_filter($this->fake->calls('POST'), fn ($call) => str_ends_with($call->path, '/status/void')));
    $this->creates = fn (): int => count(array_filter($this->fake->calls('POST'), fn ($call) => $call->path === '/books/v3/invoices'));
    $this->remote = fn (): array => array_values($this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'])[0];
    $this->edit = function (array $values): void {
        $invoices = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'];
        $id = array_key_first($invoices);
        $invoices[$id] = $values + $invoices[$id];
    };
    $this->refund = fn (?IntegrationEvent $event = null): DeliveryOutcome => ($this->delivery)()->refund($this->connection->id(), $event ?? azohoRefund());
    $this->paid = function (int $minor): void {
        ($this->invoice)();
        ($this->delivery)()->payment($this->connection->id(), azohoCapture(['813'], ['amount_minor' => $minor, 'allocations' => [['commerce_source' => 'scommerce', 'order_local_id' => '813', 'amount_minor' => $minor]]]));
    };
    $this->credits = fn (): array => $this->fake->records('creditnotes');
    // Steps in once, before Zoho gets the next such request or right after it answered one.
    $this->meanwhile = function (string $when, string $method, string $path, Closure $step): void {
        $state = 'waiting';
        $run = function () use (&$state, $step): void { $state = 'done'; $step(); };
        $this->http->globalRequestMiddleware(function ($request) use (&$state, $when, $method, $path, $run) {
            if ($state === 'waiting' && $request->getMethod() === $method && fnmatch($path, $request->getUri()->getPath())) {
                $when === 'before' ? $run() : $state = 'asked';
            }

            return $request;
        });
        $this->http->globalResponseMiddleware(function ($response) use (&$state, $run) {
            $state !== 'asked' || $run();

            return $response;
        });
    };
    $this->document = fn () => (new DocumentQueries())->findByExternal('zoho', $this->connection->id(), 'live', (string) ($this->remote)()['invoice_id']);
});

it('voids the unpaid invoice of a cancelled order once, in Zoho and in aFina', function (string $trigger, string $status) {
    ($this->invoice)($trigger);
    expect(($this->remote)()['status'])->toBe($status);
    $event = ($this->cancel)();
    $outcomes = [($this->run)($event), ($this->run)($event)];
    $cancelled = array_filter((new DocumentQueries())->history(($this->document)()->id), fn ($report) => $report->status === DocumentStatus::CANCELLED);

    expect([$outcomes[0]->kind, $outcomes[0]->receipt['cancelled'], $outcomes[0]->receipt['status']])->toBe([DeliveryOutcome::SUCCEEDED, 'void', 'void'])
        ->and($outcomes[1]->receipt)->toBe($outcomes[0]->receipt)
        ->and(($this->voids)())->toBe(1)
        ->and(($this->remote)()['status'])->toBe('void')
        ->and(($this->document)()->status())->toBe(DocumentStatus::CANCELLED)
        ->and($cancelled)->toHaveCount(1);
})->with(['a draft' => ['manual', 'draft'], 'a sent one' => ['on_order', 'sent']]);

it('acts only on the event that cancelled the order', function (?int $before, int $after, string $type) {
    ($this->invoice)();
    $event = ($this->change)($before, $after, ['status' => 9], $type);

    expect(($this->run)($event)->receipt)->toBe(['skipped' => InvoiceExporter::SKIPPED_STATUS, 'order' => '813'])
        ->and(($this->voids)())->toBe(0);
})->with([
    'an old cancelled order was edited' => [9, 9, 'OrderUpdated'],
    'a change before the cancellation, delivered late' => [1, 3, 'OrderUpdated'],
    'the creation, delivered late' => [null, 1, 'OrderCreated'],
]);

it('asks a person when nothing tells that the event cancelled the order', function (string $type, bool $known) {
    ($this->invoice)();
    $event = ($this->change)(null, 9, [], $type, $known);
    $outcome = ($this->run)($event);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_CANCEL_UNCONFIRMED'])
        ->and(($this->voids)())->toBe(0);

    ($this->edit)(['status' => 'void', 'balance' => 0.0]);
    expect(($this->run)($event)->receipt['cancelled'])->toBe('void')
        ->and(($this->voids)())->toBe(0);
})->with(['aFina sees the order for the first time' => ['OrderCreated', true], 'another order source' => ['OrderUpdated', false]]);

it('reads the statuses aFina keeps of its order events', function () {
    $ingest = new OrderIngest(new OutboxPublisher(new SubscriptionRegistry(), 'eu'));
    $row = ['id' => 813, 'cost' => '123.00', 'currency' => 'EUR', 'payment_status' => 0, 'created_at' => '2026-12-07 10:00:00', 'updated_at' => '2026-12-07 10:00:00'];
    $of = fn ($event) => array_intersect_key((array) (new JournalOrderStatusHistory())->change($event), ['before' => 1, 'after' => 1]);
    $statuses = fn (int $status) => $of($ingest->ingest(['status' => $status] + $row)->record->event);

    expect($statuses(3))->toBe(['before' => null, 'after' => 3])
        ->and($statuses(9))->toBe(['before' => 3, 'after' => 9])
        ->and($statuses(2))->toBe(['before' => 9, 'after' => 2])
        ->and($of(azohoOrderEvent()))->toBe(['before' => null, 'after' => null]);
});

it('voids nothing once the order is deleted, also one whose cancellation was parked', function (string $type) {
    ($this->invoice)();
    $event = ($this->change)(3, 9, [], $type);
    expect(($this->run)($event, ['cancel' => ['unpaid' => 'manual']])->kind)->toBe(DeliveryOutcome::PARKED);

    $this->shop->orders['813'] = azohoSimpleOrder(['status' => 9, 'deleted' => true]);

    expect(($this->run)($event)->receipt['skipped'])->toBeIn([InvoiceExporter::SKIPPED_STATUS, 'trigger'])
        ->and(($this->run)($event)->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->voids)())->toBe(0)
        ->and(($this->remote)()['status'])->toBe('sent');
})->with(['OrderUpdated', 'OrderCreated']);

it('leaves deleted and failed orders, imported ones and those without an invoice alone', function () {
    expect(($this->run)(($this->cancel)())->receipt)->toBe(['skipped' => 'no_invoice', 'order' => '813']);

    $this->shop->orders['813'] = azohoSimpleOrder();
    ($this->invoice)();

    foreach ([0, 13] as $status) {
        expect(($this->run)(($this->change)(3, $status, ['deleted' => $status === 0]))->receipt['skipped'])->toBe(InvoiceExporter::SKIPPED_STATUS);
    }

    ($this->cancel)();
    expect(($this->run)(azohoOrderEvent('OrderCreated', '813', ['backfill' => true]))->receipt)->toBe(['skipped' => 'backfill'])
        ->and(($this->invoice)()['skipped'])->toBe(InvoiceExporter::SKIPPED_STATUS)
        ->and(($this->voids)())->toBe(0);
});

it('never voids an invoice with payments or credits, by what Zoho says and not by what is stored', function (array $remote) {
    ($this->invoice)();
    ($this->edit)($remote);
    $outcome = ($this->run)(($this->cancel)());

    expect(DB::table('azoho_documents')->value('total'))->not->toBeNull()
        ->and([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_CANCEL_WITH_PAYMENTS'])
        ->and(array_map(fn ($s) => $s->toArray(), $outcome->wakeOn))->toContain(['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => '813'])
        ->and(($this->voids)())->toBe(0);
})->with([
    'paid' => [['status' => 'paid', 'payment_made' => 123.0, 'balance' => 0.0]],
    'partly paid' => [['status' => 'partially_paid', 'payment_made' => 1.0, 'balance' => 122.0]],
    'credited in part' => [['status' => 'sent', 'credits_applied' => 1.0, 'balance' => 122.0]],
    'overdue and partly paid' => [['status' => 'overdue', 'balance' => 122.0]],
    'a draft with a payment' => [['status' => 'draft', 'payment_made' => 1.0]],
    'no balance told' => [['status' => 'sent', 'balance' => null]],
]);

it('does not void an invoice whose money the shop has and Zoho has not', function (int $paymentStatus) {
    ($this->invoice)();
    $outcome = ($this->run)(($this->cancel)(['paymentStatus' => $paymentStatus]), ['payments' => ['export' => false]]);

    expect($outcome->code)->toBe('AZOHO_POLICY_CANCEL_WITH_PAYMENTS')->and(($this->voids)())->toBe(0);
})->with([2, 3, 5, 6, 7, 8]);

it('voids the other unpaid statuses of Zoho and no unknown one', function (string $status, string $code) {
    ($this->invoice)();
    ($this->edit)(['status' => $status]);

    expect(($this->run)(($this->cancel)())->code)->toBe($code)
        ->and(($this->voids)())->toBe($code === '' ? 1 : 0);
})->with([['viewed', ''], ['overdue', ''], ['unpaid', ''], ['pending_approval', 'AZOHO_POLICY_CANCEL_INVOICE_STATUS'], ['', 'AZOHO_POLICY_CANCEL_INVOICE_STATUS']]);

it('closes the cancellation of a paid order once its credit note is settled, not when it is only recorded', function () {
    $refund = fn () => ($this->delivery)()->refund($this->connection->id(), azohoRefund());
    ($this->delivery)()->payment($this->connection->id(), azohoCapture());
    $event = ($this->cancel)(['paymentStatus' => 6]);
    expect(($this->run)($event)->code)->toBe('AZOHO_POLICY_CANCEL_WITH_PAYMENTS');

    // The credit note is in Zoho and in aFina's documents, its refund is not done yet.
    $this->fake->inject(Fault::timeout(), 'POST', '/books/v3/creditnotes/*/refunds');
    expect($refund()->kind)->toBe(DeliveryOutcome::RETRY)
        ->and($this->fake->records('creditnotes'))->toHaveCount(1)
        ->and(($this->run)($event)->code)->toBe('AZOHO_POLICY_CANCEL_WITH_PAYMENTS')
        ->and($this->settled)->toBe([]);

    expect($refund()->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($this->settled)->toBe(['813'])
        ->and(($this->run)($event)->receipt['cancelled'])->toBe('credit_note')
        ->and(($this->document)()->status())->toBe(DocumentStatus::ISSUED)
        ->and(($this->voids)())->toBe(0);

    // Voided in Zoho since: it no longer covers the invoice.
    $notes = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['creditnotes'];
    $notes[array_key_first($notes)]['status'] = 'void';
    expect(($this->run)($event)->code)->toBe('AZOHO_POLICY_CANCEL_WITH_PAYMENTS');
});

it('waits while the credit note of a partly paid invoice is on the way', function (string $path, Fault $fault) {
    ($this->paid)(5000);
    $refund = fn () => ($this->refund)(azohoRefund(5000));
    $event = ($this->cancel)(['paymentStatus' => 6]);
    $this->fake->inject($fault, 'POST', $path);
    expect($refund()->kind)->toBe(DeliveryOutcome::RETRY);
    $outcome = ($this->run)($event);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_CANCEL_WITH_PAYMENTS'])
        ->and(($this->voids)())->toBe(0)
        ->and($refund()->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->run)($event)->receipt['cancelled'])->toBe('credit_note')
        ->and(($this->voids)())->toBe(0);
})->with([
    'its create lost the answer' => ['/books/v3/creditnotes', Fault::timeoutAfterWrite()],
    'it is not applied yet' => ['/books/v3/creditnotes/*/invoices', Fault::timeout()],
]);

it('holds a refund back while the invoice is being voided, and lets it look again by itself', function () {
    ($this->invoice)();
    $refunds = [];
    ($this->meanwhile)('before', 'POST', AZOHO_VOID, function () use (&$refunds) { $refunds[] = ($this->refund)(); });
    $cancelled = ($this->run)(($this->cancel)());

    expect($refunds)->toHaveCount(1)
        ->and([$refunds[0]->kind, $refunds[0]->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_REFUND_INVOICE_VOIDING'])
        ->and($refunds[0]->wakeAt?->format('H:i:s'))->toBe('10:01:00')
        ->and($refunds[0]->until)->toBeNull()
        ->and($cancelled->receipt['cancelled'])->toBe('void')
        ->and(($this->refund)()->code)->toBe('AZOHO_POLICY_REFUND_ON_VOID')
        ->and($this->fake->calls('POST', '/books/v3/creditnotes'))->toBe([]);
});

it('sends no credit note for an invoice that was voided after the refund read it', function () {
    ($this->invoice)();
    $event = ($this->cancel)();
    $cancelled = null;
    ($this->meanwhile)('after', 'GET', '/books/v3/invoices/*', function () use (&$cancelled, $event) { $cancelled = ($this->run)($event); });

    expect(($this->refund)()->code)->toBe('AZOHO_REFUND_INVOICE_VOIDING')
        ->and($cancelled->receipt['cancelled'])->toBe('void')
        ->and(($this->refund)()->code)->toBe('AZOHO_POLICY_REFUND_ON_VOID')
        ->and($this->fake->calls('POST', '/books/v3/creditnotes'))->toBe([]);
});

it('sends no void once a refund kept its amount after the checks of the cancellation', function (?Fault $fault, string $refunded, string $cancelled) {
    ($this->invoice)();
    $fault === null || $this->fake->inject($fault, 'POST', '/books/v3/creditnotes');
    $refund = null;
    // The lookup of the void's operation is the first thing after the checks.
    DB::connection()->setEventDispatcher(new Illuminate\Events\Dispatcher());
    DB::listen(function ($query) use (&$refund) {
        if ($refund === null && str_contains($query->sql, 'afina_operations') && str_contains((string) json_encode($query->bindings), 'invoice.void')) {
            $refund = false;
            ($this->delivery)()->payment($this->connection->id(), azohoCapture());
            $refund = ($this->refund)();
        }
    });
    $event = ($this->cancel)();
    $outcome = ($this->run)($event);

    expect($refund->kind)->toBe($refunded)
        ->and([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_CANCEL_WITH_PAYMENTS'])
        ->and(($this->voids)())->toBe(0)
        ->and(($this->run)($event)->receipt['cancelled'] ?? null)->toBe($cancelled ?: null)
        ->and(($this->refund)()->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->run)($event)->receipt['cancelled'])->toBe('credit_note')
        ->and(($this->voids)())->toBe(0);
})->with([
    'the credit note is settled' => [null, DeliveryOutcome::SUCCEEDED, 'credit_note'],
    'its answer is lost' => [Fault::timeoutAfterWrite(), DeliveryOutcome::RETRY, ''],
]);

it('lets refunds go on at once when Zoho refused the void', function (Fault $fault, int $pause) {
    ($this->invoice)();
    $this->fake->inject($fault, 'POST', AZOHO_VOID);

    expect(($this->run)(($this->cancel)())->kind)->not->toBe(DeliveryOutcome::SUCCEEDED);
    $this->fake->advance($pause);
    ($this->delivery)()->payment($this->connection->id(), azohoCapture());
    expect(($this->refund)()->kind)->toBe(DeliveryOutcome::SUCCEEDED);
})->with(['refused' => [Fault::invalidJson(400), 0], 'over the rate limit' => [Fault::rateLimited(), 61]]);

it('holds refunds back after a void without an answer, but never for good', function (bool $crash) {
    ($this->invoice)();
    $event = ($this->cancel)();
    $crash ? ($this->meanwhile)('before', 'POST', AZOHO_VOID, fn () => throw new RuntimeException('killed')) : $this->fake->inject(Fault::timeout(), 'POST', AZOHO_VOID);
    expect(($this->run)($event)->kind)->toBe(DeliveryOutcome::RETRY);

    // The other writers of the stored invoice, and a later void that Zoho refuses, leave the hold alone.
    ($this->invoice)('manual');
    ['documents' => $documents, 'exporter' => $exporter] = azohoInvoices($this->services, $this->shop);
    $row = DB::table('azoho_documents')->where('doc_type', 'invoice')->first();
    $documents->status($row, 'sent', '123');
    $documents->store($this->connection, $this->shop->orders['813'], $exporter->reference($this->shop->orders['813'], $this->connection),
        ['zoho_id' => $row->zoho_id, 'number' => $row->zoho_number, 'status' => 'sent', 'total' => '123', 'balance' => '123'], '123', '0.01');
    $this->fake->advance(300)->inject(Fault::invalidJson(400), 'POST', AZOHO_VOID);
    expect(($this->run)($event)->code)->toBe('AZOHO_POLICY_CANCEL_REFUSED')
        ->and(($this->refund)()->code)->toBe('AZOHO_REFUND_INVOICE_VOIDING');

    // Nobody runs the cancellation again: it was ignored or has expired.
    $this->fake->advance(301);
    ($this->delivery)()->payment($this->connection->id(), azohoCapture());
    expect(($this->refund)()->kind)->toBe(DeliveryOutcome::SUCCEEDED);
})->with(['lost' => false, 'crashed' => true]);

it('looks again in time when another order of the refund waits longer', function () {
    ($this->invoice)();
    $this->shop->orders['814'] = azohoSimpleOrder(['localId' => '814']);
    $this->fake->inject(Fault::timeout(), 'POST', AZOHO_VOID);
    ($this->run)(($this->cancel)());
    $share = fn (string $id) => ['commerce_source' => 'scommerce', 'order_local_id' => $id, 'amount_minor' => 12300];
    $outcome = ($this->refund)(azohoRefund(24600, ['allocations' => [$share('814'), $share('813')]]));

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_REFUND_INVOICE_MISSING'])
        ->and($outcome->wakeAt?->format('H:i:s'))->toBe('10:01:00');
});

it('parks when the reference of a credit note is gone', function () {
    ($this->paid)(12300);
    ($this->delivery)()->refund($this->connection->id(), azohoRefund());
    DB::table('afina_external_refs')->where('entity_type', 'zoho.books.creditnote')->delete();

    expect(($this->run)(($this->cancel)())->code)->toBe('AZOHO_POLICY_CANCEL_WITH_PAYMENTS');
});

it('closes with credits made by hand only when they cover the invoice', function (float $credits, string $code) {
    ($this->invoice)();
    ($this->edit)(['credits_applied' => $credits, 'payment_made' => 123 - $credits, 'balance' => 0.0, 'status' => 'paid']);
    $outcome = ($this->run)(($this->cancel)());

    expect([$outcome->code, $outcome->receipt['cancelled'] ?? null])->toBe([$code, $code === '' ? 'credit_note' : null]);
})->with([[123.0, ''], [122.0, 'AZOHO_POLICY_CANCEL_WITH_PAYMENTS']]);

it('closes by a refund before the cancellation only when it was for the whole invoice', function (int $minor, string $code) {
    ($this->paid)(12300);
    $this->shop->orders['813'] = azohoSimpleOrder();
    $refunded = ($this->delivery)()->refund($this->connection->id(), azohoRefund($minor, $minor === 12300 ? [] : ['lines' => [['line_key' => 'l1', 'amount_minor' => $minor, 'quantity' => '1']]]));

    $outcome = ($this->run)(($this->cancel)());

    expect($refunded->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and([$outcome->code, $outcome->receipt['cancelled'] ?? null])->toBe([$code, $code === '' ? 'credit_note' : null]);
})->with(['all of it' => [12300, ''], 'a part' => [10000, 'AZOHO_POLICY_CANCEL_WITH_PAYMENTS']]);

it('does not close by a voided credit note opened again in Zoho, which aFina holds as cancelled', function () {
    if (!method_exists(\Elcreator\aFina\Documents\Corrections\CorrectionLedger::class, 'withdraw')) {
        $this->markTestSkipped('This aFina cannot withdraw a correction (ACC-12w).');
    }

    ($this->paid)(12300);
    $this->shop->orders['813'] = azohoSimpleOrder();
    $creditNote = ($this->delivery)()->refund($this->connection->id(), azohoRefund())->receipt['creditnote_id'];
    $notes = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['creditnotes'];
    $status = $notes[$creditNote]['status'];
    $notes[$creditNote]['status'] = 'void';
    // aZoho sees it voided: cancelled in aFina's documents and withdrawn from its correction ledger.
    $invoiceId = (string) DB::table('azoho_documents')->where('doc_type', 'invoice')->value('zoho_id');
    azohoRefunds($this->services, $this->shop, ['refund' => ['export' => true]])['refunds']->credited($this->connection, $invoiceId, $this->fake->record('invoices', $invoiceId));
    $notes[$creditNote]['status'] = $status;

    $outcome = ($this->run)(($this->cancel)());

    expect((new DocumentQueries())->findByExternal('zoho', $this->connection->id(), $this->connection->environment(), $creditNote)->status())->toBe(DocumentStatus::CANCELLED)
        ->and($outcome->kind)->toBe(DeliveryOutcome::PARKED)
        ->and($outcome->code)->toBe('AZOHO_POLICY_CREDITS_UNCLEAR')
        ->and(($this->voids)())->toBe(0);
});

it('ends by itself once a partly paid order was refunded after its cancellation', function () {
    ($this->paid)(5000);
    $event = ($this->cancel)(['paymentStatus' => 2]);
    expect(($this->run)($event)->code)->toBe('AZOHO_POLICY_CANCEL_WITH_PAYMENTS')
        ->and(($this->refund)(azohoRefund(5000))->code)->toBe('AZOHO_POLICY_REFUND_UNPAID')
        ->and(($this->credits)())->toBe([]);

    // The shop knows of the refund a moment later.
    $this->shop->orders['813'] = azohoSimpleOrder(['status' => 9, 'paymentStatus' => 6]);
    expect(($this->refund)(azohoRefund(5000))->receipt)->toMatchArray(['amount' => '123.00', 'applied' => '73.00', 'refunded' => '50.00'])
        ->and($this->settled)->toBe(['813'])
        ->and(($this->run)($event)->receipt['cancelled'])->toBe('credit_note')
        ->and(($this->credits)())->toHaveCount(1)
        ->and(($this->voids)())->toBe(0);
    // One credit note: what it gave back and what it applied to the invoice.
    $invoiceId = (string) DB::table('azoho_documents')->where('doc_type', 'invoice')->value('zoho_id');
    $original = (new DocumentQueries())->findByExternal('zoho', $this->connection->id(), $this->connection->environment(), $invoiceId)->id;
    [$correction] = (new Elcreator\aFina\Documents\Corrections\CorrectionQueries())->position($original)->corrections;

    if (defined(\Elcreator\aFina\Documents\Corrections\Settlement::class . '::APPLIED')) {
        expect(array_map(fn ($s) => [$s->kind, $s->amountMinor], $correction->settlements))->toBe([['applied', 7300]]);
    }
});

/** Two pieces at 50.00 and shipping of 23.00; one piece was paid and refunded before the order was cancelled. */
function azohoRefundedBefore(object $t, array $refund = ['lines' => [['line_key' => 'l1', 'amount_minor' => 5000, 'quantity' => '1']]]): void
{
    $order = ['lines' => [azohoLine(['quantity' => '2', 'unitPrice' => new Money(5000, 'EUR')])]];
    $t->shop->orders['813'] = azohoSimpleOrder($order);
    ($t->paid)(5000);
    expect(($t->refund)(azohoRefund(5000, $refund))->receipt)->toMatchArray(['amount' => '50.00', 'applied' => null, 'refunded' => '50.00']);
}

it('credits only the unpaid rest of an invoice refunded before the cancellation, once', function (?Closure $interrupt, string $first) {
    azohoRefundedBefore($this);
    $event = ($this->cancel)(['paymentStatus' => 6]);
    $interrupt === null ?: $interrupt($this->fake);
    expect(($this->run)($event)->kind)->toBe($first);

    foreach (range(1, 2) as $_) {
        $outcome = ($this->run)($event);
    }

    [, $rest] = ($this->credits)();

    expect($outcome->receipt['cancelled'])->toBe('credit_note')
        ->and(($this->credits)())->toHaveCount(2)
        ->and($rest)->toMatchArray(['total' => 73.0, 'balance' => 0.0, 'status' => 'closed', 'date' => substr($event->occurred_at, 0, 10)])
        ->and(array_map(fn ($line) => [$line['name'], $line['quantity'], $line['rate']], $rest['line_items']))->toEqual([['Water filter RO 500', 1.0, 50.0], ['Shipping', 1.0, 23.0]])
        ->and(($this->remote)())->toMatchArray(['balance' => 0.0, 'credits_applied' => 73.0, 'payment_made' => 50.0])
        ->and($this->fake->records('creditnote_refunds'))->toHaveCount(1)
        ->and(DB::table('azoho_documents')->where('doc_type', 'credit_note')->pluck('status')->all())->toBe(['closed', 'closed'])
        ->and(($this->voids)())->toBe(0);

    // aFina's correction ledger holds both, the rest as the cancellation's, whatever was interrupted on the way.
    $invoiceId = (string) DB::table('azoho_documents')->where('doc_type', 'invoice')->value('zoho_id');
    $original = (new Elcreator\aFina\Documents\DocumentQueries())->findByExternal('zoho', $this->connection->id(), $this->connection->environment(), $invoiceId)->id;
    $position = (new Elcreator\aFina\Documents\Corrections\CorrectionQueries())->position($original);

    expect(array_map(fn ($c) => [$c->status, $c->reasonCode, $c->netMinor], $position->corrections))->toBe([['issued', 'refund', -5000], ['issued', 'cancel', -7300]])
        ->and($position->remainingMinor)->toBe(0);

    // What the rest applied to its own invoice settles it, with no money moved and nothing left to settle.
    if (defined(\Elcreator\aFina\Documents\Corrections\Settlement::class . '::APPLIED')) {
        expect(array_map(fn ($s) => [$s->kind, $s->ref, $s->amountMinor], $position->corrections[1]->settlements))->toBe([['applied', $original, 7300]])
            ->and($position->corrections[1]->outstandingMinor())->toBe(0);
    }

    // The same order cancelled again gets no other credit note.
    expect(($this->run)(($this->cancel)())->receipt['cancelled'])->toBe('credit_note')->and(($this->credits)())->toHaveCount(2);
})->with([
    'at once' => [null, DeliveryOutcome::SUCCEEDED],
    'its create never reached Zoho' => [fn ($fake) => $fake->inject(Fault::timeout(), 'POST', '/books/v3/creditnotes'), DeliveryOutcome::RETRY],
    'the answer of its create is lost' => [fn ($fake) => $fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/creditnotes'), DeliveryOutcome::RETRY],
    'its application never reached Zoho' => [fn ($fake) => $fake->inject(Fault::timeout(), 'POST', '/books/v3/creditnotes/*/invoices'), DeliveryOutcome::RETRY],
    'the answer of its application is lost' => [fn ($fake) => $fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/creditnotes/*/invoices'), DeliveryOutcome::RETRY],
]);

it('settles the rest applied to the invoice of a cancelled order for what aFina shows still open on it, never as cash', function () {
    if (!defined(\Elcreator\aFina\Documents\Corrections\Settlement::class . '::APPLIED')) {
        $this->markTestSkipped('This aFina cannot settle a credit applied to the corrected invoice (ACC-12s).');
    }

    $this->shop->orders['813'] = azohoSimpleOrder(['lines' => [azohoLine(['quantity' => '2', 'unitPrice' => new Money(5000, 'EUR')])]]);
    ($this->paid)(5000);
    // aFina holds the payment of 50.00 and its refund, so 73.00 of the invoice is open there.
    $link = DB::table('afina_document_links')->where('type', 'order')->first();
    $payment = DB::table('afina_payments')->insertGetId(['uuid' => 'a1b2c3d4-0000-4000-8000-000000000001', 'connection_id' => $this->connection->id(), 'provider' => 'stripe',
        'environment' => $this->connection->environment(), 'commerce_source' => $link->source, 'order_local_type' => $link->local_type, 'order_local_id' => $link->target_id,
        'context' => '{}', 'create_operation_key' => 'test-payment-1', 'amount_minor' => 5000, 'currency' => 'EUR', 'ledger_kind' => 'final', 'status' => 'refunded',
        'captured_minor' => 5000, 'refunded_minor' => 5000, 'created_at' => '2026-12-10 10:00:00', 'updated_at' => '2026-12-10 10:00:00']);
    $refundId = 'b1c2d3e4-0000-4000-8000-000000000001';
    DB::table('afina_refunds')->insert(['uuid' => $refundId, 'payment_id' => $payment, 'parent_fact_id' => 'f0c1d2e3-0000-4000-8000-000000000001', 'amount_minor' => 5000,
        'currency' => 'EUR', 'status' => 'confirmed', 'created_at' => '2026-12-11 23:30:00', 'updated_at' => '2026-12-11 23:30:00']);
    ($this->refund)(azohoRefund(5000, ['refund_id' => $refundId, 'lines' => [['line_key' => 'l1', 'amount_minor' => 5000, 'quantity' => '1']]]));
    $outcome = ($this->run)(($this->cancel)(['paymentStatus' => 6]));
    $invoiceId = (string) DB::table('azoho_documents')->where('doc_type', 'invoice')->value('zoho_id');
    $original = (new DocumentQueries())->findByExternal('zoho', $this->connection->id(), $this->connection->environment(), $invoiceId)->id;
    [$refunded, $rest] = (new Elcreator\aFina\Documents\Corrections\CorrectionQueries())->position($original)->corrections;
    $settlements = fn ($c) => array_map(fn ($s) => [$s->kind, $s->ref, $s->amountMinor], $c->settlements);

    expect($outcome->receipt['cancelled'])->toBe('credit_note')
        ->and($settlements($refunded))->toBe([['refund', $refundId, 5000]])
        ->and($settlements($rest))->toBe([['applied', $original, 7300]])
        ->and([$refunded->outstandingMinor(), $rest->outstandingMinor()])->toBe([0, 0]);
});

it('leaves the unpaid rest of a cancelled order to a person when it is not certain', function (Closure $change, array $order, array $package, bool $known, string $why) {
    azohoRefundedBefore($this);
    $change($this);
    $event = ($this->change)(3, 9, $order + ['paymentStatus' => 6], known: $known);
    $outcome = ($this->run)($event, $package);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_CANCEL_WITH_PAYMENTS'])
        ->and($outcome->error)->toContain($why)
        ->and(($this->credits)())->toHaveCount(1)
        ->and(($this->voids)())->toBe(0);
})->with([
    'refunds are not exported' => [fn () => null, [], ['refund' => ['export' => false]], true, 'has payments or credits'],
    'nothing tells that it was cancelled now' => [fn () => null, [], [], false, 'has payments or credits'],
    'money is left on the invoice' => [fn ($t) => ($t->edit)(['payment_made' => 60.0, 'balance' => 63.0]), [], [], true, 'money is left on it'],
    'credits were made by hand' => [fn ($t) => ($t->edit)(['credits_applied' => 10.0, 'balance' => 63.0]), [], [], true, 'credits made by hand'],
    'a part was written off' => [fn ($t) => ($t->edit)(['balance' => 63.0]), [], [], true, 'What is left to pay'],
    'the shop has it as paid' => [fn () => null, ['paymentStatus' => 3], [], true, 'The shop received money'],
    'the shop kept some of the money' => [fn () => azohoShopPayment(5000, 4999), ['paymentStatus' => 7], [], true, 'keeps some of it'],
    'the lines of the invoice were changed' => [function ($t) {
        $lines = ($t->remote)()['line_items'];
        $lines[0]['rate'] = 51.0;
        ($t->edit)(['line_items' => $lines]);
    }, [], [], true, 'names no lines'],
]);

it('credits the unpaid rest without a payment of the shop only when its status tells that all money was returned', function (int $status, bool $credited) {
    azohoRefundedBefore($this);
    $outcome = ($this->run)(($this->cancel)(['paymentStatus' => $status]));

    expect([$outcome->code, $outcome->receipt['cancelled'] ?? null])->toBe($credited ? ['', 'credit_note'] : ['AZOHO_POLICY_CANCEL_WITH_PAYMENTS', null])
        ->and(($this->credits)())->toHaveCount($credited ? 2 : 1);
    $credited ?: expect($outcome->error)->toContain('The shop received money');
})->with(array_map(static fn (int $status) => [$status, $status === 6], [...range(0, 13), 99]));

it('asks before the unpaid rest is credited when the payments agree that all was returned and the status of the order does not', function (int $status) {
    azohoRefundedBefore($this);
    azohoShopPayment(5000, 5000);
    $event = ($this->cancel)(['paymentStatus' => $status]);
    $outcome = ($this->run)($event);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_CANCEL_WITH_PAYMENTS'])
        ->and($outcome->error)->toContain('does not have the order as refunded')
        ->and(($this->credits)())->toHaveCount(1);

    // The person set the order to refunded.
    $this->shop->orders['813'] = azohoSimpleOrder(['status' => 9, 'paymentStatus' => 6]);
    expect(($this->run)($event)->receipt['cancelled'])->toBe('credit_note')->and(($this->credits)())->toHaveCount(2);
})->with([2, 5, 7]);

it('credits no unpaid rest without a person when `cancel.unpaid` is `manual`', function () {
    $package = ['cancel' => ['unpaid' => 'manual']];
    azohoRefundedBefore($this);
    $event = ($this->cancel)(['paymentStatus' => 6]);

    foreach (range(1, 2) as $_) {
        $outcome = ($this->run)($event, $package);
        expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_CANCEL_MANUAL'])->and(($this->credits)())->toHaveCount(1);
    }

    // The accountant credits the rest by hand.
    ($this->edit)(['credits_applied' => 73.0, 'balance' => 0.0]);
    expect(($this->run)($event, $package)->receipt['cancelled'])->toBe('credit_note')->and(($this->credits)())->toHaveCount(1);
});

it('records a refund after the cancellation without the unpaid rest when a person decides on that', function (array $package, int $status, string $code) {
    $this->shop->orders['813'] = azohoSimpleOrder(['lines' => [azohoLine(['quantity' => '2', 'unitPrice' => new Money(5000, 'EUR')])]]);
    ($this->paid)(5000);
    azohoShopPayment(5000, 5000);
    $event = ($this->cancel)(['paymentStatus' => $status, 'lines' => [azohoLine(['quantity' => '2', 'unitPrice' => new Money(5000, 'EUR')])]]);
    $refund = azohoRefund(5000, ['lines' => [['line_key' => 'l1', 'amount_minor' => 5000, 'quantity' => '1']]]);

    expect(($this->delivery)($package)->refund($this->connection->id(), $refund)->receipt)->toMatchArray(['amount' => '50.00', 'applied' => null, 'refunded' => '50.00'])
        ->and(($this->run)($event, $package)->code)->toBe($code)
        ->and(array_column(($this->credits)(), 'total'))->toEqual([50.0]);
})->with([
    'left to the accountant' => [['cancel' => ['unpaid' => 'manual']], 6, 'AZOHO_POLICY_CANCEL_MANUAL'],
    'the shop has the order as partly refunded' => [[], 7, 'AZOHO_POLICY_CANCEL_WITH_PAYMENTS'],
]);

it('credits the unpaid rest whatever was paid for a record of another type with the same id', function () {
    azohoRefundedBefore($this);
    azohoShopPayment(5000, 5000);
    azohoShopPayment(7300, 0, 'subscription');

    expect(($this->run)(($this->cancel)(['paymentStatus' => 6]))->receipt['cancelled'] ?? null)->toBe('credit_note');
});

it('leaves the unpaid rest to a person when the payment that was kept is behind a full page of failed attempts', function () {
    azohoRefundedBefore($this);
    azohoShopPayment(5000, 4999);
    $failed = array_map(static fn (int $i) => ['uuid' => IntegrationEvent::newId(), 'connection_id' => 'shop', 'provider' => 'stripe', 'environment' => 'live', 'commerce_source' => 'scommerce',
        'order_local_type' => 'order', 'order_local_id' => '813', 'context' => '{}', 'amount_minor' => 7300, 'currency' => 'EUR', 'ledger_kind' => 'final', 'status' => 'failed',
        'create_operation_key' => "failed-{$i}"], range(1, PaymentQueries::MAX_LIMIT));

    foreach (array_chunk($failed, 40) as $rows) {
        DB::table('afina_payments')->insert($rows);
    }

    $outcome = ($this->run)(($this->cancel)(['paymentStatus' => 6]));

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_CANCEL_WITH_PAYMENTS'])
        ->and($outcome->error)->toContain('keeps some of it')
        ->and(($this->credits)())->toHaveCount(1);
});

it('credits the unpaid rest as one line when refunds without lines are', function () {
    $package = ['refund' => ['partial_mode' => 'single_line']];
    azohoMapping(Elcreator\aZoho\Mappings\MappingDomains::ACCOUNT, 'refund_line', azohoRefundItem($this->services, $this->connection), $this->connection->id());
    ($this->paid)(5000);
    expect(($this->delivery)($package)->refund($this->connection->id(), azohoRefund(5000))->receipt)->toMatchArray(['amount' => '50.00', 'refunded' => '50.00'])
        ->and(($this->run)(($this->cancel)(['paymentStatus' => 6]), $package)->receipt['cancelled'])->toBe('credit_note')
        ->and(array_map(fn ($note) => [$note['total'], count($note['line_items'])], ($this->credits)()))->toEqual([[50.0, 1], [73.0, 1]]);
});

it('credits no rest of an order taken back meanwhile', function () {
    azohoRefundedBefore($this);
    $event = ($this->cancel)(['paymentStatus' => 6]);
    $reads = 0;
    $this->shop->onRead = function ($shop) use (&$reads): void {
        // The first read is the one of the delivery.
        ++$reads === 1 || $shop->orders['813'] = azohoSimpleOrder();
    };

    expect(($this->run)($event)->kind)->toBe(DeliveryOutcome::PARKED)->and(($this->credits)())->toHaveCount(1);
});

it('leaves the invoice to the accountant when told so, and closes when it is void', function (string $trigger, string $key) {
    ($this->invoice)($trigger);
    $package = ['cancel' => [$key => 'manual']];
    $event = ($this->cancel)();

    expect([($this->run)($event, $package)->kind, ($this->run)($event, $package)->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_CANCEL_MANUAL'])
        ->and(($this->run)($event, ['cancel' => [$key => 'delete']])->code)->toBe('AZOHO_CONFIG_CANCEL_MODE')
        ->and(($this->voids)())->toBe(0);

    ($this->edit)(['status' => 'void', 'balance' => 0.0]);
    expect(($this->run)($event, $package)->receipt['cancelled'])->toBe('void')
        ->and(($this->document)()->status())->toBe(DocumentStatus::CANCELLED);
})->with([['manual', 'draft'], ['on_order', 'unpaid']]);

it('does not void an invoice that was changed in Zoho or differs from the order', function (array $remote, array $order) {
    ($this->invoice)();
    ($this->edit)($remote);
    $outcome = ($this->run)(($this->cancel)($order));

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_CANCEL_INVOICE_CHANGED'])
        ->and(($this->voids)())->toBe(0);
})->with([
    'another total' => [['total' => 100.0, 'balance' => 100.0], []],
    'another total the order has too' => [['total' => 100.0, 'balance' => 100.0], ['total' => new Money(10000, 'EUR')]],
    'another customer' => [['customer_id' => '9000000000999'], []],
    'another reference' => [['reference_number' => 'OTHER'], []],
    'another currency' => [['currency_code' => 'CZK'], []],
    'another order total' => [[], ['total' => new Money(10000, 'EUR')]],
]);

it('parks a refusal of Zoho and voids once the cause is gone', function () {
    ($this->invoice)();
    $event = ($this->cancel)();
    $this->fake->inject(Fault::invalidJson(400), 'POST', AZOHO_VOID);
    $outcome = ($this->run)($event);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_CANCEL_REFUSED'])
        ->and(($this->document)()->status())->toBe(DocumentStatus::ISSUED)
        ->and(($this->run)($event)->receipt['cancelled'])->toBe('void');
});

it('sends no second void after a lost answer that Zoho applied', function (Fault $fault, int $voids) {
    ($this->invoice)();
    $event = ($this->cancel)();
    $this->fake->inject($fault, 'POST', AZOHO_VOID);

    expect(($this->run)($event)->kind)->toBe(DeliveryOutcome::RETRY)
        ->and(($this->run)($event)->receipt['cancelled'])->toBe('void')
        ->and(($this->voids)())->toBe($voids)
        ->and(DB::table('afina_operations')->where('idempotency_key', 'like', '%invoice.void%')->pluck('state')->all())->toBe(['succeeded']);
})->with(['applied' => [Fault::timeoutAfterWrite(), 1], 'not applied' => [Fault::timeout(), 2]]);

it('keeps open what was opened again in Zoho, and voids it at the next cancellation', function () {
    ($this->invoice)();
    $first = ($this->cancel)();
    ($this->run)($first);
    ($this->edit)(['status' => 'draft', 'balance' => 123.0]);

    expect(($this->run)($first)->code)->toBe('AZOHO_POLICY_CANCEL_INVOICE_CHANGED')
        ->and(($this->voids)())->toBe(1)
        ->and(($this->run)($back = ($this->change)(9, 3))->code)->toBe('AZOHO_ORDER_INVOICE_VOIDING');

    $this->fake->advance(660);
    expect(($this->run)($back)->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->run)(($this->cancel)())->receipt['cancelled'])->toBe('void')
        ->and(($this->voids)())->toBe(2);
});

it('finds and voids the invoice whose create lost its answer before the order was cancelled', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/invoices');
    expect(fn () => ($this->invoice)())->toThrow(Elcreator\aZoho\Exceptions\InDoubtException::class);
    $event = ($this->cancel)();

    // Zoho answered too late and does not show the invoice yet.
    $invoices = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'];
    [$made, $invoices] = [$invoices, []];
    expect(($this->run)($event)->kind)->toBe(DeliveryOutcome::RETRY);
    $invoices = $made;

    expect(($this->run)($event)->receipt)->toMatchArray(['cancelled' => 'void', 'status' => 'void'])
        ->and(($this->creates)())->toBe(1);
});

it('closes the cancellation without an invoice once a lost create can no longer arrive', function (bool $crash) {
    $crash ? ($this->meanwhile)('before', 'POST', '/books/v3/invoices', fn () => throw new RuntimeException('killed')) : $this->fake->inject(Fault::timeout(), 'POST', '/books/v3/invoices');
    expect(fn () => ($this->invoice)())->toThrow(Elcreator\aZoho\Exceptions\InDoubtException::class);
    // A process that dies leaves the operation as running.
    !$crash ?: DB::table('afina_operations')->where('target', 'invoice.create')->update(['state' => 'running', 'lease_token' => 'dead', 'lease_until' => Carbon::now()->addSeconds(300)]);
    $event = ($this->cancel)();
    $kinds = [];

    foreach ([0, 310, 610] as $seconds) {
        $kinds[] = azohoLater($seconds, fn () => ($this->run)($event)->kind);
    }

    expect($kinds)->toBe([DeliveryOutcome::RETRY, DeliveryOutcome::RETRY, DeliveryOutcome::SUCCEEDED])
        ->and(($this->invoice)()['skipped'])->toBe(InvoiceExporter::SKIPPED_STATUS)
        ->and($this->fake->records('invoices'))->toBe([]);
})->with(['lost' => false, 'crashed' => true]);

it('leaves no invoice open when a lost one arrives after the export ran again', function (array $order) {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/invoices');
    $export = ($this->exports)('order');
    expect($export()->kind)->toBe(DeliveryOutcome::RETRY);
    // Zoho does not show it yet.
    $invoices = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'];
    [$late, $invoices] = [$invoices, []];
    $good = $this->shop->orders['813'];
    $this->shop->orders['813'] = azohoSimpleOrder($order);
    expect($export()->kind)->toBe(DeliveryOutcome::RETRY);
    $this->shop->orders['813'] = $good;
    $event = ($this->cancel)();
    expect(($this->run)($event)->kind)->toBe(DeliveryOutcome::RETRY);
    $invoices += $late;

    expect(($this->run)($event)->receipt['cancelled'])->toBe('void')
        ->and(($this->creates)())->toBe(1)
        ->and(array_column($invoices, 'status'))->toBe(['void']);
})->with(['unchanged' => [[]], 'no longer right' => [['total' => new Money(1, 'EUR')]]]);

it('waits for a lost sending also when the next export finds the order cancelled', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/invoices/*/status/sent');
    expect(fn () => ($this->invoice)())->toThrow(Elcreator\aZoho\Exceptions\InDoubtException::class);
    ($this->edit)(['status' => 'draft']);
    $event = null;
    $this->shop->onRead = function () use (&$event) { $event ??= ($this->cancel)(); };

    expect(fn () => ($this->invoice)())->toThrow(Elcreator\aZoho\Exceptions\InDoubtException::class);
    expect($event)->not->toBeNull()
        ->and(count($this->fake->calls('POST', '/books/v3/invoices/*/status/sent')))->toBe(1)
        ->and(($this->run)($event)->kind)->toBe(DeliveryOutcome::RETRY);
    ($this->edit)(['status' => 'sent']);

    expect(($this->run)($event)->receipt['cancelled'])->toBe('void');
});

it('sends no draft whose cancellation is about to void it', function () {
    ($this->invoice)('on_order', ['invoice' => ['mark_sent' => false]]);
    $stale = $this->shop->orders['813'];
    $late = null;
    ($this->meanwhile)('before', 'POST', AZOHO_VOID, function () use (&$late, $stale) {
        $late = azohoCatch(fn () => azohoInvoices($this->services, $this->shop)['exporter']->export($stale, $this->connection, 'on_order'));
    });

    expect(($this->run)(($this->cancel)())->receipt['cancelled'])->toBe('void')
        ->and($late)->toBeInstanceOf(Elcreator\aZoho\Exceptions\TransientException::class)
        ->and($this->fake->calls('POST', '/books/v3/invoices/*/status/sent'))->toBe([])
        ->and(DB::table('azoho_documents')->value('status'))->toBe('void');
});

it('creates no invoice for an order cancelled while its export was preparing one', function (string $path) {
    $export = ($this->exports)($path);
    $cancelled = null;
    ($this->meanwhile)('after', 'GET', '/books/v3/contacts', function () use (&$cancelled) { $cancelled = ($this->run)(($this->cancel)()); });
    $export();

    expect($cancelled?->receipt)->toBe(['skipped' => 'no_invoice', 'order' => '813'])
        ->and(($this->creates)())->toBe(0);

    // Its delivery comes again, and so may the cancellation.
    $last = $export();
    expect($last instanceof DeliveryOutcome ? $last->kind : $last['skipped'])->toBe($path === 'manual' ? InvoiceExporter::SKIPPED_STATUS : DeliveryOutcome::SUCCEEDED)
        ->and(($this->run)(($this->cancel)())->receipt)->toBe(['skipped' => 'no_invoice', 'order' => '813'])
        ->and(($this->creates)())->toBe(0);
})->with(['order', 'payment', 'manual']);

it('lets the cancellation wait for an invoice on its way, which stays a draft and is voided then', function (string $path, array $package, string $code) {
    $export = ($this->exports)($path);
    $event = $first = null;
    ($this->meanwhile)('before', 'POST', '/books/v3/invoices', function () use (&$event, &$first) { $first = ($this->run)($event = ($this->cancel)()); });
    $export();

    expect($first->kind)->toBe(DeliveryOutcome::RETRY)
        ->and(($this->remote)()['status'])->toBe('draft');
    $last = ($this->run)($event, $package);

    expect($last->code)->toBe($code)
        ->and(($this->voids)())->toBe($code === '' ? 1 : 0)
        ->and(($this->creates)())->toBe(1);
})->with(['order', 'payment', 'manual'])->with([
    'void' => [[], ''],
    'manual' => [['cancel' => ['draft' => 'manual']], 'AZOHO_POLICY_CANCEL_MANUAL'],
]);

it('does not void a draft as one while another run is sending it', function (string $operation, array $package) {
    $export = ($this->exports)('order', $package);
    $event = $first = null;
    ($this->meanwhile)('before', 'POST', $operation, function () use (&$event, &$first) { $first = ($this->run)($event = ($this->cancel)()); });
    $export();

    expect($first?->kind)->toBe(DeliveryOutcome::RETRY)
        ->and(($this->remote)()['status'])->toBe('sent')
        ->and(($this->run)($event, ['cancel' => ['unpaid' => 'manual']])->code)->toBe('AZOHO_POLICY_CANCEL_MANUAL')
        ->and(($this->voids)())->toBe(0)
        ->and(($this->run)($event)->receipt['cancelled'])->toBe('void');
})->with([
    'marked as sent' => ['/books/v3/invoices/*/status/sent', []],
    'mailed' => ['/books/v3/invoices/*/email', ['invoice' => ['send_email' => true]]],
]);

it('sends no invoice that was voided after the export read it', function () {
    $export = ($this->exports)('order');
    $cancelled = null;
    ($this->meanwhile)('after', 'GET', '/books/v3/invoices/*', function () use (&$cancelled) { $cancelled = ($this->run)(($this->cancel)()); });
    $outcome = $export();

    expect($cancelled?->receipt['cancelled'])->toBe('void')
        ->and([$outcome->kind, $outcome->receipt['status'] ?? null])->toBe([DeliveryOutcome::SUCCEEDED, 'void'])
        ->and(array_filter($this->fake->calls('POST'), fn ($call) => str_ends_with($call->path, '/status/sent')))->toBe([])
        ->and(DB::table('azoho_documents')->value('status'))->toBe('void');
});

it('voids a draft whose sending got no answer only when it can no longer be applied', function () {
    $this->fake->inject(Fault::timeout(), 'POST', '/books/v3/invoices/*/status/sent');
    expect(fn () => ($this->invoice)())->toThrow(Elcreator\aZoho\Exceptions\InDoubtException::class);
    $event = ($this->cancel)();
    expect(($this->run)($event)->kind)->toBe(DeliveryOutcome::RETRY)->and(($this->voids)())->toBe(0);

    expect(azohoLater(610, fn () => ($this->run)($event))->receipt['cancelled'] ?? null)->toBe('void');
});

it('keeps what the cancellation stored when it took the invoice over from a run that had just created it', function () {
    $cancelled = null;
    DB::connection()->setEventDispatcher(new Illuminate\Events\Dispatcher());
    DB::listen(function ($query) use (&$cancelled) {
        if ($cancelled === null && str_starts_with($query->sql, 'update') && str_contains($query->sql, 'afina_operations') && in_array('succeeded', $query->bindings, true)
            && ($this->creates)() === 1) {
            $cancelled = false;
            $cancelled = ($this->run)(($this->cancel)());
        }
    });
    ($this->invoice)();

    expect($cancelled->receipt['cancelled'])->toBe('void')
        ->and(($this->remote)()['status'])->toBe('void')
        ->and(DB::table('azoho_documents')->value('status'))->toBe('void');
});

it('waits with the money of a cancelled order while its invoice is on its way', function (string $type) {
    $outcome = null;
    $event = $type === 'payment' ? azohoCapture() : azohoRefund();
    $run = fn () => ($this->delivery)()->{$type}($this->connection->id(), $event);
    ($this->meanwhile)('before', 'POST', '/books/v3/invoices', function () use (&$outcome, $run) {
        ($this->cancel)();
        $outcome = $run();
    });
    ($this->invoice)();

    expect($outcome->kind)->toBe(DeliveryOutcome::RETRY)
        // With the invoice there, the payment waits for a person and the refund credits it.
        ->and($run()->receipt['skipped'] ?? null)->toBeNull();
})->with(['payment', 'refund']);

it('makes no second invoice for an order taken back from its cancellation', function () {
    ($this->invoice)();
    ($this->run)(($this->cancel)());
    $back = ($this->change)(9, 3);
    $outcome = ($this->run)($back);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_ORDER_REINSTATED'])
        // Later changes of the order do not ask again.
        ->and(($this->run)(($this->change)(3, 4))->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->delivery)()->payment($this->connection->id(), azohoCapture())->code)->toBe('AZOHO_POLICY_PAYMENT_ON_VOID')
        ->and(($this->creates)())->toBe(1);

    ($this->edit)(['status' => 'draft', 'balance' => 123.0]);
    expect(($this->run)($back)->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(DB::table('azoho_documents')->value('status'))->toBe('draft');
});

it('does not void the invoice of an order taken back while its cancellation is handled', function () {
    ($this->invoice)();
    $event = ($this->cancel)();
    $back = null;
    ($this->meanwhile)('before', 'GET', '/books/v3/invoices/*', function () use (&$back) { $back = ($this->run)(($this->change)(9, 3)); });
    $outcome = ($this->run)($event);

    expect($back->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and([$outcome->kind, $outcome->receipt['skipped'] ?? null])->toBe([DeliveryOutcome::SUCCEEDED, InvoiceExporter::SKIPPED_STATUS])
        ->and(($this->voids)())->toBe(0)
        ->and(($this->remote)()['status'])->toBe('sent')
        ->and(DB::table('azoho_documents')->value('voiding_until'))->toBeNull()
        // A later cancellation is another void.
        ->and(($this->run)(($this->cancel)())->receipt['cancelled'])->toBe('void');
});

it('tells of an order taken back while the void of its invoice is on the way', function () {
    ($this->invoice)();
    $event = ($this->cancel)();
    $back = $first = null;
    ($this->meanwhile)('before', 'POST', AZOHO_VOID, function () use (&$back, &$first) { $first = ($this->run)($back = ($this->change)(9, 3)); });
    ($this->run)($event);

    expect([$first->kind, $first->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_ORDER_INVOICE_VOIDING'])
        ->and(($this->voids)())->toBe(1)
        ->and(($this->run)($back)->code)->toBe('AZOHO_POLICY_ORDER_REINSTATED');
});

it('lets an order taken back go on once a void without an answer can no longer arrive', function () {
    ($this->invoice)();
    $this->fake->inject(Fault::timeout(), 'POST', AZOHO_VOID);
    ($this->run)(($this->cancel)());
    $back = ($this->change)(9, 3);

    expect(($this->run)($back)->code)->toBe('AZOHO_ORDER_INVOICE_VOIDING');
    $this->fake->advance(660);
    expect(($this->run)($back)->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->remote)()['status'])->toBe('sent');
});

it('goes on with an invoice opened again and sent in Zoho, whose aFina document stays cancelled', function () {
    ($this->invoice)('manual');
    ($this->run)(($this->cancel)());
    ($this->edit)(['status' => 'draft', 'balance' => 123.0]);
    ($this->run)(($this->change)(9, 3));
    ($this->edit)(['status' => 'sent']);
    $outcome = ($this->run)(($this->change)(3, 3, ['total' => new Money(11300, 'EUR'), 'shipping' => ['cost' => '13.00']]));

    expect([$outcome->kind, $outcome->receipt['order_changed'] ?? null])->toBe([DeliveryOutcome::SUCCEEDED, true])
        ->and(($this->document)()->status())->toBe(DocumentStatus::CANCELLED);
});

it('leaves a parked cancellation be when the order is no longer cancelled', function () {
    ($this->invoice)();
    $event = ($this->cancel)(['paymentStatus' => 3]);
    expect(($this->run)($event)->kind)->toBe(DeliveryOutcome::PARKED);
    ($this->change)(9, 3);

    expect(($this->run)($event)->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->voids)())->toBe(0);
});

it('takes an invoice deleted in Zoho as done', function () {
    ($this->invoice)();
    $event = ($this->cancel)();
    $this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'] = [];

    expect(($this->run)($event)->receipt['cancelled'])->toBe('deleted_remote')
        ->and(($this->voids)())->toBe(0);
});

it('voids nothing on a payment, a refund or a manual export of a cancelled order', function () {
    ($this->invoice)();
    ($this->cancel)();
    ($this->delivery)()->payment($this->connection->id(), azohoCapture());
    ($this->delivery)()->refund($this->connection->id(), azohoRefund());
    ($this->invoice)('manual');

    expect(($this->voids)())->toBe(0);
});

it('credits the rest of a cancelled order once by itself when the ledger takes it again', function () {
    azohoRefundedBefore($this);
    $invoiceId = (string) DB::table('azoho_documents')->where('doc_type', 'invoice')->value('zoho_id');
    $ledger = new Elcreator\aFina\Documents\Corrections\CorrectionLedger();
    $other = $ledger->reserve(new Elcreator\aFina\Documents\Corrections\Correction((new DocumentQueries())->findByExternal('zoho', $this->connection->id(), $this->connection->environment(), $invoiceId)->id,
        'manager', 'by-hand-1', 'EUR', [new Elcreator\aFina\Documents\Corrections\CorrectionLine('23', -813, -187)], actor: 'manager:5'));
    $event = ($this->cancel)(['paymentStatus' => 6]);
    $wait = ($this->run)($event);
    $notes = fn () => count($this->fake->records('creditnotes'));

    expect([$wait->kind, $wait->code, $wait->wakeAt !== null])->toBe([DeliveryOutcome::PARKED, 'AZOHO_REFUND_LEDGER_REFUSED', true])
        ->and($notes())->toBe(1);

    $ledger->abandon($other->id, 'not_needed');

    expect([($this->run)($event)->kind, ($this->run)($event)->kind, $notes()])->toBe([DeliveryOutcome::SUCCEEDED, DeliveryOutcome::SUCCEEDED, 2]);
});

it('has a text for every reason a cancellation waits', function (string $code) {
    expect(Elcreator\aZoho\Support\Lang::get('error_' . str_replace('.', '_', $code)))->not->toContain('error_azoho')->toBeString();
})->with(function () {
    $policy = (new ReflectionClass(Elcreator\aZoho\Exceptions\PolicyException::class))->getConstants();
    $codes = array_filter($policy, fn ($code, $name) => str_starts_with($name, 'CANCEL_') || $name === 'ORDER_REINSTATED', ARRAY_FILTER_USE_BOTH);

    return [...array_values($codes), Elcreator\aZoho\Exceptions\DeferredException::REFUND_INVOICE_VOIDING, Elcreator\aZoho\Exceptions\DeferredException::ORDER_INVOICE_VOIDING,
        Elcreator\aZoho\Exceptions\DeferredException::REFUND_CREDIT_NOTE_RUNNING, Elcreator\aZoho\Exceptions\DeferredException::REFUND_LEDGER_REFUSED, Elcreator\aZoho\Exceptions\ConfigurationException::CANCEL_MODE];
});
