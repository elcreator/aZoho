<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Connections\LinkingConnectionSource;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\Corrections\CorrectionLedger;
use Elcreator\aFina\Documents\Corrections\MirroredRefunds;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Events\EventRecord;
use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Finance\Payments\PaymentQueries;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aZoho\Connections\ZohoConnectionSource;
use Elcreator\aZoho\Delivery\Consumers;
use Elcreator\aZoho\Delivery\PaymentsSubscriber;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Refunds\AccountantRefunds;
use Elcreator\aZoho\Refunds\RefundExporter;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Elcreator\aZoho\Testing\Fault;
use Illuminate\Config\Repository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $this->services = azohoServices($this->fake, azohoHttp($this->fake));
    $this->connection = azohoConnected($this->services, $this->fake);
    azohoInvoiceMappings($this->connection);
    $this->shop = azohoShop([azohoSimpleOrder()]);
    $this->edit = function (array $values): void {
        $invoices = &azohoBooksRecords($this->fake, 'invoices');
        $id = array_key_first($invoices);
        $invoices[$id] = $values + $invoices[$id];
    };
    $this->delivery = fn (array $package = []) => azohoDelivery($this->services, $this->shop, array_replace_recursive(['refund' => ['export' => true]], $package));
    $this->pay = fn ($event, array $package = []) => ($this->delivery)($package)->payment($this->connection->id(), $event);
    $this->refund = fn ($event, array $package = []) => ($this->delivery)($package)->refund($this->connection->id(), $event);
    $this->invoice = fn (string $id = '813', array $package = []) => azohoInvoices($this->services, $this->shop, $package)['exporter']->export($this->shop->orders[$id], $this->connection, 'on_order');
    $this->map = fn (string $domain, string $key, mixed $value) => azohoMapping($domain, $key, $value, $this->connection->id());
    $this->records = fn (string $collection) => array_values($this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID][$collection]);
    $this->capture = fn (int $minor) => azohoCapture(['813'], ['amount_minor' => $minor, 'allocations' => [['commerce_source' => 'scommerce', 'order_local_id' => '813', 'amount_minor' => $minor]]]);
    // The order is invoiced and partly paid in Zoho, then changes in the shop.
    $this->partlyPaid = function (int $minor, array $order = []): void {
        ($this->invoice)();
        ($this->pay)(($this->capture)($minor));
        $this->shop->orders['813'] = azohoTwoLineOrder($order + ['paymentStatus' => 6]);
    };
    // Settles a credit note the way aZoho did before it kept a plan; $between runs once Zoho has it.
    $this->legacy = function ($event, array $package = [], ?Closure $between = null) {
        $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/creditnotes');
        ($this->refund)($event, $package);
        $row = DB::table('afina_external_refs')->where('entity_type', 'azoho.creditnote_attempt')->orderByDesc('id')->get()
            ->first(fn ($row) => isset(json_decode($row->metadata, true)['return']) && DB::table('afina_external_refs')->where(['entity_type' => RefundExporter::ENTITY, 'local_id' => $row->local_id])->doesntExist());
        DB::table('afina_external_refs')->where('id', $row->id)->update(['metadata' => json_encode(array_diff_key(json_decode($row->metadata, true), ['return' => 1, 'apply' => 1]))]);
        DB::table('azoho_documents')->where('status', 'pending')->update(['refund_total' => null]);
        $between === null ?: $between();

        return ($this->refund)($event, $package);
    };
    // Every request sent for credit notes, answered or not: [creates, applications, refunds].
    $this->sent = function (): array {
        $paths = array_map(fn ($call) => preg_replace('~^/books/v3/creditnotes(/\d+)?~', '', $call->path), array_filter($this->fake->calls('POST'), fn ($call) => str_starts_with($call->path, '/books/v3/creditnotes')));
        $counts = array_count_values($paths);

        return [$counts[''] ?? 0, $counts['/invoices'] ?? 0, $counts['/refunds'] ?? 0];
    };
});

/** The stored records of the fake, to change them as an accountant would. */
function &azohoBooksRecords(FakeZohoBooks $fake, string $collection): array
{
    return $fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID][$collection];
}

function azohoSubjects(DeliveryOutcome $outcome): array
{
    return array_map(static fn ($subject) => $subject->toArray(), $outcome->wakeOn);
}

/** Two pieces at 50.00, one at 20.00 and shipping of 3.00, gross: 123.00. */
function azohoTwoLineOrder(array $o = []): Elcreator\aFina\Commerce\OrderSnapshot
{
    return azohoSimpleOrder($o + ['shipping' => ['cost' => '3.00'], 'lines' => [
        azohoLine(['quantity' => '2', 'unitPrice' => new Money(5000, 'EUR')]),
        azohoLine(['lineKey' => 'l2', 'productId' => 8, 'sku' => 'HOSE', 'productSku' => 'HOSE', 'name' => 'Hose', 'unitPrice' => new Money(2000, 'EUR'), 'lineTotal' => new Money(2000, 'EUR')]),
    ]]);
}

it('does nothing with refunds until the owner turns their export on', function () {
    ($this->pay)(azohoCapture());
    $outcome = ($this->refund)(azohoRefund(), ['refund' => ['export' => false]]);

    expect((require azohoPath('config/aZoho.php'))['refund']['export'])->toBe('off')
        ->and([$outcome->kind, $outcome->receipt])->toBe([DeliveryOutcome::SUCCEEDED, ['skipped' => 'refund_export_off']])
        ->and(($this->sent)())->toBe([0, 0, 0]);
});

it('takes refunds in the consumer of the payments, so aFina holds one back behind its own capture', function () {
    $subscriber = new PaymentsSubscriber($this->connection->id(), fn () => ($this->delivery)());
    $subscriber->handle(azohoCapture());
    $outcome = $subscriber->handle(azohoRefund());

    expect($subscriber->eventTypes())->toBe(['PaymentCaptured', 'PaymentRefunded'])
        ->and(Consumers::PAYMENTS_ALLOW)->toContain('/refunded_at', '/lines')
        ->and($outcome->receipt)->toHaveKey('creditnote_id')
        ->and(($this->records)('creditnotes'))->toHaveCount(1);
});

it('keeps the day and the lines of a refund in the minimised view of the consumer', function () {
    $config = new Repository(['cms' => ['settings' => ['aFina' => ['minimisation' => []]]]]);
    [, $id] = (new Consumers(fn () => ($this->delivery)()))->register(new SubscriptionRegistry(), $config, [$this->connection]);
    $event = azohoRefund(2000, ['lines' => [['line_key' => 'l2', 'amount_minor' => 2000]], 'reason' => 'private']);
    $record = new EventRecord($event, 1, EventValidator::aggregateKey($event->source, $event->source_entity_type, $event->source_entity_id), 1, EventValidator::payloadHash($event->payload), 'eu');
    $view = Minimiser::fromConfig((array) $config->get('cms.settings.aFina.minimisation'))->project($record, $id)->event->payload;

    expect($view['lines'])->toBe($event->payload['lines'])
        ->and($view['refunded_at'])->toBe($event->payload['refunded_at'])
        ->and($view)->not->toHaveKey('reason');
});

it('turns the refund of a paid order into a credit note of the invoice, refunded from the mapped account', function () {
    ($this->map)(MappingDomains::PAYMENT_MODE, 'stripe', 'creditcard');
    ($this->map)(MappingDomains::DEPOSIT_ACCOUNT, 'stripe', '9000000000902');
    ($this->pay)(azohoCapture());
    $outcome = ($this->refund)(azohoRefund());
    [$invoice] = ($this->records)('invoices');
    [$creditNote] = ($this->records)('creditnotes');
    [$refund] = ($this->records)('creditnote_refunds');
    $lines = fn (array $document) => array_map(fn (array $line) => array_intersect_key($line, array_flip(['item_id', 'name', 'quantity', 'rate', 'tax_id', 'item_total', 'item_order'])), $document['line_items']);

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($creditNote)->toMatchArray([
            'customer_id' => $invoice['customer_id'],
            'reference_number' => 'REFUND-f0c1d2e3-0000-4000-8000-000000000002',
            // Refunded at 23:30 UTC on the 11th, which is the 12th in Bratislava.
            'date' => '2026-12-12',
            'currency_code' => 'EUR',
            'is_inclusive_tax' => true,
            'total' => 123.0,
            'balance' => 0.0,
            'status' => 'closed',
            'notes' => 'Corrects invoice ' . $invoice['invoice_number'],
        ])
        ->and($lines($creditNote))->toEqual($lines($invoice))
        ->and($creditNote['taxes'])->toEqual($invoice['taxes'])
        ->and($creditNote)->not->toHaveKey('exchange_rate')
        ->and($refund)->toMatchArray(['amount' => 123.0, 'refund_mode' => 'creditcard', 'from_account_id' => '9000000000902', 'reference_number' => 're_demo_1', 'date' => '2026-12-12'])
        ->and(($this->sent)())->toBe([1, 0, 1])
        ->and($outcome->receipt)->toMatchArray(['order' => '813', 'creditnote_id' => $creditNote['creditnote_id'], 'amount' => '123.00', 'applied' => null, 'refunded' => '123.00', 'adopted' => false]);
});

it('records money given back for a part of a partly paid invoice as money, and leaves the rest to pay', function () {
    $this->shop->orders['813'] = azohoTwoLineOrder();
    ($this->partlyPaid)(5000);
    $outcome = ($this->refund)(azohoRefund(5000, ['lines' => [['line_key' => 'l1', 'amount_minor' => 5000, 'quantity' => '1']]]));
    [$invoice] = ($this->records)('invoices');

    expect($outcome->receipt)->toMatchArray(['amount' => '50.00', 'applied' => null, 'refunded' => '50.00'])
        ->and([$invoice['status'], $invoice['balance'], $invoice['payment_made'], $invoice['credits_applied']])->toEqual(['partially_paid', 73.0, 50.0, 0.0])
        ->and(($this->records)('creditnotes')[0])->toMatchArray(['total' => 50.0, 'balance' => 0.0])
        ->and(array_column(($this->records)('creditnote_refunds'), 'amount'))->toBe([50.0])
        ->and(($this->sent)())->toBe([1, 0, 1]);
});

it('credits all of the invoice of a cancelled order once: what came back as money, the rest on the invoice', function (array $lines) {
    ($this->partlyPaid)(5000, ['status' => 9]);
    $outcome = ($this->refund)(azohoRefund(5000, ['lines' => $lines]));
    [$invoice] = ($this->records)('invoices');
    [$creditNote] = ($this->records)('creditnotes');

    expect($outcome->receipt)->toMatchArray(['amount' => '123.00', 'applied' => '73.00', 'refunded' => '50.00'])
        ->and([$invoice['balance'], $invoice['payment_made'], $invoice['credits_applied']])->toEqual([0.0, 50.0, 73.0])
        ->and([$creditNote['total'], $creditNote['balance'], $creditNote['taxes']])->toEqual([123.0, 0.0, $invoice['taxes']])
        ->and(array_column(($this->records)('creditnote_refunds'), 'amount'))->toBe([50.0])
        ->and(($this->sent)())->toBe([1, 1, 1])
        ->and(DB::table('azoho_documents')->where('doc_type', 'invoice')->value('status'))->toBe('paid');
})->with(['without lines' => [[]], 'whatever lines it names' => [[['line_key' => 'l1', 'amount_minor' => 5000, 'quantity' => '1']]]]);

it('credits only what earlier refunds left of the invoice of a cancelled order', function () {
    $this->shop->orders['813'] = azohoTwoLineOrder();
    ($this->pay)(azohoCapture());
    ($this->refund)(azohoRefund(5000, ['lines' => [['line_key' => 'l1', 'amount_minor' => 5000, 'quantity' => '1']]]));
    $this->shop->orders['813'] = azohoTwoLineOrder(['status' => 9]);
    $outcome = ($this->refund)(azohoRefund(7300, ['fact_id' => 'rest']));
    [, $rest] = ($this->records)('creditnotes');

    expect($outcome->receipt)->toMatchArray(['amount' => '73.00', 'applied' => null, 'refunded' => '73.00'])
        ->and(array_map(fn ($line) => [$line['name'], $line['quantity'], $line['rate']], $rest['line_items']))->toEqual([['Water filter RO 500', 1.0, 50.0], ['Hose', 1.0, 20.0], ['Shipping', 1.0, 3.0]]);
});

it('credits the lines a refund names when earlier credit notes do not tell what is left of a cancelled order', function (int $minor, string $code) {
    ($this->map)(MappingDomains::ACCOUNT, 'refund_line', azohoRefundItem($this->services, $this->connection));
    $this->shop->orders['813'] = azohoTwoLineOrder();
    ($this->pay)(azohoCapture());
    ($this->refund)(azohoRefund(12300 - $minor), ['refund' => ['partial_mode' => 'single_line']]);
    $this->shop->orders['813'] = azohoTwoLineOrder(['status' => 9]);
    $outcome = ($this->refund)(azohoRefund($minor, ['fact_id' => 'rest', 'lines' => [['line_key' => 'l2', 'amount_minor' => 2000]]]));

    expect($outcome->code)->toBe($code)
        ->and(array_column(array_merge(...array_column(($this->records)('creditnotes'), 'line_items')), 'name'))->toBe($code === '' ? ['Refund', 'Hose'] : ['Refund']);
})->with([[2000, ''], [2100, 'AZOHO_CREDITNOTE_PARTIAL_NEEDS_DECISION']]);

it('takes a refund for a part of a cancelled order while the shop keeps some of the money', function (int $paid, int $minor, string $code) {
    ($this->partlyPaid)($paid, ['status' => 9]);
    $outcome = ($this->refund)(azohoRefund($minor));

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, $code])->and(($this->sent)())->toBe([0, 0, 0]);
})->with([[5000, 4999, 'AZOHO_CREDITNOTE_PARTIAL_NEEDS_DECISION'], [5000, 5001, 'AZOHO_POLICY_REFUND_UNPAID']]);

it('pays out no more than Zoho shows as paid', function (Closure $before, array $package, array $sent) {
    $before($this);
    $outcome = ($this->refund)(azohoRefund(5000, ['lines' => [['line_key' => 'l1', 'amount_minor' => 5000, 'quantity' => '1']]]), $package);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_REFUND_UNPAID'])
        ->and(azohoSubjects($outcome))->toContain(['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => '813'])
        ->and(($this->sent)())->toBe($sent);
})->with(function () {
    $paid = function ($t, int $minor = 5000, array $order = []): void {
        $t->shop->orders['813'] = azohoTwoLineOrder();
        ($t->partlyPaid)($minor, $order);
    };
    return [
        'payments are not exported' => [function ($t) {
            $t->shop->orders['813'] = azohoTwoLineOrder();
            ($t->pay)(azohoCapture(), ['payments' => ['export' => false]]);
            ($t->invoice)();
        }, ['payments' => ['export' => false]], [0, 0, 0]],
        'a cent is missing' => [fn ($t) => $paid($t, 4999), [], [0, 0, 0]],
        'Zoho does not tell' => [function ($t) use ($paid) {
            $paid($t);
            ($t->edit)(['payment_made' => null]);
        }, [], [0, 0, 0]],
        'another refund took it' => [function ($t) use ($paid) {
            $paid($t);
            ($t->refund)(azohoRefund(2000, ['fact_id' => 'other', 'lines' => [['line_key' => 'l2', 'amount_minor' => 2000]]]));
        }, [], [1, 0, 1]],
        'another refund may have taken it' => [function ($t) use ($paid) {
            $paid($t);
            $t->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/creditnotes');
            ($t->refund)(azohoRefund(2000, ['fact_id' => 'other', 'lines' => [['line_key' => 'l2', 'amount_minor' => 2000]]]));
        }, [], [1, 0, 0]],
        'the shop has the cancelled order as paid in full' => [fn ($t) => $paid($t, 5000, ['status' => 9, 'paymentStatus' => 3]), [], [0, 0, 0]],
        'the shop has it as refunded in part and knows no payment' => [fn ($t) => $paid($t, 5000, ['status' => 9, 'paymentStatus' => 7]), [], [0, 0, 0]],
        'the shop has it as paid in part and knows no payment' => [fn ($t) => $paid($t, 5000, ['status' => 9, 'paymentStatus' => 2]), [], [0, 0, 0]],
        'the shop took another payment for the cancelled order' => [function ($t) use ($paid) {
            $paid($t, 5000, ['status' => 9, 'paymentStatus' => 7]);
            azohoShopPayment(5000, 5000);
            azohoShopPayment(7300, 0);
        }, [], [0, 0, 0]],
    ];
});

it('lets two refunds at once give back no more than was paid', function () {
    $this->shop->orders['813'] = azohoTwoLineOrder();
    ($this->partlyPaid)(5000);
    $meanwhile = null;
    DB::listen(function ($query) use (&$meanwhile) {
        // The mappings are read after the first refund was planned and before it keeps its amounts.
        if ($meanwhile === null && str_contains($query->sql, 'afina_mappings') && in_array(MappingDomains::PAYMENT_MODE, $query->bindings, true)) {
            $meanwhile = false;
            $meanwhile = ($this->refund)(azohoRefund(2000, ['fact_id' => 'meanwhile', 'lines' => [['line_key' => 'l2', 'amount_minor' => 2000]]]));
        }
    });
    $outcome = ($this->refund)(azohoRefund(5000, ['lines' => [['line_key' => 'l1', 'amount_minor' => 5000, 'quantity' => '1']]]));

    expect($meanwhile?->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_REFUND_UNPAID'])
        ->and(array_column(($this->records)('creditnote_refunds'), 'amount'))->toBe([20.0]);
});

it('finds the money Zoho does not show behind more failed attempts than one page of payments holds', function (int $captured, string $code) {
    ($this->partlyPaid)(5000, ['status' => 9]);
    azohoShopPayment($captured, 5000);
    $failed = array_map(fn (int $i) => ['uuid' => IntegrationEvent::newId(), 'connection_id' => 'shop', 'provider' => 'stripe', 'environment' => 'live', 'commerce_source' => 'scommerce',
        'order_local_type' => 'order', 'order_local_id' => '813', 'context' => '{}', 'amount_minor' => 5000, 'currency' => 'EUR', 'ledger_kind' => 'final', 'status' => 'failed',
        'create_operation_key' => "failed-{$i}"], range(1, PaymentQueries::MAX_LIMIT + 1));

    foreach (array_chunk($failed, 40) as $rows) {
        DB::table('afina_payments')->insert($rows);
    }

    expect(($this->refund)(azohoRefund(5000))->code)->toBe($code)
        ->and(($this->sent)())->toBe($code === '' ? [1, 1, 1] : [0, 0, 0]);
})->with(['a cent more was paid' => [5001, 'AZOHO_POLICY_REFUND_UNPAID'], 'Zoho shows all of it' => [5000, '']]);

it('makes no credit note of a partly paid invoice that could not be refunded for a missing mapping', function (string $domain, string $code) {
    ($this->partlyPaid)(5000, ['status' => 9]);
    DB::table('afina_mappings')->where('domain', $domain)->delete();
    $outcome = ($this->refund)(azohoRefund(5000));

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, $code])
        ->and(($this->sent)())->toBe([0, 0, 0])
        ->and(DB::table('azoho_documents')->where('doc_type', 'credit_note')->count())->toBe(0);
})->with([[MappingDomains::PAYMENT_MODE, 'AZOHO_PAYMENT_MODE_UNMAPPED'], [MappingDomains::DEPOSIT_ACCOUNT, 'AZOHO_DEPOSIT_ACCOUNT_UNMAPPED']]);

it('finishes a credit note as it was planned when the order changes between its creation and the refund', function (int $before, int $after, array $expected) {
    $this->shop->orders['813'] = azohoTwoLineOrder();
    ($this->partlyPaid)(5000, ['status' => $before]);
    $event = azohoRefund(5000, ['lines' => [['line_key' => 'l1', 'amount_minor' => 5000, 'quantity' => '1']]]);
    $this->fake->inject(Fault::timeout(), 'POST', '/books/v3/creditnotes/*/refunds');
    expect(($this->refund)($event)->kind)->toBe(DeliveryOutcome::RETRY);
    $this->shop->orders['813'] = azohoTwoLineOrder(['status' => $after]);

    expect(($this->refund)($event)->receipt)->toMatchArray($expected)
        ->and(($this->records)('creditnotes'))->toHaveCount(1);
})->with([
    'cancelled since' => [1, 9, ['amount' => '50.00', 'applied' => null, 'refunded' => '50.00']],
    'taken back since' => [9, 1, ['amount' => '123.00', 'applied' => '73.00', 'refunded' => '50.00']],
]);

it('pays nothing out when the payment is gone from Zoho since the credit note was made', function () {
    ($this->partlyPaid)(5000, ['status' => 9]);
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/creditnotes');
    ($this->refund)(azohoRefund(5000));
    ($this->edit)(['payment_made' => 0.0, 'balance' => 123.0]);
    $gone = ($this->refund)(azohoRefund(5000));
    ($this->edit)(['payment_made' => 50.0, 'balance' => 73.0]);

    expect([$gone->kind, $gone->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_REFUND_UNPAID'])
        ->and(($this->refund)(azohoRefund(5000))->receipt)->toMatchArray(['applied' => '73.00', 'refunded' => '50.00'])
        ->and(($this->sent)())->toBe([1, 1, 1]);
});

it('applies no less than planned when somebody paid the invoice since the credit note was made', function () {
    ($this->partlyPaid)(5000, ['status' => 9]);
    $this->fake->inject(Fault::timeout(), 'POST', '/books/v3/creditnotes/*/invoices');
    ($this->refund)(azohoRefund(5000));
    ($this->edit)(['payment_made' => 60.0, 'balance' => 63.0]);
    $outcome = ($this->refund)(azohoRefund(5000));

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_CREDITNOTE_CHANGED'])
        ->and(array_column(($this->records)('creditnote_refunds'), 'amount'))->toBe([50.0])
        ->and(($this->records)('invoices')[0]['credits_applied'])->toEqual(0.0);
});

it('leaves the invoice of a cancelled order to a person when its balance is not what payments and credits leave', function (array $edit, string $code) {
    ($this->partlyPaid)(5000, ['status' => 9]);
    ($this->edit)($edit);
    $outcome = ($this->refund)(azohoRefund(5000));

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, $code])->and(($this->sent)())->toBe([0, 0, 0]);
})->with([
    'a part written off' => [['write_off_amount' => 3.0, 'balance' => 70.0], 'AZOHO_POLICY_CREDITS_UNCLEAR'],
    'no balance told' => [['balance' => null], 'AZOHO_POLICY_CREDITS_UNCLEAR'],
    'credits by hand' => [['credits_applied' => 3.0, 'balance' => 70.0], 'AZOHO_CREDITNOTE_PARTIAL_NEEDS_DECISION'],
]);

it('finishes the credit note an older version made for all that was paid the old way', function () {
    $this->shop->orders['813'] = azohoTwoLineOrder();
    ($this->partlyPaid)(5000);
    $outcome = ($this->legacy)(azohoRefund(5000, ['lines' => [['line_key' => 'l1', 'amount_minor' => 5000, 'quantity' => '1']]]));

    expect($outcome->receipt)->toMatchArray(['amount' => '50.00', 'applied' => '50.00', 'refunded' => null])
        ->and(($this->records)('invoices')[0]['balance'])->toEqual(23.0)
        ->and(($this->sent)())->toBe([1, 1, 0]);
});

it('finishes a credit note of an older version the old way', function (bool $applied) {
    $package = ['refund' => ['partial_mode' => 'single_line']];
    ($this->map)(MappingDomains::ACCOUNT, 'refund_line', azohoRefundItem($this->services, $this->connection));
    ($this->pay)(($this->capture)(10000));
    $outcome = ($this->legacy)(azohoRefund(6000), $package, function () use ($applied, $package) {
        if ($applied) {
            $this->fake->inject(Fault::timeout(), 'POST', '/books/v3/creditnotes/*/refunds');
            expect(($this->refund)(azohoRefund(6000), $package)->kind)->toBe(DeliveryOutcome::RETRY);
        }
        // The plan of today would be another one.
        $this->shop->orders['813'] = azohoSimpleOrder(['status' => 9]);
    });
    [$invoice] = ($this->records)('invoices');
    // 63 of the 100 paid is still there: 37 went back as money.
    $rest = ($this->refund)(azohoRefund(6300, ['fact_id' => 'rest']), $package);

    expect($outcome->receipt)->toMatchArray(['amount' => '60.00', 'applied' => '23.00', 'refunded' => '37.00'])
        ->and($invoice['credits_applied'])->toEqual(23.0)
        ->and($rest->receipt)->toMatchArray(['amount' => '63.00', 'applied' => null, 'refunded' => '63.00'])
        ->and(($this->records)('creditnotes'))->toHaveCount(2);
})->with(['before its application' => false, 'between its application and its refund' => true]);

it('makes one credit note, application and refund however often and however interrupted the refund is delivered', function (Closure $interrupt) {
    $package = [];
    ($this->partlyPaid)(5000, ['status' => 9]);
    $event = azohoRefund(5000);
    $interrupt($this, $event, $package);

    foreach (range(1, 4) as $_) {
        $last = ($this->refund)($event, $package);
    }

    expect($last->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($last->receipt)->toMatchArray(['amount' => '123.00', 'applied' => '73.00', 'refunded' => '50.00'])
        ->and(($this->records)('creditnotes'))->toHaveCount(1)
        ->and(($this->records)('creditnote_refunds'))->toHaveCount(1)
        ->and(($this->records)('invoices')[0]['credits_applied'])->toBe(73.0)
        ->and(($this->sent)())->toBe([1, 1, 1])
        ->and(DB::table('azoho_documents')->where('doc_type', 'credit_note')->pluck('status')->all())->toBe(['closed']);
})->with([
    'repeated' => [fn () => null],
    'answer of the create lost' => [fn ($t) => $t->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/creditnotes')],
    'answer of the create unreadable' => [fn ($t) => $t->fake->inject(Fault::invalidJson(), 'POST', '/books/v3/creditnotes')],
    'answer of the application lost' => [fn ($t) => $t->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/creditnotes/*/invoices')],
    'answer of the refund lost' => [fn ($t) => $t->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/creditnotes/*/refunds')],
    'the reference lost' => [function ($t, $event, $package) {
        ($t->refund)($event, $package);
        DB::table('afina_external_refs')->where('entity_type', RefundExporter::ENTITY)->delete();
    }],
    'the run ended before it was marked as done' => [function ($t, $event, $package) {
        ($t->refund)($event, $package);
        $row = DB::table('afina_external_refs')->where('entity_type', RefundExporter::ENTITY)->first();
        DB::table('afina_external_refs')->where('id', $row->id)->update(['metadata' => json_encode(array_diff_key(json_decode($row->metadata, true), ['applied' => 1, 'refunded' => 1, 'refund_id' => 1, 'settled' => 1]))]);
    }],
]);

it('sends a step again that never reached Zoho', function (string $path, array $sent) {
    $package = [];
    ($this->partlyPaid)(5000, ['status' => 9]);
    $event = azohoRefund(5000);
    $this->fake->inject(Fault::timeout(), 'POST', $path);
    $first = ($this->refund)($event, $package);
    $second = ($this->refund)($event, $package);

    expect([$first->kind, $second->kind])->toBe([DeliveryOutcome::RETRY, DeliveryOutcome::SUCCEEDED])
        ->and(($this->records)('creditnotes'))->toHaveCount(1)
        ->and(($this->records)('creditnote_refunds'))->toHaveCount(1)
        ->and(($this->records)('invoices')[0]['credits_applied'])->toBe(73.0)
        ->and(($this->sent)())->toBe($sent);
})->with([
    'create' => ['/books/v3/creditnotes', [2, 1, 1]],
    'application' => ['/books/v3/creditnotes/*/invoices', [1, 2, 1]],
    'refund' => ['/books/v3/creditnotes/*/refunds', [1, 1, 2]],
]);

it('asks instead of sending again when Zoho does not tell what became of a lost step', function (string $path, Closure $meanwhile, array $sent) {
    $package = [];
    ($this->partlyPaid)(5000, ['status' => 9]);
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', $path);
    $event = azohoRefund(5000);
    ($this->refund)($event, $package);
    $meanwhile($this->fake);

    foreach (range(1, 3) as $_) {
        $outcome = ($this->refund)($event, $package);
        expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_OPERATION_IN_DOUBT_AMBIGUOUS']);
    }

    expect(($this->sent)())->toBe($sent);
})->with([
    'two credit notes have the reference' => ['/books/v3/creditnotes', function ($fake) {
        $notes = &azohoBooksRecords($fake, 'creditnotes');
        $notes['777'] = ['creditnote_id' => '777'] + $notes[array_key_first($notes)];
    }, [1, 0, 0]],
    'the invoice was paid meanwhile' => ['/books/v3/creditnotes/*/invoices', function ($fake) {
        $invoices = &azohoBooksRecords($fake, 'invoices');
        $notes = &azohoBooksRecords($fake, 'creditnotes');
        $notes[array_key_first($notes)]['balance'] = 10.0;
        $invoices[array_key_first($invoices)]['balance'] = 0.0;
    }, [1, 1, 1]],
    'the refund was changed by hand' => ['/books/v3/creditnotes/*/refunds', function ($fake) {
        $refunds = &azohoBooksRecords($fake, 'creditnote_refunds');
        $refunds[array_key_first($refunds)]['reference_number'] = 'by hand';
    }, [1, 0, 1]],
]);

it('copies the currency and the exchange rate of the invoice', function (string $source, bool $refundRate) {
    $this->shop->orders['813'] = azohoSimpleOrder(['currency' => 'CZK', 'total' => new Money(12300, 'CZK'), 'lines' => [azohoLine(['unitPrice' => new Money(10000, 'CZK'), 'lineTotal' => new Money(10000, 'CZK')])]]);
    $fx = ['fx' => ['source' => 'fixed', 'fixed_rates' => ['CZK' => 0.04], 'payment_rate_source' => $source]];
    ($this->pay)(azohoCapture(['813'], ['currency' => 'CZK']), $fx);
    ($this->refund)(azohoRefund(12300, ['currency' => 'CZK']), $fx);

    expect(($this->records)('creditnotes')[0])->toMatchArray(['currency_code' => 'CZK', 'exchange_rate' => 0.04])
        ->and(($this->records)('creditnote_refunds')[0]['exchange_rate'] ?? null)->toBe($refundRate ? 0.04 : null);
})->with([['invoice', true], ['zoho', false]]);

it('makes no credit note in a foreign currency when Zoho does not tell the rate of the invoice', function () {
    $this->shop->orders['813'] = azohoSimpleOrder(['currency' => 'CZK', 'total' => new Money(12300, 'CZK'), 'lines' => [azohoLine(['unitPrice' => new Money(10000, 'CZK'), 'lineTotal' => new Money(10000, 'CZK')])]]);
    ($this->invoice)();
    $invoices = &azohoBooksRecords($this->fake, 'invoices');
    unset($invoices[array_key_first($invoices)]['exchange_rate']);
    $outcome = ($this->refund)(azohoRefund(12300, ['currency' => 'CZK']));

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_REFUND_RATE'])
        ->and(($this->sent)())->toBe([0, 0, 0]);
});

it('credits the lines a partial refund names, with the taxes of the invoice', function (array $lines, int $minor, array $expected) {
    $this->shop->orders['813'] = azohoTwoLineOrder();
    ($this->pay)(azohoCapture());
    // The taxes come from Zoho's invoice, not from the mappings as they are now.
    DB::table('afina_mappings')->where('domain', MappingDomains::TAX)->delete();
    $outcome = ($this->refund)(azohoRefund($minor, ['lines' => $lines]));
    [$creditNote] = ($this->records)('creditnotes');

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($creditNote['total'])->toEqual($minor / 100)
        ->and(array_map(fn ($line) => [$line['name'], $line['quantity'], $line['rate'], $line['discount'] ?? null, $line['tax_id']], $creditNote['line_items']))->toEqual($expected);
})->with([
    'a whole line' => [[['line_key' => 'l2', 'amount_minor' => 2000]], 2000, [['Hose', 1.0, 20.0, null, '9000000000111']]],
    'one of two pieces' => [[['line_key' => 'l1', 'amount_minor' => 5000, 'quantity' => '1']], 5000, [['Water filter RO 500', 1.0, 50.0, null, '9000000000111']]],
    'both lines, in the order of the invoice' => [[['line_key' => 'l2', 'amount_minor' => 2000], ['line_key' => 'l1', 'amount_minor' => 5000, 'quantity' => '1']], 7000,
        [['Water filter RO 500', 1.0, 50.0, null, '9000000000111'], ['Hose', 1.0, 20.0, null, '9000000000111']]],
]);

it('makes no credit note of lines it cannot tell for sure', function (array $lines, int $minor, ?Closure $change) {
    $this->shop->orders['813'] = azohoTwoLineOrder();
    ($this->pay)(azohoCapture());
    $change === null ?: $change($this);
    $outcome = ($this->refund)(azohoRefund($minor, ['lines' => $lines]), ['refund' => ['partial_mode' => 'single_line']]);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_CREDITNOTE_LINES_MISMATCH'])
        ->and(($this->sent)())->toBe([0, 0, 0]);
})->with([
    'unknown line' => [[['line_key' => 'l9', 'amount_minor' => 2000]], 2000, null],
    'less than the refund' => [[['line_key' => 'l2', 'amount_minor' => 2000]], 2300, null],
    'more than the line' => [[['line_key' => 'l2', 'amount_minor' => 2100, 'quantity' => '1']], 2100, null],
    'more pieces than the line' => [[['line_key' => 'l2', 'amount_minor' => 2000, 'quantity' => '2']], 2000, null],
    'pieces at another price than invoiced' => [[['line_key' => 'l1', 'amount_minor' => 4000, 'quantity' => '1']], 4000, null],
    'a part without its quantity' => [[['line_key' => 'l1', 'amount_minor' => 5000]], 5000, null],
    'the order changed since' => [[['line_key' => 'l2', 'amount_minor' => 2000]], 2000, fn ($t) => $t->shop->orders['813'] = azohoSimpleOrder(['lines' => [azohoLine(), azohoLine(['lineKey' => 'l2', 'name' => 'Other'])]])],
    'the invoice was edited in Zoho' => [[['line_key' => 'l2', 'amount_minor' => 2000]], 2000, function ($t) {
        $invoices = &azohoBooksRecords($t->fake, 'invoices');
        $invoices[array_key_first($invoices)]['line_items'][1]['rate'] = 21.0;
    }],
]);

it('leaves a partial refund without lines to the accountant', function () {
    ($this->pay)(azohoCapture());
    $outcome = ($this->refund)(azohoRefund(4000));

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_CREDITNOTE_PARTIAL_NEEDS_DECISION'])
        ->and(($this->sent)())->toBe([0, 0, 0]);
});

it('makes one mapped line with the refund tax of a partial refund when that is chosen', function () {
    $package = ['refund' => ['partial_mode' => 'single_line']];
    ($this->pay)(azohoCapture());
    $unmapped = ($this->refund)(azohoRefund(4000), $package);
    $item = azohoRefundItem($this->services, $this->connection);
    ($this->map)(MappingDomains::ACCOUNT, 'refund_line', $item);
    ($this->map)(MappingDomains::TAX, 'SK|*|b2c|refund', ['tax_id' => '9000000000112']);
    ($this->refund)(azohoRefund(4000), $package);
    [$creditNote] = ($this->records)('creditnotes');

    expect([$unmapped->kind, $unmapped->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_REFUND_LINE_UNMAPPED'])
        ->and(azohoSubjects($unmapped))->toContain(Consumers::mappingSubject('live'))
        ->and($creditNote)->toMatchArray(['total' => 40.0, 'is_inclusive_tax' => true])
        ->and($creditNote['line_items'])->toHaveCount(1)
        ->and($creditNote['line_items'][0])->toMatchArray(['item_id' => $item, 'name' => 'Refund', 'quantity' => 1.0, 'rate' => 40.0, 'tax_id' => '9000000000112']);
});

it('refuses a partial mode it does not build', function () {
    ($this->pay)(azohoCapture());
    $outcome = ($this->refund)(azohoRefund(4000), ['refund' => ['partial_mode' => 'proportional']]);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_CONFIG_REFUND_PARTIAL_MODE'])
        ->and(($this->sent)())->toBe([0, 0, 0]);
});

it('computes no net price for a part of an invoice without tax in its prices', function (array $refund) {
    $this->shop->orders['813'] = azohoOrder(['lines' => [azohoLine(['quantity' => '2', 'unitPrice' => new Money(5000, 'EUR')])], 'total' => new Money(12300, 'EUR')]);
    $net = ['prices_include_tax' => false, 'refund' => ['partial_mode' => 'single_line']];
    ($this->pay)(azohoCapture(), $net);
    $part = ($this->refund)(azohoRefund(6150, $refund), $net);
    $before = ($this->sent)();
    $whole = ($this->refund)(azohoRefund(12300, ['fact_id' => 'whole']), $net);

    expect(($this->records)('invoices')[0])->toMatchArray(['is_inclusive_tax' => false, 'total' => 123.0])
        ->and([$part->kind, $part->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_CREDITNOTE_NET_PRICES'])
        ->and($before)->toBe([0, 0, 0])
        ->and($whole->receipt)->toMatchArray(['refunded' => '123.00']);
})->with(['with lines' => [['lines' => [['line_key' => 'l1', 'amount_minor' => 6150, 'quantity' => '1']]]], 'without lines' => [[]]]);

it('does not copy an invoice with amounts outside its lines', function (array $outside) {
    ($this->pay)(azohoCapture());
    $invoices = &azohoBooksRecords($this->fake, 'invoices');
    $id = array_key_first($invoices);
    $invoices[$id] = $outside + $invoices[$id];
    $outcome = ($this->refund)(azohoRefund());

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_CREDITNOTE_NOT_COPYABLE'])
        ->and(($this->sent)())->toBe([0, 0, 0]);
})->with([[['shipping_charge' => 5.0]], [['adjustment' => -0.01]], [['discount_type' => 'entity_level', 'discount' => '10%']]]);

it('credits no named line of an invoice with a discount outside its lines', function (mixed $discount, string $kind, string $code) {
    $this->shop->orders['813'] = azohoTwoLineOrder();
    ($this->pay)(azohoCapture());
    $invoices = &azohoBooksRecords($this->fake, 'invoices');
    $id = array_key_first($invoices);
    $invoices[$id] = ['discount_type' => 'entity_level', 'discount' => $discount] + $invoices[$id];
    $outcome = ($this->refund)(azohoRefund(2000, ['lines' => [['line_key' => 'l2', 'amount_minor' => 2000]]]));

    expect([$outcome->kind, $outcome->code])->toBe([$kind, $code])
        ->and(count(($this->records)('creditnotes')))->toBe($code === '' ? 1 : 0);
})->with([['10%', DeliveryOutcome::PARKED, 'AZOHO_CREDITNOTE_NOT_COPYABLE'], [5.0, DeliveryOutcome::PARKED, 'AZOHO_CREDITNOTE_NOT_COPYABLE'], [0, DeliveryOutcome::SUCCEEDED, '']]);

it('never credits more than the invoice', function (Closure $before, string $kind, string $code = 'AZOHO_POLICY_CREDIT_EXCEEDS_INVOICE') {
    ($this->map)(MappingDomains::ACCOUNT, 'refund_line', azohoRefundItem($this->services, $this->connection));
    ($this->pay)(azohoCapture());
    $before($this);
    $count = count(($this->records)('creditnotes'));
    $outcome = ($this->refund)(azohoRefund(6000, ['fact_id' => 'last']), ['refund' => ['partial_mode' => 'single_line']]);

    expect($outcome->kind)->toBe($kind)
        ->and($outcome->code)->toBe($kind === DeliveryOutcome::PARKED ? $code : '')
        ->and(($this->records)('creditnotes'))->toHaveCount($count + ($kind === DeliveryOutcome::PARKED ? 0 : 1));
})->with([
    'the rest is enough' => [fn ($t) => ($t->refund)(azohoRefund(6300), ['refund' => ['partial_mode' => 'single_line']]), DeliveryOutcome::SUCCEEDED],
    'one cent is missing' => [fn ($t) => ($t->refund)(azohoRefund(6301), ['refund' => ['partial_mode' => 'single_line']]), DeliveryOutcome::PARKED],
    'another credit note may be in Zoho already' => [function ($t) {
        $t->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/creditnotes');
        ($t->refund)(azohoRefund(6301), ['refund' => ['partial_mode' => 'single_line']]);
    }, DeliveryOutcome::PARKED, 'AZOHO_REFUND_CREDIT_NOTE_RUNNING'],
    'another one was refused by Zoho' => [function ($t) {
        $t->fake->inject(Fault::invalidJson(400), 'POST', '/books/v3/creditnotes');
        ($t->refund)(azohoRefund(6301), ['refund' => ['partial_mode' => 'single_line']]);
    }, DeliveryOutcome::SUCCEEDED],
    'the other one was voided in Zoho' => [function ($t) {
        ($t->refund)(azohoRefund(6301), ['refund' => ['partial_mode' => 'single_line']]);
        $notes = &azohoBooksRecords($t->fake, 'creditnotes');
        $notes[array_key_first($notes)]['status'] = 'void';
        // Before aFina 0.1.84 the ledger cannot withdraw a correction, so the voided credit note keeps its room (docs/refunds.md).
    }, ...(method_exists(CorrectionLedger::class, 'withdraw') ? [DeliveryOutcome::SUCCEEDED] : [DeliveryOutcome::PARKED, 'AZOHO_REFUND_LEDGER_REFUSED'])],
    'credits were applied by hand' => [function ($t) {
        $invoices = &azohoBooksRecords($t->fake, 'invoices');
        $invoices[array_key_first($invoices)]['credits_applied'] = 63.01;
    }, DeliveryOutcome::PARKED],
]);

/** Changes the only invoice in Zoho by hand: what is applied to it, and what is left to pay. */
function azohoHandCredits(FakeZohoBooks $fake, float $applied): void
{
    $invoices = &azohoBooksRecords($fake, 'invoices');
    $invoice = &$invoices[array_key_first($invoices)];
    $invoice['credits_applied'] = $applied;
    $invoice['balance'] = round($invoice['total'] - $invoice['payment_made'] - $applied, 2);
}

/** Changes the first credit note in Zoho by hand. */
function azohoHandNote(FakeZohoBooks $fake, array $change): void
{
    $notes = &azohoBooksRecords($fake, 'creditnotes');
    $id = array_key_first($notes);
    $notes[$id] = $change + $notes[$id];
}

it('looks again by itself while another credit note of a cancelled order is not settled, and credits the rest once after it', function () {
    $package = ['refund' => ['partial_mode' => 'single_line']];
    ($this->map)(MappingDomains::ACCOUNT, 'refund_line', azohoRefundItem($this->services, $this->connection));
    ($this->pay)(azohoCapture());
    $this->shop->orders['813'] = azohoSimpleOrder(['status' => 9, 'paymentStatus' => 6]);
    $this->fake->inject(Fault::serverError(), 'POST', '/books/v3/creditnotes/*/refunds');
    $first = ($this->refund)(azohoRefund(6000), $package);
    $last = fn () => ($this->refund)(azohoRefund(6300, ['fact_id' => 'last']), $package);
    $wait = $last();

    expect($first->kind)->not->toBe(DeliveryOutcome::SUCCEEDED)
        ->and([$wait->kind, $wait->code, $wait->wakeAt?->format('H:i:s')])->toBe([DeliveryOutcome::PARKED, 'AZOHO_REFUND_CREDIT_NOTE_RUNNING', '10:01:00'])
        ->and(($this->records)('creditnotes'))->toHaveCount(1)
        ->and(azohoLater(900, fn () => ($this->refund)(azohoRefund(6000), $package))->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and([$last()->kind, $last()->kind])->toBe([DeliveryOutcome::SUCCEEDED, DeliveryOutcome::SUCCEEDED])
        ->and(($this->records)('creditnotes'))->toHaveCount(2);
});

it('looks again by itself while another credit note of the invoice is on its way, and tells the final answer after it', function (int $other, int $age, string $wake, string $after, int $notes) {
    $package = ['refund' => ['partial_mode' => 'single_line']];
    ($this->map)(MappingDomains::ACCOUNT, 'refund_line', azohoRefundItem($this->services, $this->connection));
    ($this->pay)(azohoCapture());
    // The other credit note reached Zoho, or not, and its answer was lost.
    $this->fake->inject($after === '' ? Fault::timeout() : Fault::timeoutAfterWrite(), 'POST', '/books/v3/creditnotes');
    ($this->refund)(azohoRefund($other), $package);
    $this->fake->advance($age);
    $last = fn () => ($this->refund)(azohoRefund(6000, ['fact_id' => 'last']), $package);
    $waits = [$last(), $last()];

    foreach ($waits as $wait) {
        expect([$wait->kind, $wait->code, $wait->wakeAt?->format('H:i:s'), $wait->until])->toBe([DeliveryOutcome::PARKED, 'AZOHO_REFUND_CREDIT_NOTE_RUNNING', $wake, null]);
    }

    if ($after === '') {
        // Zoho never got it, and refuses it when it is sent again.
        $this->fake->inject(Fault::invalidJson(400), 'POST', '/books/v3/creditnotes');
        azohoLater(900, fn () => ($this->refund)(azohoRefund($other), $package));
    } else {
        expect(($this->refund)(azohoRefund($other), $package)->kind)->toBe(DeliveryOutcome::SUCCEEDED);
    }

    expect($last()->code)->toBe($after)->and(($this->records)('creditnotes'))->toHaveCount($notes);
})->with([
    'it takes the room' => [6301, 0, '10:01:00', 'AZOHO_POLICY_CREDIT_EXCEEDS_INVOICE', 1],
    'it takes the room, and its answer is long lost' => [6301, 700, '11:11:40', 'AZOHO_POLICY_CREDIT_EXCEEDS_INVOICE', 1],
    'it gives the room back' => [6301, 0, '10:01:00', '', 1],
]);

it('counts credits applied by hand beside the credit notes that still stand', function (int $paid, array $made, Closure $byHand, int $minor, ?string $code, bool $legacy = false) {
    $package = ['refund' => ['partial_mode' => 'single_line']];
    ($this->map)(MappingDomains::ACCOUNT, 'refund_line', azohoRefundItem($this->services, $this->connection));
    ($this->pay)(($this->capture)($paid));

    foreach ($made as $n => $amount) {
        expect(($legacy ? $this->legacy : $this->refund)(azohoRefund($amount, ['fact_id' => "made-{$n}"]), $package)->kind)->toBe(DeliveryOutcome::SUCCEEDED);
    }

    $byHand($this);
    $sent = ($this->sent)()[0];
    // Delivered twice: what the first run learned must not change the answer.
    $outcomes = array_map(fn () => ($this->refund)(azohoRefund($minor, ['fact_id' => 'last']), $package), range(1, 2));

    expect(array_map(fn ($outcome) => $outcome->code, $outcomes))->toBe([$code ?? '', $code ?? ''])
        ->and($outcomes[0]->kind)->toBe($code === null ? DeliveryOutcome::SUCCEEDED : DeliveryOutcome::PARKED)
        ->and(($this->sent)()[0] - $sent)->toBe($code === null ? 1 : 0);
})->with(function () {
    $exceeds = 'AZOHO_POLICY_CREDIT_EXCEEDS_INVOICE';
    $unclear = 'AZOHO_POLICY_CREDITS_UNCLEAR';
    $void = ['status' => 'void', 'balance' => 0.0];
    $replace = fn (?array $change, float $applied) => function ($t) use ($change, $applied) {
        if ($change === null) {
            $notes = &azohoBooksRecords($t->fake, 'creditnotes');
            unset($notes[array_key_first($notes)]);
        } else {
            azohoHandNote($t->fake, $change);
        }

        azohoHandCredits($t->fake, $applied);
    };

    return [
        // The invoice is of 123.00.
        'voided, the rest is enough' => [6000, [6000], $replace($void, 63.0), 6000, null],
        'voided, one cent is missing' => [6000, [6000], $replace($void, 63.01), 6000, $exceeds],
        'deleted, the rest is enough' => [6000, [6000], $replace(null, 63.0), 6000, null],
        'deleted, one cent is missing' => [6000, [6000], $replace(null, 63.01), 6000, $exceeds],
        // No more than the voided credit note leaves in aFina's correction ledger, which still counts it.
        'voided beside one that stands, the rest is enough' => [7000, [4000, 3000], $replace($void, 53.0), 4000, null],
        'voided beside one that stands, one cent is missing' => [7000, [4000, 3000], $replace($void, 53.01), 4000, $exceeds],
        'partly applied, the rest is enough' => [10000, [6000], fn () => null, 6300, null, true],
        'partly applied, one cent is missing' => [10000, [6000], fn () => null, 6301, $exceeds, true],
        'partly applied beside one by hand, the rest is enough' => [9000, [6000], fn ($t) => azohoHandCredits($t->fake, 36.0), 6000, null, true],
        'partly applied beside one by hand, one cent is missing' => [9000, [6000], fn ($t) => azohoHandCredits($t->fake, 36.01), 6000, $exceeds, true],
        'application undone, another credit in its place' => [6000, [6000], $replace(['status' => 'open', 'balance' => 60.0], 63.0), 5300, $unclear, true],
        'partial application undone, another credit in its place' => [10000, [6000], $replace(['status' => 'open', 'balance' => 23.0], 23.0), 6300, $unclear, true],
        'less applied than aZoho applied' => [6000, [6000], fn ($t) => azohoHandCredits($t->fake, 59.99), 6000, $unclear, true],
        'applied credits not told' => [6000, [], function ($t) {
            $invoices = &azohoBooksRecords($t->fake, 'invoices');
            unset($invoices[array_key_first($invoices)]['credits_applied']);
        }, 6000, $unclear],
        'voided, then opened again' => [12300, [6000], function ($t) use ($replace, $void) {
            $replace($void, 0.0)($t);
            ($t->refund)(azohoRefund(100, ['fact_id' => 'meanwhile']), ['refund' => ['partial_mode' => 'single_line']]);
            azohoHandNote($t->fake, ['status' => 'open', 'balance' => 60.0]);
        }, 12200, $unclear],
    ];
});

it('reads the invoice again when another refund of it was applied meanwhile', function (float $byHand, int $minor, string $code) {
    $package = ['refund' => ['partial_mode' => 'single_line']];
    ($this->map)(MappingDomains::ACCOUNT, 'refund_line', azohoRefundItem($this->services, $this->connection));
    ($this->pay)(($this->capture)($minor - $minor % 100));
    azohoHandCredits($this->fake, $byHand);
    $meanwhile = null;
    DB::listen(function ($query) use (&$meanwhile, $package) {
        // Between the invoice as read for this refund and the credit notes counted against it.
        if ($meanwhile === null && str_contains($query->sql, 'azoho_documents') && preg_match('~/invoices/\d+$~', (string) $this->fake->lastCall()?->path) === 1) {
            $meanwhile = false;
            // Only the way of an older version puts a credit on the invoice here.
            $meanwhile = ($this->legacy)(azohoRefund(3000, ['fact_id' => 'meanwhile']), $package);
        }
    });
    $outcome = ($this->refund)(azohoRefund($minor), $package);

    expect($meanwhile?->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->code)->toBe($code)
        ->and(($this->records)('creditnotes'))->toHaveCount($code === '' ? 2 : 1);
})->with([
    'nothing by hand' => [0.0, 9300, ''],
    'beside a credit by hand, the rest is enough' => [40.0, 5300, ''],
    'beside a credit by hand, one cent is missing' => [40.0, 5301, 'AZOHO_POLICY_CREDIT_EXCEEDS_INVOICE'],
]);

it('waits for the invoice of an order that is invoiced later', function () {
    $outcome = ($this->refund)(azohoRefund(), ['payments' => ['defer_max_days' => 10]]);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_REFUND_INVOICE_MISSING'])
        ->and($outcome->until?->format('Y-m-d'))->toBe('2026-12-20')
        ->and(azohoSubjects($outcome))->toContain(Consumers::invoiceSubject('scommerce', '813'));

    ($this->invoice)();
    ($this->pay)(azohoCapture());
    expect(($this->refund)(azohoRefund())->kind)->toBe(DeliveryOutcome::SUCCEEDED);
});

it('has nothing to credit for an order cancelled before its invoice', function () {
    $this->shop->orders['813'] = azohoSimpleOrder(['status' => 9]);

    expect(($this->refund)(azohoRefund())->receipt)->toBe(['skipped' => 'azoho.order.not_exportable', 'order' => '813'])
        ->and($this->fake->records('invoices'))->toBe([]);
});

it('makes no credit note of an invoice that is a draft, void or deleted', function (Closure $change, string $code) {
    ($this->invoice)();
    $change($this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices']);
    $outcome = ($this->refund)(azohoRefund());

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, $code])
        ->and(($this->sent)())->toBe([0, 0, 0]);
})->with([
    'draft' => [function (array &$invoices) { $invoices[array_key_first($invoices)]['status'] = 'draft'; }, 'AZOHO_POLICY_REFUND_ON_DRAFT'],
    'void' => [function (array &$invoices) { $invoices[array_key_first($invoices)]['status'] = 'void'; }, 'AZOHO_POLICY_REFUND_ON_VOID'],
    'deleted' => [function (array &$invoices) { $invoices = []; }, 'AZOHO_POLICY_REFUND_INVOICE_DELETED'],
]);

it('makes no credit note in another currency than the invoice, or without the mappings to refund it', function (array $refund, ?string $unmapped, string $code) {
    ($this->pay)(azohoCapture());
    $unmapped === null ?: DB::table('afina_mappings')->where('domain', $unmapped)->delete();
    $outcome = ($this->refund)(azohoRefund(12300, $refund));

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, $code])
        ->and(($this->sent)())->toBe([0, 0, 0]);
})->with([
    'currency' => [['currency' => 'CZK'], null, 'AZOHO_REFUND_CURRENCY_MISMATCH'],
    'mode' => [[], MappingDomains::PAYMENT_MODE, 'AZOHO_PAYMENT_MODE_UNMAPPED'],
    'account' => [[], MappingDomains::DEPOSIT_ACCOUNT, 'AZOHO_DEPOSIT_ACCOUNT_UNMAPPED'],
]);

it('settles no credit note that is not for the money of the refund, and goes on once it is', function (array $change, string $code) {
    ($this->pay)(azohoCapture());
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/creditnotes');
    ($this->refund)(azohoRefund());
    $notes = &azohoBooksRecords($this->fake, 'creditnotes');
    $id = array_key_first($notes);
    $right = $notes[$id];
    $notes[$id] = $change + $right;
    $outcome = ($this->refund)(azohoRefund());
    $sent = ($this->sent)();
    $notes[$id] = $right;

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, $code])
        ->and($sent)->toBe([1, 0, 0])
        ->and(($this->refund)(azohoRefund())->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->sent)())->toBe([1, 0, 1]);
})->with([
    'total' => [['total' => 122.99, 'balance' => 122.99], 'AZOHO_CREDITNOTE_MISMATCH'],
    'customer' => [['customer_id' => '42'], 'AZOHO_CREDITNOTE_MISMATCH'],
    'draft' => [['status' => 'draft'], 'AZOHO_CREDITNOTE_DRAFT'],
    'void' => [['status' => 'void'], 'AZOHO_CREDITNOTE_CHANGED'],
    'used by hand' => [['balance' => 100.0], 'AZOHO_CREDITNOTE_CHANGED'],
]);

it('keeps the delivery waiting when Zoho has the credit note and refuses to apply it', function () {
    ($this->partlyPaid)(5000, ['status' => 9]);
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/creditnotes');
    ($this->refund)(azohoRefund(5000));
    $invoices = &azohoBooksRecords($this->fake, 'invoices');
    $id = array_key_first($invoices);
    $invoices[$id]['status'] = 'draft';
    $refused = ($this->refund)(azohoRefund(5000));
    $invoices[$id]['status'] = 'sent';

    expect([$refused->kind, $refused->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_CREDITNOTE_SETTLEMENT_REFUSED'])
        ->and(($this->refund)(azohoRefund(5000))->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        // The application was asked for twice, the refund before it once.
        ->and(($this->sent)())->toBe([1, 2, 1]);
});

it('credits every order of a refund with its own share', function () {
    $this->shop->orders['814'] = azohoSimpleOrder(['localId' => '814', 'reference' => 'DEMO-814', 'customerId' => '99', 'customer' => ['type' => 'person', 'name' => 'Other Buyer', 'email' => 'other.buyer@example.test']]);
    ($this->pay)(azohoCapture());
    $share = fn (string $id, int $minor = 12300) => ['commerce_source' => 'scommerce', 'order_local_id' => $id, 'amount_minor' => $minor];
    $event = azohoRefund(24600, ['allocations' => [$share('813'), $share('814')]]);
    // The second order is invoiced later; the first does not wait for it.
    $first = ($this->refund)($event);
    ($this->pay)(azohoCapture(['814'], ['fact_id' => 'other', 'provider_ref' => 'ch_demo_2']));
    $outcome = ($this->refund)($event);
    $notes = ($this->records)('creditnotes');

    expect([$first->kind, $first->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_REFUND_INVOICE_MISSING'])
        ->and($first->until)->not->toBeNull()
        ->and(azohoSubjects($first))->toContain(Consumers::invoiceSubject('scommerce', '814'))
        ->and(array_column($outcome->receipt['orders'], 'order'))->toBe(['813', '814'])
        ->and(array_column($notes, 'customer_id'))->toBe(array_column(($this->records)('invoices'), 'customer_id'))
        ->and(array_unique(array_column($notes, 'reference_number')))->toHaveCount(2)
        ->and(max(array_map(strlen(...), array_column($notes, 'reference_number'))))->toBeLessThanOrEqual(50)
        ->and(($this->sent)())->toBe([2, 0, 2]);
});

it('does not let the deadline of a waiting order end the delivery while another order can be corrected', function (array $ids) {
    foreach (['814', '815'] as $id) {
        $this->shop->orders[$id] = azohoSimpleOrder(['localId' => $id, 'reference' => 'DEMO-' . $id]);
    }
    // 813 has an invoice and needs a decision on its partial refund; 814 and 815 have no invoice yet.
    ($this->invoice)('813');
    $refund = fn (array $ids) => ($this->refund)(azohoRefund(100 * count($ids), ['allocations' => array_map(
        fn (string $id) => ['commerce_source' => 'scommerce', 'order_local_id' => $id, 'amount_minor' => 100], $ids)]), ['payments' => ['defer_max_days' => 10]]);
    $mixed = $refund($ids);
    $waiting = $refund(['814', '815']);

    expect($mixed->kind)->toBe(DeliveryOutcome::PARKED)
        ->and($mixed->until)->toBeNull()
        ->and(azohoSubjects($mixed))->toContain(Consumers::invoiceSubject('scommerce', '814'), Consumers::mappingSubject('live'),
            ['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => '813'], ['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => '814'])
        // Orders that all only wait keep the configured deadline.
        ->and($waiting->until?->format('Y-m-d'))->toBe('2026-12-20');
})->with(['waiting order first' => [['814', '813']], 'waiting order last' => [['813', '814']]]);

it('parks a refund that does not say how much is for each of its orders', function () {
    $this->shop->orders['814'] = azohoSimpleOrder(['localId' => '814', 'reference' => 'DEMO-814']);
    ($this->pay)(azohoCapture(['813', '814']));
    $outcome = ($this->refund)(azohoRefund(12300, ['allocations' => [['commerce_source' => 'scommerce', 'order_local_id' => '813'], ['commerce_source' => 'scommerce', 'order_local_id' => '814']]]));

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_SPLIT_REFUND'])
        ->and(($this->sent)())->toBe([0, 0, 0]);
});

it('makes no credit note and no task for a refund that only follows the accounting service, but one for any other', function (string $mode) {
    if (!class_exists(MirroredRefunds::class)) {
        $this->markTestSkipped('This aFina does not tell such refunds.');
    }

    ($this->pay)(azohoCapture());
    $row = static fn (string $table, array $values): array => $values + array_map(static fn (array $c) => str_contains($c['type_name'], 'int') ? 0 : (str_contains($c['type_name'], 'date') ? '2026-12-11 10:00:00' : ''),
        array_column(array_filter(Schema::getColumns($table), static fn (array $c) => !$c['nullable'] && !$c['auto_increment'] && $c['default'] === null), null, 'name'));
    $money = DB::table(ExternalMoneyLedger::TABLE)->insertGetId($row(ExternalMoneyLedger::TABLE, ['source' => 'zoho']));
    DB::table(ExternalMoneyLedger::EVENTS)->insert($row(ExternalMoneyLedger::EVENTS, ['money_id' => $money, 'seq' => 1, 'refund_uuid' => 'b7f0c1d2-0000-4000-8000-000000000009']));

    expect(($this->refund)(azohoRefund(12300, ['refund_id' => 'b7f0c1d2-0000-4000-8000-000000000009']), ['refund' => ['export' => $mode]])->receipt)->toBe(['skipped' => 'follows_accounting_service'])
        ->and(($this->sent)())->toBe([0, 0, 0])
        ->and(DB::table(AccountantRefunds::TABLE)->count())->toBe(0)
        // The reason decides nothing: anybody can write one.
        ->and(($this->refund)(azohoRefund(12300, ['refund_id' => 'b7f0c1d2-0000-4000-8000-000000000008', 'reason' => 'external_money_reversed']), ['refund' => ['export' => $mode]])->receipt)
        ->not->toBe(['skipped' => 'follows_accounting_service']);
})->with(['auto', 'accountant', 'off']);

it('asks Zoho only every hour while a stuck credit note holds the room, also right after another one was finished', function () {
    $package = ['refund' => ['partial_mode' => 'single_line']];
    ($this->map)(MappingDomains::ACCOUNT, 'refund_line', azohoRefundItem($this->services, $this->connection));
    ($this->pay)(azohoCapture());
    $this->fake->inject(Fault::timeout(), 'POST', '/books/v3/creditnotes');
    ($this->refund)(azohoRefund(5000), $package);
    $this->fake->advance(900);
    $finished = ($this->refund)(azohoRefund(1000, ['fact_id' => 'finished']), $package);
    $wait = ($this->refund)(azohoRefund(7000, ['fact_id' => 'last']), $package);

    expect($finished->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and([$wait->kind, $wait->code, $wait->wakeAt?->format('H:i:s')])->toBe([DeliveryOutcome::PARKED, 'AZOHO_REFUND_CREDIT_NOTE_RUNNING', '11:15:00']);
});

it('lets a refund wait while aFina is not migrated and cannot tell whether it needs a credit note', function (string $mode) {
    if (!class_exists(MirroredRefunds::class)) {
        $this->markTestSkipped('This aFina does not tell such refunds.');
    }

    ($this->pay)(azohoCapture());
    Schema::table(ExternalMoneyLedger::EVENTS, static fn ($table) => $table->renameColumn('refund_uuid', 'refund_away'));
    $waits = ($this->refund)(azohoRefund(), ['refund' => ['export' => $mode]]);
    $sent = ($this->sent)();
    $tasks = DB::table(AccountantRefunds::TABLE)->count();
    Schema::table(ExternalMoneyLedger::EVENTS, static fn ($table) => $table->renameColumn('refund_away', 'refund_uuid'));
    $done = ($this->refund)(azohoRefund(), ['refund' => ['export' => $mode]]);

    expect([$waits->kind, $waits->code, $waits->wakeAt !== null])->toBe([DeliveryOutcome::PARKED, 'AZOHO_REFUND_AFINA_NOT_MIGRATED', true])
        ->and([$sent, $tasks])->toBe([[0, 0, 0], 0])
        ->and($done->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($mode === 'auto' ? ($this->sent)()[0] : DB::table(AccountantRefunds::TABLE)->count())->toBe(1);
})->with(['auto', 'accountant']);

it('records the credit note in aFina, linked to the invoice it corrects and to Zoho', function () {
    ($this->pay)(azohoCapture());
    $receipt = ($this->refund)(azohoRefund())->receipt;
    $documents = new DocumentQueries();
    $find = fn (string $id) => $documents->findByExternal('zoho', $this->connection->id(), 'live', $id);
    $document = $find($receipt['creditnote_id']);
    $links = array_map(fn ($link) => [$link->type, $link->relation, $link->id], $document->links);
    $row = DB::table('azoho_documents')->where('doc_type', 'credit_note')->first();

    expect([$document->kind, $document->number, $document->status()])->toBe([LegalDocument::CREDIT_NOTE, $receipt['number'], 'issued'])
        ->and($document->totals->total->amount_minor)->toBe(12300)
        ->and($links)->toContain(['document', 'corrects', $find($receipt['invoice_id'])->id], ['order', 'order', '813'], ['payment', 'refund', 'a3f0c1d2-0000-4000-8000-000000000001'])
        ->and([$row->parent_zoho_id, $row->local_id, $row->role, $row->zoho_number])->toBe([$receipt['invoice_id'], '813', 'refund', $receipt['number']]);

    if (interface_exists(LinkingConnectionSource::class)) {
        $sources = new ConnectionSources();
        $sources->add(ZohoConnectionSource::make(azohoConnections(), fn () => $this->services['clients']));

        expect($sources->links($this->connection, $document)[0])->toBe(['label' => 'aZoho::global.link_credit_note',
            'url' => 'https://books.zoho.eu/app/' . FakeZohoBooks::ORGANIZATION_ID . '#/creditnotes/' . $receipt['creditnote_id']]);
    }
});

it('skips a refund that is history, pays no order or was collected by Zoho', function (array $payload, string $reason) {
    ($this->pay)(azohoCapture());

    expect(($this->refund)(azohoRefund(12300, $payload))->receipt)->toBe(['skipped' => $reason])
        ->and(($this->sent)())->toBe([0, 0, 0]);
})->with([[['backfill' => true], 'backfill'], [['allocations' => []], 'no_order'], [['provider' => 'zoho'], 'collected_by_zoho']]);
