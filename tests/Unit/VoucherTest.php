<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Commerce\OrderTotals;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\Internal\CaptureTreatment;
use Elcreator\aFina\Finance\Internal\InternalCapture;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\Internal\InternalRefund;
use Elcreator\aFina\Finance\Payments\PaymentQueries;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Mappings\MappingQuery;
use Elcreator\aFina\Mappings\MappingRepository;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\Reconciliation\ReconciliationQueries;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewSources;
use Elcreator\aZoho\Delivery\Consumers;
use Elcreator\aZoho\Delivery\PaymentsSubscriber;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Payments\PaymentRows;
use Elcreator\aZoho\Readiness\ReadinessItem;
use Elcreator\aZoho\Refunds\AccountantRefunds;
use Elcreator\aZoho\Review\Reviews;
use Elcreator\aZoho\Review\ZohoReviewSource;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Elcreator\aZoho\Support\Decimal;
use Elcreator\aZoho\Support\Lang;
use Elcreator\aZoho\Tax\TaxDecision;
use Elcreator\aZoho\Vouchers\OrderVouchers;
use Elcreator\aZoho\Vouchers\VoucherLines;
use Elcreator\aZoho\Vouchers\VoucherUses;
use Elcreator\aZoho\aZohoServiceProvider;
use Illuminate\Container\Container;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Support\Facades\DB;

const AZOHO_LIABILITY = '9000000000902';
const AZOHO_ZERO_TAX = ['tax_id' => '9000000000114', 'exemption_reason' => 'Taxed when the gift card was sold'];

/*
 * Gift cards that pay an order, with the events aFina's Finance stores for them, read as the payments consumer sees them.
 */
beforeEach(function () {
    if (!class_exists(CaptureTreatment::class)) {
        $this->markTestSkipped('This aFina carries no treatment.');
    }

    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $this->services = azohoServices($this->fake, azohoHttp($this->fake));
    $this->connection = azohoConnected($this->services, $this->fake);
    azohoInvoiceMappings($this->connection);
    $this->id = $this->connection->id();
    $this->shop = azohoShop([azohoSimpleOrder()]);
    $this->map = fn (string $domain, string $key, mixed $value) => azohoMapping($domain, $key, $value, $this->id);
    $providers = new ProviderRegistry();
    $providers->registerInternalSource('giftcard');
    $providers->registerInternalSource('scommerce');
    Container::getInstance()->instance(ProviderRegistry::class, $providers);

    $this->consume = function (?array $policy = null) use ($providers): void {
        $config = Container::getInstance()->make('config');
        $policy === null || $config->set('cms.settings.aFina.minimisation.recipients', [PaymentsSubscriber::consumer($this->id) => $policy]);
        $registry = new SubscriptionRegistry();
        (new Consumers(static fn () => throw new LogicException('Not delivered here.')))->register($registry, $config, [$this->connection]);
        Container::getInstance()->instance(Minimiser::class, Minimiser::fromConfig((array) $config->get('cms.settings.aFina.minimisation')));
        $this->finance = new InternalPayments($providers, new OutboxPublisher($registry, 'eu'));
    };
    ($this->consume)();
    $this->view = fn (string $event): IntegrationEvent => Container::getInstance()->make(Minimiser::class)
        ->project((new EventStore())->find($event), PaymentsSubscriber::consumer($this->id))->event;
    $this->capture = fn (int $minor, ?CaptureTreatment $treatment, string $ref, string $method = 'giftcard', string $orderType = 'order'): IntegrationEvent => ($this->view)(DB::transaction(fn () => $this->finance->capture(new InternalCapture(
        source: $treatment === null && $method !== 'giftcard' ? 'scommerce' : 'giftcard', reference: $ref, money: new Money($minor, 'EUR'), environment: 'live', ledgerKind: 'deposit',
        commerceSource: 'scommerce', orderLocalId: '813', methodCode: $method, orderLocalType: $orderType, occurredAt: '2026-12-09T12:00:00.000Z', treatment: $treatment)))->eventId);
    $this->card = fn (string $kind, int $minor, string $ref = 'use-1'): IntegrationEvent => ($this->capture)($minor,
        new CaptureTreatment(['promotional' => 'discount', 'unknown' => 'review'][$kind] ?? 'payment', $kind, 'movement-' . $ref), $ref);
    $this->cash = fn (int $minor, string $ref = 'cash-1'): IntegrationEvent => ($this->capture)($minor, null, $ref, 'cash');
    $this->back = fn (int $minor, string $of, string $source = 'giftcard'): IntegrationEvent => ($this->view)(DB::transaction(fn () => $this->finance->refund(new InternalRefund(
        source: $source, reference: 'back-' . $of, captureReference: $of, money: new Money($minor, 'EUR'), occurredAt: '2026-12-11T12:00:00.000Z')))->eventId);
    $this->deliver = function (IntegrationEvent $event, array $package = []): DeliveryOutcome {
        $delivery = azohoDelivery($this->services, $this->shop, $package);

        return $event->event_type === 'PaymentRefunded' ? $delivery->refund($this->id, $event) : $delivery->payment($this->id, $event);
    };
    $this->records = fn (string $collection): array => array_values($this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID][$collection]);
    $this->extra = fn (int $of = 0): array => array_map(static fn (array $line) => [$line['name'], $line['rate'], $line['tax_id']], array_values(array_filter(($this->records)('invoices')[$of]['line_items'],
        static fn (array $line) => str_contains($line['name'], 'gift card'))));
    $this->promotionalItem = fn () => ($this->map)(MappingDomains::ACCOUNT, VoucherLines::PROMOTIONAL_ITEM, AZOHO_SHIPPING_ITEM);
    $this->singleItem = fn () => ($this->map)(MappingDomains::ACCOUNT, VoucherLines::SINGLE_PURPOSE_ITEM, AZOHO_SHIPPING_ITEM);
    $this->netPrices = function (): void {
        azohoUnmap(MappingDomains::TAX, '*|*|*|*', $this->id);
        ($this->map)(MappingDomains::TAX, '*|*|*|*', ['tax_id' => '9000000000111', 'prices_include_tax' => false]);
    };
    $this->reviews = fn (): array => DB::table(Reviews::TABLE)->where('status', Reviews::OPEN)->pluck('code')->all();
});

it('exports the use of a multi-purpose card as a payment to its own account, never to the one of the other methods', function () {
    $event = ($this->card)('multi_purpose', 4000);
    $waits = ($this->deliver)($event);
    ($this->map)(MappingDomains::VOUCHER_ACCOUNT, 'multi_purpose', AZOHO_LIABILITY);
    $done = ($this->deliver)($event);
    [$invoice] = ($this->records)('invoices');
    [$payment] = ($this->records)('customerpayments');

    expect([$waits->kind, $waits->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_VOUCHER_ACCOUNT_UNMAPPED'])
        ->and($done->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and([$invoice['total'], $invoice['balance'], count($invoice['line_items'])])->toEqual([123.0, 83.0, 2])
        ->and([$payment['amount'], $payment['account_id']])->toEqual([40.0, AZOHO_LIABILITY]);
});

it('takes the account mapped for exactly the method of the card when there is none for its treatment', function (string $kind) {
    ($this->map)(MappingDomains::DEPOSIT_ACCOUNT, 'giftcard', AZOHO_LIABILITY);

    expect(($this->deliver)(($this->card)($kind, 4000))->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->records)('customerpayments')[0]['account_id'])->toBe(AZOHO_LIABILITY);
})->with(['multi_purpose', 'customer_credit']);

it('exports a gift card without a treatment as before, and keeps nothing new with its invoice', function () {
    $outcome = ($this->deliver)(($this->capture)(4000, null, 'old'));

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->records)('customerpayments')[0]['account_id'])->toBe('9000000000901')
        ->and(DB::table('afina_external_refs')->where('metadata', 'like', '%vouchers%')->count())->toBe(0);
});

it('makes a promotional card a discount on the invoice and no payment, whichever capture comes first', function (bool $cardFirst) {
    ($this->promotionalItem)();
    $card = ($this->card)('promotional', 2000);
    $cash = ($this->cash)(10300);
    $outcomes = array_map($this->deliver, $cardFirst ? [$card, $cash] : [$cash, $card]);
    [$invoice] = ($this->records)('invoices');

    expect(array_column($outcomes, 'kind'))->toBe([DeliveryOutcome::SUCCEEDED, DeliveryOutcome::SUCCEEDED])
        ->and($outcomes[$cardFirst ? 0 : 1]->receipt['payment'])->toBe(['skipped' => 'voucher_discount', 'voucher' => 'promotional', 'amount' => '20.00'])
        ->and(($this->extra)())->toEqual([['Promotional gift card', -20.0, '9000000000111']])
        ->and([$invoice['total'], $invoice['status'], $invoice['balance']])->toEqual([103.0, 'paid', 0.0])
        ->and(array_column(($this->records)('customerpayments'), 'amount'))->toEqual([103.0])
        ->and(($this->records)('invoices'))->toHaveCount(1)
        ->and((bool) DB::table('azoho_documents')->value('drift_flag'))->toBeFalse()
        ->and(DB::table(ReconciliationQueries::RECORDS)->whereNotNull('review_code')->count())->toBe(0);
})->with(['the card first' => true, 'the money first' => false]);

it('ignores a card that paid a record of another type with the same id', function (string $kind) {
    ($this->promotionalItem)();
    ($this->capture)(2000, new CaptureTreatment($kind === 'unknown' ? 'review' : 'discount', $kind, 'movement-other'), 'other', orderType: 'subscription');
    $outcome = ($this->deliver)(($this->cash)(12300));

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->extra)())->toBe([])
        ->and([($this->records)('invoices')[0]['total'], ($this->records)('invoices')[0]['status']])->toEqual([123.0, 'paid']);
})->with(['promotional', 'unknown']);

it('finds a card behind more failed attempts than one page of payments holds', function () {
    ($this->promotionalItem)();
    ($this->card)('promotional', 2000);
    $failed = array_map(fn (int $i) => ['uuid' => IntegrationEvent::newId(), 'connection_id' => 'shop', 'provider' => 'stripe', 'environment' => 'live', 'commerce_source' => 'scommerce',
        'order_local_type' => 'order', 'order_local_id' => '813', 'context' => '{}', 'amount_minor' => 10300, 'currency' => 'EUR', 'ledger_kind' => 'final', 'status' => 'failed',
        'create_operation_key' => "failed-{$i}"], range(1, PaymentQueries::MAX_LIMIT));

    foreach (array_chunk($failed, 40) as $rows) {
        DB::table('afina_payments')->insert($rows);
    }

    $outcome = ($this->deliver)(($this->cash)(10300));

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->extra)())->toEqual([['Promotional gift card', -20.0, '9000000000111']])
        ->and([($this->records)('invoices')[0]['total'], ($this->records)('invoices')[0]['status']])->toEqual([103.0, 'paid']);
});

it('waits for the item of the discount line', function () {
    $outcome = ($this->deliver)(($this->card)('promotional', 2000));

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_VOUCHER_ITEM_UNMAPPED'])->and(($this->records)('invoices'))->toBe([]);
});

it('shares a promotional discount between the taxes of the order', function () {
    ($this->promotionalItem)();
    ($this->map)(MappingDomains::TAX, 'SK|*|b2c|shipping', ['tax_id' => '9000000000112']);
    ($this->deliver)(($this->card)('promotional', 1001));

    // 100.00 and 23.00 of 123.00; the largest takes the rest.
    expect(($this->extra)())->toEqual([['Promotional gift card', -8.14, '9000000000111'], ['Promotional gift card', -1.87, '9000000000112']])
        ->and(($this->records)('invoices')[0]['total'])->toEqual(112.99);
});

it('takes the tax off the discount of an invoice with net prices', function () {
    ($this->promotionalItem)();
    azohoUnmap(MappingDomains::TAX, '*|*|*|*', $this->id);
    ($this->map)(MappingDomains::TAX, '*|*|*|*', ['tax_id' => '9000000000111', 'prices_include_tax' => false]);
    $this->shop = azohoShop([azohoOrder(['lines' => [azohoLine(['unitPriceNet' => new Money(10000, 'EUR'), 'pricesIncludeTax' => false])], 'total' => new Money(12300, 'EUR')])]);
    ($this->deliver)(($this->card)('promotional', 2460));

    expect(($this->extra)())->toEqual([['Promotional gift card', -20.0, '9000000000111']])
        ->and(($this->records)('invoices')[0]['total'])->toEqual(98.4)
        ->and((bool) DB::table('azoho_documents')->value('drift_flag'))->toBeFalse();
});

it('gives a draft the discount of a card used later, also when payments are not exported', function () {
    ($this->promotionalItem)();
    $package = ['invoice' => ['create_as_draft_only' => true, 'trigger' => 'on_order'], 'payments' => ['export' => false]];
    azohoDelivery($this->services, $this->shop, $package)->order($this->id, azohoOrderEvent('OrderCreated'));
    $before = ($this->records)('invoices')[0]['total'];
    $outcome = ($this->deliver)(($this->card)('promotional', 2000), $package);

    expect($before)->toEqual(123.0)
        ->and($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and([($this->records)('invoices')[0]['total'], ($this->records)('invoices')[0]['status']])->toEqual([103.0, 'draft'])
        ->and((bool) DB::table('azoho_documents')->value('drift_flag'))->toBeFalse();
});

it('leaves an issued invoice alone and waits for a person when a card changes it later', function (string $kind) {
    ($this->promotionalItem)();
    ($this->singleItem)();
    ($this->map)(MappingDomains::TAX_CODE, VoucherLines::TAX_KEY, AZOHO_ZERO_TAX);
    ($this->deliver)(($this->cash)(8300));
    $outcome = ($this->deliver)(($this->card)($kind, 4000));
    azohoDelivery($this->services, $this->shop)->order($this->id, azohoOrderEvent());

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_VOUCHER_INVOICED'])
        ->and([($this->records)('invoices')[0]['total'], ($this->extra)()])->toEqual([123.0, []])
        ->and(($this->records)('customerpayments'))->toHaveCount(1)
        ->and((bool) DB::table('azoho_documents')->value('drift_flag'))->toBeFalse();
})->with(['promotional', 'single_purpose']);

it('lets a single-purpose card pay the invoice without taxing its part again', function () {
    ($this->singleItem)();
    ($this->map)(MappingDomains::VOUCHER_ACCOUNT, '*', AZOHO_LIABILITY);
    $event = ($this->card)('single_purpose', 4000);
    $waits = ($this->deliver)($event);
    ($this->map)(MappingDomains::TAX_CODE, VoucherLines::TAX_KEY, AZOHO_ZERO_TAX);
    $outcome = ($this->deliver)($event);
    [$invoice] = ($this->records)('invoices');

    expect([$waits->kind, $waits->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_VOUCHER_TAX_UNMAPPED'])
        ->and($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(array_map(static fn (array $line) => array_slice($line, 1), ($this->extra)()))->toEqual([[-40.0, '9000000000111'], [40.0, '9000000000114']])
        // 23 % in the 83.00 that are left, not in 123.00.
        ->and([$invoice['total'], $invoice['balance'], $invoice['tax_total']])->toEqual([123.0, 83.0, 15.52])
        ->and($invoice['notes'])->toContain('Taxed when the gift card was sold')
        ->and([($this->records)('customerpayments')[0]['amount'], ($this->records)('customerpayments')[0]['account_id']])->toEqual([40.0, AZOHO_LIABILITY]);
});

it('refuses a tax for the part of a single-purpose card that charges something', function () {
    ($this->singleItem)();
    ($this->map)(MappingDomains::TAX_CODE, VoucherLines::TAX_KEY, ['tax_id' => '9000000000113']);
    $outcome = ($this->deliver)(($this->card)('single_purpose', 4000));

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_VOUCHER_UNPLACED'])->and(($this->records)('invoices'))->toBe([]);
});

it('asks which tax a single-purpose card was sold with when the order has several', function () {
    ($this->singleItem)();
    ($this->map)(MappingDomains::VOUCHER_ACCOUNT, '*', AZOHO_LIABILITY);
    ($this->map)(MappingDomains::TAX, 'SK|*|b2c|shipping', ['tax_id' => '9000000000112']);
    ($this->map)(MappingDomains::TAX_CODE, VoucherLines::TAX_KEY, AZOHO_ZERO_TAX);
    $event = ($this->card)('single_purpose', 4000);
    $waits = ($this->deliver)($event);
    azohoUnmap(MappingDomains::TAX_CODE, VoucherLines::TAX_KEY, $this->id);
    ($this->map)(MappingDomains::TAX_CODE, VoucherLines::TAX_KEY, AZOHO_ZERO_TAX + ['sold_with_tax_id' => '9000000000111']);

    expect([$waits->kind, $waits->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_VOUCHER_UNPLACED'])
        ->and(($this->deliver)($event)->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(array_column(($this->extra)(), 2))->toBe(['9000000000111', '9000000000114']);
});

it('asks which tax a single-purpose card was sold with when the order has goods without tax, too', function () {
    ($this->singleItem)();
    ($this->map)(MappingDomains::VOUCHER_ACCOUNT, '*', AZOHO_LIABILITY);
    ($this->map)(MappingDomains::TAX, 'SK|*|b2c|shipping', ['tax_id' => '9000000000114', 'exemption_reason' => 'Exempt']);
    ($this->map)(MappingDomains::TAX_CODE, VoucherLines::TAX_KEY, AZOHO_ZERO_TAX);
    $event = ($this->card)('single_purpose', 2000);
    $waits = ($this->deliver)($event);
    $sent = ($this->records)('invoices');
    azohoUnmap(MappingDomains::TAX_CODE, VoucherLines::TAX_KEY, $this->id);
    ($this->map)(MappingDomains::TAX_CODE, VoucherLines::TAX_KEY, AZOHO_ZERO_TAX + ['sold_with_tax_id' => '9000000000111']);

    expect([$waits->kind, $waits->code, $sent])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_VOUCHER_UNPLACED', []])
        ->and(($this->deliver)($event)->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(array_column(($this->extra)(), 2))->toBe(['9000000000111', '9000000000114']);
});

it('adds no lines for a single-purpose card that paid only goods without tax', function (array $taxes, array $target) {
    ($this->singleItem)();
    ($this->map)(MappingDomains::VOUCHER_ACCOUNT, '*', AZOHO_LIABILITY);

    foreach ($taxes as $key => $tax) {
        azohoUnmap(MappingDomains::TAX, $key, $this->id);
        ($this->map)(MappingDomains::TAX, $key, ['tax_id' => $tax, 'exemption_reason' => 'Exempt']);
    }

    $target === [] || ($this->map)(MappingDomains::TAX_CODE, VoucherLines::TAX_KEY, $target);

    expect(($this->deliver)(($this->card)('single_purpose', 2000))->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->extra)())->toBe([])
        ->and(($this->records)('invoices')[0]['total'])->toEqual(123.0);
})->with([
    'an order without tax' => [['*|*|*|*' => '9000000000114'], []],
    'a card sold with 0 %' => [['SK|*|b2c|shipping' => '9000000000114'], AZOHO_ZERO_TAX + ['sold_with_tax_id' => '9000000000114']],
]);

it('checks that a single-purpose card fits an order without tax, less its promotional discount', function (int $promotional, int $minor, bool $fits) {
    ($this->promotionalItem)();
    ($this->map)(MappingDomains::VOUCHER_ACCOUNT, '*', AZOHO_LIABILITY);
    azohoUnmap(MappingDomains::TAX, '*|*|*|*', $this->id);
    ($this->map)(MappingDomains::TAX, '*|*|*|*', ['tax_id' => '9000000000114', 'exemption_reason' => 'Exempt']);
    $promotional === 0 || ($this->card)('promotional', $promotional, 'use-2');
    $outcome = ($this->deliver)(($this->card)('single_purpose', $minor));

    expect([$outcome->kind, $outcome->code])->toBe($fits ? [DeliveryOutcome::SUCCEEDED, ''] : [DeliveryOutcome::PARKED, 'AZOHO_POLICY_VOUCHER_UNPLACED'])
        ->and(($this->records)('invoices'))->toHaveCount($fits ? 1 : 0);
})->with([
    'all of the order' => [0, 12300, true],
    'more than the order' => [0, 12301, false],
    'all that a discount leaves' => [2000, 10300, true],
    'more than a discount leaves' => [2000, 10301, false],
]);

it('shares a discount so that no tax gets more than its goods cost', function (array $costs, int $minor, array $shares) {
    ($this->promotionalItem)();
    $mappings = azohoResolvers($this->services)['mappings'];
    $parts = array_map(static fn (int $i, string $cost) => ['tax' => new TaxDecision('900000000011' . ($i + 1), null, null, null, 'test', 'test'), 'amount' => $cost], array_keys($costs), $costs);
    [$lines] = (new VoucherLines($mappings, azohoOrderTaxes($this->services, $mappings, require azohoPath('config/aZoho.php'))))
        ->of(new OrderVouchers(['use-1' => ['treatment' => VoucherUses::PROMOTIONAL, 'amount_minor' => $minor]]), azohoSimpleOrder(), azohoConnections()->get($this->id), $parts, true, 2);

    expect(array_map(static fn (array $line) => [substr((string) $line['tax']->taxId, -1), $line['amount']], $lines))->toBe($shares);
})->with([
    'less than a cent each' => [['10.00', '10.00', '10.00', '10.00'], 2, [['1', '-0.01'], ['2', '-0.01']]],
    'all but a cent' => [['100.00', '23.00', '5.00'], 12799, [['1', '-100.00'], ['2', '-23.00'], ['3', '-4.99']]],
    'one cent each' => [['0.01', '0.01', '0.01', '0.01'], 3, [['1', '-0.01'], ['2', '-0.01'], ['3', '-0.01']]],
    'beside a line below zero' => [['100.00', '100.00', '-150.00'], 4000, [['1', '-20.00'], ['2', '-20.00']]],
]);

it('counts the adjustment line in what a gift card may cover', function (string $kind, int $total, int $minor, ?string $tax, bool $fits) {
    ($this->promotionalItem)();
    ($this->singleItem)();
    ($this->map)(MappingDomains::VOUCHER_ACCOUNT, '*', AZOHO_LIABILITY);
    ($this->map)(MappingDomains::TAX_CODE, VoucherLines::TAX_KEY, AZOHO_ZERO_TAX);
    $tax === null || ($this->map)(MappingDomains::TAX, 'SK|*|b2c|adjustment', ['tax_id' => $tax]);
    $this->shop = azohoShop([azohoSimpleOrder(['total' => new Money($total, 'EUR')])]);
    $outcome = ($this->deliver)(($this->card)($kind, $minor), ['cost_mismatch' => ['policy' => 'adjustment_line']]);

    expect([$outcome->kind, $outcome->code])->toBe($fits ? [DeliveryOutcome::SUCCEEDED, ''] : [DeliveryOutcome::PARKED, 'AZOHO_POLICY_VOUCHER_UNPLACED']);

    if (!$fits) {
        expect(($this->records)('invoices'))->toBe([]);

        return;
    }

    $card = $minor / 100;
    $lines = $kind === 'promotional' ? [[-$card, '9000000000111']] : [[-$card, '9000000000111'], [$card, '9000000000114']];

    expect(array_map(static fn (array $line) => array_slice($line, 1), ($this->extra)()))->toEqual($lines)
        ->and(($this->records)('invoices')[0]['total'])->toEqual($kind === 'promotional' ? ($total - $minor) / 100 : $total / 100)
        ->and((bool) DB::table('azoho_documents')->value('drift_flag'))->toBeFalse();
})->with([
    'a discount of all of a lowered order' => ['promotional', 11000, 11000, null, true],
    'a discount above a lowered order' => ['promotional', 11000, 11001, null, false],
    'a discount of all of a raised order' => ['promotional', 13000, 13000, null, true],
    'a discount above a raised order' => ['promotional', 13000, 13001, null, false],
    'a discount of all of an order lowered at another tax' => ['promotional', 11000, 11000, '9000000000112', true],
    'a discount above an order lowered at another tax' => ['promotional', 11000, 11001, '9000000000112', false],
    'a single-purpose card for all of a lowered order' => ['single_purpose', 11000, 11000, null, true],
    'a single-purpose card above a lowered order' => ['single_purpose', 11000, 11001, null, false],
    'a single-purpose card for all of a raised order' => ['single_purpose', 13000, 13000, null, true],
    'a single-purpose card for all of an order lowered at another tax' => ['single_purpose', 11000, 11000, '9000000000112', true],
    'a single-purpose card above an order lowered at another tax' => ['single_purpose', 11000, 11001, '9000000000112', false],
]);

it('asks which tax a single-purpose card was sold with when the adjustment line has another one', function () {
    ($this->singleItem)();
    ($this->map)(MappingDomains::VOUCHER_ACCOUNT, '*', AZOHO_LIABILITY);
    ($this->map)(MappingDomains::TAX, 'SK|*|b2c|adjustment', ['tax_id' => '9000000000112']);
    ($this->map)(MappingDomains::TAX_CODE, VoucherLines::TAX_KEY, AZOHO_ZERO_TAX);
    $this->shop = azohoShop([azohoSimpleOrder(['total' => new Money(13000, 'EUR')])]);
    $package = ['cost_mismatch' => ['policy' => 'adjustment_line']];
    $event = ($this->card)('single_purpose', 4000);
    $waits = ($this->deliver)($event, $package);
    azohoUnmap(MappingDomains::TAX_CODE, VoucherLines::TAX_KEY, $this->id);
    ($this->map)(MappingDomains::TAX_CODE, VoucherLines::TAX_KEY, AZOHO_ZERO_TAX + ['sold_with_tax_id' => '9000000000111']);

    expect([$waits->kind, $waits->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_VOUCHER_UNPLACED'])
        ->and(($this->deliver)($event, $package)->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(array_column(($this->extra)(), 2))->toBe(['9000000000111', '9000000000114']);
});

it('rewrites no draft while the treatment of a card is not known', function () {
    ($this->promotionalItem)();
    $package = ['invoice' => ['create_as_draft_only' => true, 'trigger' => 'on_order']];
    azohoDelivery($this->services, $this->shop, $package)->order($this->id, azohoOrderEvent('OrderCreated'));
    $card = ($this->card)('unknown', 2000);
    ($this->deliver)($card, $package);
    $this->shop = azohoShop([azohoSimpleOrder(['revision' => 2, 'lines' => [azohoLine(['quantity' => '2'])], 'total' => new Money(22300, 'EUR')])]);
    $change = fn (): DeliveryOutcome => azohoDelivery($this->services, $this->shop, $package)->order($this->id, azohoOrderEvent());
    $waits = $change();
    $before = ($this->records)('invoices')[0]['total'];
    ($this->map)(MappingDomains::VOUCHER_TREATMENT, $card->source_entity_id, 'promotional');
    $done = $change();

    expect([$waits->kind, $waits->code, $before])->toEqual([DeliveryOutcome::PARKED, 'AZOHO_POLICY_VOUCHER_TREATMENT', 123.0])
        ->and($done->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->records)('invoices')[0]['total'])->toEqual(203.0)
        ->and(($this->extra)())->toEqual([['Promotional gift card', -20.0, '9000000000111']]);
});

it('sends nothing of an order paid with a card nobody classified until a person decides in Reviews', function () {
    ($this->promotionalItem)();
    $card = ($this->card)('unknown', 2000);
    $cash = ($this->cash)(10300);
    $waits = [($this->deliver)($card), ($this->deliver)($cash)];
    $sent = [$this->fake->writes('/books/v3/invoices'), $this->fake->writes('/books/v3/customerpayments'), $this->fake->writes('/books/v3/contacts')];
    $clock = $this->services['clients']->clock();
    $source = new ZohoReviewSource(fn () => new Reviews($clock), fn () => new PaymentRows($clock), fn () => true, fn () => null,
        fn (string $id, string $payment, string $treatment) => azohoMapping(MappingDomains::VOUCHER_TREATMENT, $payment, $treatment, $id));
    [$item] = $source->open(1);
    $dismissed = azohoCatch(fn () => $source->dismiss($item->id, 'manager:5', 'No'));
    DB::connection()->setTransactionManager(new DatabaseTransactionsManager());
    $source->resolveWith($item->id, 'promotional', 'manager:5', 'The accountant said so.');
    $again = azohoCatch(fn () => $source->resolveWith($item->id, 'multi_purpose', 'manager:6', 'Late.'));

    expect(array_map(fn (DeliveryOutcome $outcome) => [$outcome->kind, $outcome->code], $waits))->toBe(array_fill(0, 2, [DeliveryOutcome::PARKED, 'AZOHO_POLICY_VOUCHER_TREATMENT']))
        ->and($sent)->toBe([[], [], []])
        ->and([$item->code, count($item->actions)])->toBe([Reviews::VOUCHER_TREATMENT, 4])
        ->and($item->details)->toMatchArray(['order' => '813', 'amount' => '20.00 EUR', 'movement' => 'movement-use-1', 'payment_id' => $card->source_entity_id])
        ->and([$dismissed::class, $again::class])->toBe([ReviewException::class, ReviewException::class])
        ->and(DB::table(Reviews::TABLE)->first())->toMatchObject(['status' => 'resolved', 'action' => 'promotional', 'closed_by' => 'manager:5', 'reason' => 'The accountant said so.'])
        ->and(array_map(fn ($event) => ($this->deliver)($event)->kind, [$card, $cash]))->toBe([DeliveryOutcome::SUCCEEDED, DeliveryOutcome::SUCCEEDED])
        ->and([($this->records)('invoices')[0]['total'], ($this->records)('invoices')[0]['status']])->toEqual([103.0, 'paid'])
        ->and(($this->reviews)())->toBe([]);
});

it('keeps the decision taken in Reviews as a mapping, over one made by hand too', function (?string $before) {
    $app = Container::getInstance();
    $app->singleton(ReviewSources::class);
    DB::connection()->setTransactionManager(new DatabaseTransactionsManager());
    (new aZohoServiceProvider($app))->register();
    $card = ($this->card)('unknown', 2000);
    ($this->deliver)($card);
    $before === null || ($this->map)(MappingDomains::VOUCHER_TREATMENT, $card->source_entity_id, $before);
    $source = $app->make(ReviewSources::class)->get('zoho');
    $source->resolveWith($source->open(1)[0]->id, 'promotional', 'manager:5', 'The accountant said so.');

    expect((new MappingRepository())->getExact(new MappingQuery(MappingDomains::VOUCHER_TREATMENT, $card->source_entity_id, $this->id, 'live'))->value)->toBe('promotional')
        ->and(($this->reviews)())->toBe([]);
})->with(['none yet' => [null], 'another one' => ['multi_purpose']]);

/** The question about a card of unknown treatment, in the review source the package registers itself. */
function azohoVoucherQuestion(object $test): array
{
    $app = Container::getInstance();
    $app->singleton(ReviewSources::class);
    DB::connection()->setTransactionManager(new DatabaseTransactionsManager());
    (new aZohoServiceProvider($app))->register();
    $card = ($test->card)('unknown', 2000);
    ($test->deliver)($card);
    $source = $app->make(ReviewSources::class)->get('zoho');

    return [$source, $source->open(1)[0], fn () => (new MappingRepository())->getExact(new MappingQuery(MappingDomains::VOUCHER_TREATMENT, $card->source_entity_id, $test->id, 'live'))];
}

it('takes a treatment from no actor but a signed-in manager', function (string $actor) {
    [$source, $item, $stored] = azohoVoucherQuestion($this);
    $refused = azohoCatch(fn () => $source->resolveWith($item->id, 'promotional', $actor, 'It looks like a promotion.'));
    $after = [$stored(), ($this->reviews)()];
    $source->resolveWith($item->id, 'multi_purpose', 'manager:5', 'The accountant said so.');

    expect([$refused::class, $refused->getMessage()])->toBe([ReviewException::class, Lang::get('review_person_only')])
        ->and($after)->toBe([null, [Reviews::VOUCHER_TREATMENT]])
        ->and($stored()->value)->toBe('multi_purpose')
        ->and($stored()->metadata)->toBe(['saved_by' => 'manager:5', 'reason' => 'The accountant said so.'])
        ->and(($this->reviews)())->toBe([]);
})->with(['mcp:5', 'agent', 'system', '', 'manager:0', 'manager:', "manager:5\n"]);

it('marks the treatments as decisions for people where aFina knows such a mark', function () {
    [, $item] = azohoVoucherQuestion($this);
    $known = defined(ReviewSources::class . '::FEATURES') && in_array('people_only', ReviewSources::FEATURES, true);

    expect($item->actions)->toHaveCount(4)
        ->and(array_map(fn ($action) => $action->toArray()['people_only'] ?? false, $item->actions))->toBe(array_fill(0, 4, $known));
});

it('refuses the treatment through the agent channel of aFina and takes it from the manager', function () {
    [, $item, $stored] = azohoVoucherQuestion($this);
    $app = Container::getInstance();
    $_SESSION['mgrRole'] = 1;

    try {
        $input = ['source' => 'zoho', 'id' => $item->id, 'action' => 'promotional', 'reason' => 'The accountant said so.', 'confirm' => true];
        $agent = new Operations($app, new Access(5, Access::MCP));
        $refused = [azohoCatch(fn () => $agent->reviewAct($input, true)), azohoCatch(fn () => $agent->reviewAct($input)), azohoCatch(fn () => $agent->reviewResolve($input)),
            azohoCatch(fn () => $agent->reviewDismiss($input))];
        $after = [$stored(), ($this->reviews)()];
        (new Operations($app, new Access(5)))->reviewAct($input);
    } finally {
        unset($_SESSION['mgrRole']);
    }

    expect(array_map(fn (\Throwable $e) => $e::class, $refused))->toBe(array_fill(0, 4, AdminFailure::class))
        ->and($refused[0]->getMessage())->toContain('Only a person')
        ->and($after)->toBe([null, [Reviews::VOUCHER_TREATMENT]])
        ->and($stored()->value)->toBe('promotional')
        ->and($stored()->metadata['saved_by'])->toBe('manager:5');
});

it('closes the question by itself when the treatment is mapped by hand', function () {
    ($this->map)(MappingDomains::VOUCHER_ACCOUNT, '*', AZOHO_LIABILITY);
    $card = ($this->card)('unknown', 2000);
    ($this->deliver)($card);
    $asked = ($this->reviews)();
    ($this->map)(MappingDomains::VOUCHER_TREATMENT, $card->source_entity_id, 'multi_purpose');

    expect($asked)->toBe([Reviews::VOUCHER_TREATMENT])
        ->and(($this->deliver)($card)->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->reviews)())->toBe([]);
});

it('never takes a treatment for a plain payment that a policy of the site hides', function (array $named) {
    ($this->consume)(['mode' => Minimiser::ALLOWLIST, 'allow' => ['/allocations', '/environment', '/method_code', '/captured_at', '/fact_id', '/provider', '/provider_ref', '/amount_minor', '/currency', ...$named], 'mask' => []]);

    expect(($this->deliver)(($this->card)('multi_purpose', 4000))->code)->toBe('AZOHO_POLICY_VOUCHER_TREATMENT');
})->with(['in part' => [['/treatment/role']], 'whole' => [[]]]);

it('books nothing for a promotional card that is returned, and credits the money that was paid', function () {
    ($this->promotionalItem)();
    ($this->map)(MappingDomains::PAYMENT_MODE, 'cash', 'cash');
    ($this->deliver)(($this->card)('promotional', 2000));
    ($this->deliver)(($this->cash)(10300));
    $auto = ['refund' => ['export' => 'auto', 'partial_mode' => 'single_line']];
    $card = ($this->deliver)(($this->back)(2000, 'use-1'), $auto);
    $none = ($this->records)('creditnotes');
    $cash = ($this->deliver)(($this->back)(10300, 'cash-1', 'scommerce'), $auto);

    expect([$card->kind, $card->receipt['skipped'], $none])->toBe([DeliveryOutcome::SUCCEEDED, 'voucher_discount', []])
        ->and($cash->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(array_column(($this->records)('creditnotes'), 'total'))->toEqual([103.0]);
});

it('sells an order that a promotional card covers in full for nothing', function () {
    ($this->promotionalItem)();
    $outcome = ($this->deliver)(($this->card)('promotional', 12300));
    [$invoice] = ($this->records)('invoices');

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and([$invoice['total'], $invoice['balance'], $invoice['tax_total']])->toEqual([0.0, 0.0, 0.0])
        ->and($invoice['status'])->not->toBe('draft')
        ->and(($this->records)('customerpayments'))->toBe([])
        ->and((bool) DB::table('azoho_documents')->value('drift_flag'))->toBeFalse();
});

it('books a promotional and a multi-purpose card used for one order each in its own way', function () {
    ($this->promotionalItem)();
    ($this->map)(MappingDomains::VOUCHER_ACCOUNT, 'multi_purpose', AZOHO_LIABILITY);
    $events = [($this->card)('promotional', 2000, 'use-1'), ($this->card)('multi_purpose', 10300, 'use-2')];

    expect(array_map(fn ($event) => ($this->deliver)($event)->kind, $events))->toBe([DeliveryOutcome::SUCCEEDED, DeliveryOutcome::SUCCEEDED])
        ->and([($this->records)('invoices')[0]['total'], ($this->records)('invoices')[0]['status']])->toEqual([103.0, 'paid'])
        ->and(array_column(($this->records)('customerpayments'), 'account_id'))->toBe([AZOHO_LIABILITY]);
});

it('records no card payment while payments are not exported', function () {
    $outcome = ($this->deliver)(($this->card)('multi_purpose', 4000), ['payments' => ['export' => false]]);

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->records)('invoices')[0]['total'])->toEqual(123.0)
        ->and(($this->records)('customerpayments'))->toBe([]);
});

it('tells the accountant the account of gift cards for the refund of one', function () {
    ($this->map)(MappingDomains::VOUCHER_ACCOUNT, 'multi_purpose', AZOHO_LIABILITY);
    ($this->deliver)(($this->card)('multi_purpose', 12300));
    ($this->deliver)(($this->back)(12300, 'use-1'), ['refund' => ['export' => 'accountant']]);

    expect(DB::table(AccountantRefunds::TABLE)->pluck('account_id')->all())->toBe([AZOHO_LIABILITY])->and(($this->records)('creditnotes'))->toBe([]);
});

it('leaves a partial refund of an invoice with gift card lines to a person', function () {
    ($this->promotionalItem)();
    ($this->deliver)(($this->card)('promotional', 2000));
    ($this->deliver)(($this->cash)(10300));
    $outcome = ($this->deliver)(($this->back)(5000, 'cash-1', 'scommerce'), ['refund' => ['export' => 'auto', 'partial_mode' => 'single_line']]);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_CREDITNOTE_PARTIAL_NEEDS_DECISION'])->and(($this->records)('creditnotes'))->toBe([]);
});

it('returns the money of a multi-purpose card from its own account', function () {
    ($this->map)(MappingDomains::VOUCHER_ACCOUNT, 'multi_purpose', AZOHO_LIABILITY);
    ($this->deliver)(($this->card)('multi_purpose', 12300));
    $outcome = ($this->deliver)(($this->back)(12300, 'use-1'), ['refund' => ['export' => 'auto']]);

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)->and(($this->records)('creditnote_refunds')[0]['from_account_id'])->toBe(AZOHO_LIABILITY);
});

it('records a transfer entered in Zoho for the rest of an order with a promotional card, without asking', function () {
    ($this->promotionalItem)();
    ($this->deliver)(($this->card)('promotional', 2000));
    [$invoice] = ($this->records)('invoices');
    $this->fake->advance(3600);
    $this->services['clients']->forConnection($this->connection)->post('/customerpayments', ['customer_id' => $invoice['customer_id'], 'payment_mode' => 'banktransfer', 'amount' => 103.0,
        'date' => '2026-12-10', 'reference_number' => 'BANK-1', 'description' => 'Transfer', 'invoices' => [['invoice_id' => $invoice['invoice_id'], 'amount_applied' => 103.0]]]);
    Container::getInstance()->make(ProviderRegistry::class)->registerInternalSource('zoho');
    $this->fake->advance(120);
    azohoPoller($this->services, $this->shop, [], $this->finance, false)->poll(azohoConnections()->get($this->id));

    expect(($this->reviews)())->toBe([])
        ->and(DB::table('afina_payments')->where('provider', 'zoho')->pluck('captured_minor')->all())->toBe([10300]);
});

it('warns of gift card mappings that are missing only where gift cards can be used', function () {
    $item = fn () => azohoReadiness($this->services['connections'], $this->services['clients']->clock())->check(azohoConnections()->get($this->id))->item('gift_cards');
    $missing = $item();
    ($this->promotionalItem)();
    ($this->singleItem)();
    ($this->map)(MappingDomains::TAX_CODE, VoucherLines::TAX_KEY, AZOHO_ZERO_TAX);
    ($this->map)(MappingDomains::VOUCHER_ACCOUNT, '*', AZOHO_LIABILITY);
    $ok = $item();
    ($this->consume)(['mode' => Minimiser::ALLOWLIST, 'allow' => ['/allocations'], 'mask' => []]);
    $hidden = $item();
    Container::getInstance()->instance(ProviderRegistry::class, new ProviderRegistry());

    expect($missing->state)->toBe(ReadinessItem::UNCONFIRMED)
        ->and($missing->detail)->toContain('azoho.account[promotional_use]', 'azoho.account[single_purpose_use]', 'azoho.tax_code[voucher:single_purpose]', 'azoho.voucher_account[multi_purpose]')
        ->and([$ok->state, $hidden->state])->toBe([ReadinessItem::OK, ReadinessItem::MISSING])
        ->and($item())->toBeNull();
});

it('takes only treatments, single payments and known accounts as gift card mappings', function (string $domain, string $key, string $target, bool $right) {
    expect(MappingDomains::check($domain, $key, $target)['error'] === null)->toBe($right);
})->with([
    ['azoho.voucher_treatment', 'a3f0c1d2-0000-4000-8000-000000000001', 'promotional', true],
    ['azoho.voucher_treatment', 'a3f0c1d2-0000-4000-8000-000000000001', 'unknown', false],
    ['azoho.voucher_treatment', '*', 'promotional', false],
    ['azoho.voucher_account', 'multi_purpose', '1', true],
    ['azoho.voucher_account', '*', '1', true],
    ['azoho.voucher_account', 'promotional', '1', false],
    ['azoho.account', 'promotional_use', '1', true],
]);

/** Order 813 for the cards that cover it: net prices are three lines of 33.33, whose tax rounds up by line and down in sum. */
function azohoCoveredOrder(bool $gross, bool $twoTaxes, int $gap): Elcreator\aFina\Commerce\OrderSnapshot
{
    if ($gross) {
        return azohoSimpleOrder(['total' => new Money(12300 + $gap, 'EUR')]);
    }

    $net = static fn (int $minor, string $key) => azohoLine(['lineKey' => $key, 'unitPriceNet' => new Money($minor, 'EUR'), 'pricesIncludeTax' => false]);

    // 99.99 + 23 % and 10.01 + 19 %.
    return azohoOrder(['lines' => array_map($net, [3333, 3333, 3333], ['l1', 'l2', 'l3']), 'total' => new Money(12299 + ($twoTaxes ? 1191 : 0) + $gap, 'EUR'), 'shipping' => [],
        'totals' => $twoTaxes ? new OrderTotals(shippingNet: new Money(1001, 'EUR'), pricesIncludeTax: false) : null]);
}

/** The total of net lines when the tax is rounded for each tax of the document, as an organization of Zoho may choose, instead of for each line. */
function azohoTotalByDocument(array $invoice): string
{
    $sums = [];

    foreach ($invoice['line_items'] as $line) {
        $rate = Decimal::of($line['tax_percentage']);
        $sums[$rate] = Decimal::add($sums[$rate] ?? '0', Decimal::mul(Decimal::of($line['rate']), Decimal::of($line['quantity'])));
    }

    $total = '0';

    foreach ($sums as $rate => $net) {
        $total = Decimal::add($total, $net, Decimal::round(bcdiv(bcmul($net, (string) $rate, 10), '100', 10), 2));
    }

    return Decimal::round(Decimal::add($total, Decimal::of($invoice['adjustment'])), 2);
}

it('lets a promotional card cover an order to the cent whatever rounding leaves, and no more', function (bool $gross, bool $twoTaxes, int $gap) {
    ($this->promotionalItem)();
    $gross || ($this->netPrices)();
    $twoTaxes && ($this->map)(MappingDomains::TAX, 'SK|*|b2c|shipping', ['tax_id' => '9000000000112'] + ($gross ? [] : ['prices_include_tax' => false]));
    $order = azohoCoveredOrder($gross, $twoTaxes, $gap);
    $this->shop = azohoShop([$order]);
    $above = ($this->deliver)(($this->card)('promotional', $order->total->amount_minor + 1, 'above'));
    $none = ($this->records)('invoices');
    ($this->back)($order->total->amount_minor + 1, 'above');
    $outcome = ($this->deliver)(($this->card)('promotional', $order->total->amount_minor));
    [$invoice] = ($this->records)('invoices');

    expect([$above->code, $none])->toBe(['AZOHO_POLICY_VOUCHER_UNPLACED', []])
        ->and([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::SUCCEEDED, ''])
        ->and([$invoice['total'], $invoice['balance'], $invoice['tax_total']])->toEqual([0.0, 0.0, 0.0])
        ->and($gross ? '0.00' : azohoTotalByDocument($invoice))->toBe('0.00')
        ->and((float) DB::table('azoho_documents')->value('drift_amount'))->toBe(0.0);
})->with([
    'gross, one tax, a cent below' => [true, false, -1], 'gross, one tax, a cent above' => [true, false, 1], 'gross, one tax, two cents above' => [true, false, 2],
    'gross, two taxes, a cent below' => [true, true, -1], 'gross, two taxes, a cent above' => [true, true, 1], 'gross, two taxes, two cents above' => [true, true, 2],
    'net, one tax, a cent above' => [false, false, 1], 'net, one tax, two cents above' => [false, false, 2],
    'net, two taxes, a cent above' => [false, true, 1], 'net, two taxes, two cents above' => [false, true, 2],
]);

it('lets a single-purpose card pay an order to the cent whatever rounding leaves, and no more', function (bool $gross, int $gap) {
    ($this->singleItem)();
    ($this->map)(MappingDomains::VOUCHER_ACCOUNT, '*', AZOHO_LIABILITY);
    ($this->map)(MappingDomains::TAX_CODE, VoucherLines::TAX_KEY, AZOHO_ZERO_TAX);
    $gross || ($this->netPrices)();
    $order = azohoCoveredOrder($gross, false, $gap);
    $this->shop = azohoShop([$order]);
    $above = ($this->deliver)(($this->card)('single_purpose', $order->total->amount_minor + 1, 'above'));
    $none = ($this->records)('invoices');
    ($this->back)($order->total->amount_minor + 1, 'above');
    $outcome = ($this->deliver)(($this->card)('single_purpose', $order->total->amount_minor));
    [$invoice] = ($this->records)('invoices');

    expect([$above->code, $none])->toBe(['AZOHO_POLICY_VOUCHER_UNPLACED', []])
        ->and([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::SUCCEEDED, ''])
        ->and([$invoice['total'], $invoice['balance'], $invoice['status'], $invoice['tax_total']])->toEqual([$order->total->amount_minor / 100, 0.0, 'paid', 0.0])
        ->and($gross ? $order->total->toDecimalString() : azohoTotalByDocument($invoice))->toBe($order->total->toDecimalString())
        ->and((float) DB::table('azoho_documents')->value('drift_amount'))->toBe(0.0);
})->with(['gross, a cent below' => [true, -1], 'gross, a cent above' => [true, 1], 'gross, two cents above' => [true, 2], 'net, a cent above' => [false, 1], 'net, two cents above' => [false, 2]]);

// Invoices like these were issued before cards were placed to the cent: other lines now would make them look changed.
it('keeps the lines of a card that covers a net-price order below its lines', function (string $kind, bool $twoTaxes, array $lines) {
    ($this->promotionalItem)();
    ($this->singleItem)();
    ($this->netPrices)();
    ($this->map)(MappingDomains::VOUCHER_ACCOUNT, '*', AZOHO_LIABILITY);
    ($this->map)(MappingDomains::TAX_CODE, VoucherLines::TAX_KEY, AZOHO_ZERO_TAX);
    $twoTaxes && ($this->map)(MappingDomains::TAX, 'SK|*|b2c|shipping', ['tax_id' => '9000000000112', 'prices_include_tax' => false]);
    $order = azohoCoveredOrder(false, $twoTaxes, -1);
    $this->shop = azohoShop([$order]);

    expect(($this->deliver)(($this->card)($kind, $order->total->amount_minor))->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(array_map(static fn (array $line) => array_slice($line, 1), ($this->extra)()))->toEqual($lines)
        ->and((bool) DB::table('azoho_documents')->value('drift_flag'))->toBeFalse();
})->with([
    'promotional' => ['promotional', false, [[-99.98, '9000000000111']]],
    'promotional, two taxes' => ['promotional', true, [[-99.99, '9000000000111'], [-10.0, '9000000000112']]],
    'single-purpose' => ['single_purpose', false, [[-99.98, '9000000000111'], [122.98, '9000000000114']]],
]);

it('leaves the lines and the adjustment of an order that a card pays in part as they were', function (string $kind, bool $twoTaxes, int $gap, array $lines) {
    ($this->promotionalItem)();
    ($this->singleItem)();
    ($this->map)(MappingDomains::VOUCHER_ACCOUNT, '*', AZOHO_LIABILITY);
    ($this->map)(MappingDomains::TAX_CODE, VoucherLines::TAX_KEY, AZOHO_ZERO_TAX);
    $twoTaxes && ($this->map)(MappingDomains::TAX, 'SK|*|b2c|shipping', ['tax_id' => '9000000000112']);
    $this->shop = azohoShop([azohoCoveredOrder(true, $twoTaxes, $gap)]);

    expect(($this->deliver)(($this->card)($kind, 1001))->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(array_map(static fn (array $line) => array_slice($line, 1), ($this->extra)()))->toEqual($lines)
        ->and(($this->records)('invoices')[0]['adjustment'])->toEqual($gap / 100);
})->with([
    'a discount' => ['promotional', false, 2, [[-10.01, '9000000000111']]],
    'a discount, below' => ['promotional', false, -2, [[-10.01, '9000000000111']]],
    'a discount, two taxes' => ['promotional', true, 2, [[-8.14, '9000000000111'], [-1.87, '9000000000112']]],
    'a single-purpose card' => ['single_purpose', false, 2, [[-10.01, '9000000000111'], [10.01, '9000000000114']]],
    'a single-purpose card, below' => ['single_purpose', false, -2, [[-10.01, '9000000000111'], [10.01, '9000000000114']]],
]);

it('takes a card a cent short of the order into the rounding only as far as it reaches', function () {
    ($this->promotionalItem)();
    $this->shop = azohoShop([azohoCoveredOrder(true, false, 2)]);
    ($this->deliver)(($this->card)('promotional', 12301));
    [$invoice] = ($this->records)('invoices');

    expect([$invoice['total'], $invoice['adjustment'], $invoice['tax_total'], ($this->extra)()[0][1]])->toEqual([0.01, 0.01, 0.0, -123.0]);
});

it('leaves the cents of rounding a card does not reach to be paid, with net prices', function (int $card, float $left) {
    ($this->promotionalItem)();
    ($this->netPrices)();
    ($this->map)(MappingDomains::PAYMENT_MODE, 'cash', 'cash');
    $this->shop = azohoShop([azohoCoveredOrder(false, false, 3)]); // 123.02; the lines cost 122.99, or 123.00 when Zoho rounds the tax by line
    $outcome = ($this->deliver)(($this->card)('promotional', $card));
    [$invoice] = ($this->records)('invoices');

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and([$invoice['total'], $invoice['adjustment'], $invoice['tax_total'], (float) azohoTotalByDocument($invoice)])->toEqual([$left, $left, 0.0, $left]);

    $paid = ($this->deliver)(($this->cash)((int) round($left * 100)));
    expect([$paid->kind, $paid->code])->toBe([DeliveryOutcome::SUCCEEDED, ''])
        ->and([($this->records)('invoices')[0]['balance'], ($this->records)('invoices')[0]['status']])->toEqual([0.0, 'paid'])
        ->and((float) DB::table('azoho_documents')->value('drift_amount'))->toBe(0.0);
})->with([[12300, 0.02], [12301, 0.01]]);

it('does not rewrite the invoice of a covered order when its deliveries run again', function (bool $gross) {
    ($this->promotionalItem)();
    $gross || ($this->netPrices)();
    $order = azohoCoveredOrder($gross, false, 1);
    $this->shop = azohoShop([$order]);
    $card = ($this->card)('promotional', $order->total->amount_minor);
    ($this->deliver)($card);
    $sent = count($this->fake->writes('/books/v3/invoices'));
    $again = [($this->deliver)($card)->kind, azohoDelivery($this->services, $this->shop)->order($this->id, azohoOrderEvent())->kind];

    expect($again)->toBe([DeliveryOutcome::SUCCEEDED, DeliveryOutcome::SUCCEEDED])
        ->and(count($this->fake->writes('/books/v3/invoices')))->toBe($sent)
        ->and(DB::table(ReconciliationQueries::RECORDS)->whereNotNull('review_code')->count())->toBe(0);
})->with(['gross prices' => true, 'net prices' => false]);

it('lets a single-purpose card pay the rounding above its goods, also beside goods of another tax', function (int $minor, bool $fits) {
    ($this->singleItem)();
    ($this->map)(MappingDomains::VOUCHER_ACCOUNT, '*', AZOHO_LIABILITY);
    ($this->map)(MappingDomains::TAX, 'SK|*|b2c|shipping', ['tax_id' => '9000000000112']);
    ($this->map)(MappingDomains::TAX_CODE, VoucherLines::TAX_KEY, AZOHO_ZERO_TAX + ['sold_with_tax_id' => '9000000000111']);
    $this->shop = azohoShop([azohoCoveredOrder(true, true, 2)]);

    expect(($this->deliver)(($this->card)('single_purpose', $minor))->code)->toBe($fits ? '' : 'AZOHO_POLICY_VOUCHER_UNPLACED')
        ->and(array_column(($this->records)('invoices'), 'total'))->toEqual($fits ? [123.02] : [])
        ->and($fits ? array_column(($this->extra)(), 1) : [])->toEqual($fits ? [-100.0, 100.0] : []);
})->with(['the rounding' => [10002, true], 'more' => [10003, false]]);

it('covers an order with a promotional and a single-purpose card to the cent', function (bool $gross, int $gap, int $more, bool $fits) {
    ($this->promotionalItem)();
    ($this->singleItem)();
    $gross || ($this->netPrices)();
    ($this->map)(MappingDomains::VOUCHER_ACCOUNT, '*', AZOHO_LIABILITY);
    ($this->map)(MappingDomains::TAX_CODE, VoucherLines::TAX_KEY, AZOHO_ZERO_TAX);
    $order = azohoCoveredOrder($gross, false, $gap);
    $this->shop = azohoShop([$order]);
    $left = $order->total->amount_minor - 2000;
    $promotional = ($this->card)('promotional', 2000, 'use-2');
    $single = ($this->deliver)(($this->card)('single_purpose', $left + $more));
    $fits && ($this->deliver)($promotional);

    expect($single->code)->toBe($fits ? '' : 'AZOHO_POLICY_VOUCHER_UNPLACED')
        // Net prices below the lines keep the lines they always had, which may leave a cent: that is within the tolerance.
        ->and(array_map(static fn (array $invoice) => $gross ? $invoice['total'] : (float) azohoTotalByDocument($invoice), ($this->records)('invoices')))->toEqualWithDelta($fits ? [$left / 100] : [], !$gross && $gap < 0 ? 0.011 : 0.0001)
        ->and((bool) DB::table('azoho_documents')->value('drift_flag'))->toBeFalse();
})->with(['gross prices' => true, 'net prices' => false])->with([[-1, 0, true], [-1, 1, false], [2, 0, true], [2, 1, false]]);

/** Order 813 in Czech crowns, which the cards of these tests, in euro, do not have. */
function azohoCrownOrder(array $o = []): Elcreator\aFina\Commerce\OrderSnapshot
{
    return azohoSimpleOrder($o + ['currency' => 'CZK', 'lines' => [azohoLine(['unitPrice' => new Money(10000, 'CZK'), 'lineTotal' => new Money(10000, 'CZK')])], 'total' => new Money(12300, 'CZK')]);
}

it('stops an order that a card paid in another currency under a code of its own and asks nobody', function (string $kind, ?string $decided) {
    ($this->promotionalItem)();
    $this->shop = azohoShop([azohoCrownOrder()]);
    $card = ($this->card)($kind, 2000);
    $decided === null || ($this->map)(MappingDomains::VOUCHER_TREATMENT, $card->source_entity_id, $decided);
    $order = fn (): DeliveryOutcome => azohoDelivery($this->services, $this->shop, ['invoice' => ['trigger' => 'on_order']])->order($this->id, azohoOrderEvent('OrderCreated'));
    $outcomes = [($this->deliver)($card), ($this->deliver)($card), ($this->deliver)(($this->cash)(10300)), $order()];

    expect(array_map(static fn (DeliveryOutcome $outcome) => [$outcome->kind, $outcome->code], $outcomes))->toBe(array_fill(0, 4, [DeliveryOutcome::PARKED, 'AZOHO_POLICY_VOUCHER_CURRENCY']))
        ->and(array_map(static fn ($subject) => $subject->toArray(), $outcomes[0]->wakeOn))->toContain(['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => '813'])
        ->and(DB::table(Reviews::TABLE)->count())->toBe(0)
        ->and([$this->fake->writes('/books/v3/invoices'), $this->fake->writes('/books/v3/customerpayments')])->toBe([[], []]);
})->with(['not known' => ['unknown', null], 'known' => ['promotional', null], 'known, only pays' => ['multi_purpose', null], 'decided' => ['unknown', 'promotional']]);

it('closes a question asked before about a card in another currency, and keeps an answer given first', function (bool $answered) {
    $this->shop = azohoShop([azohoCrownOrder()]);
    $card = ($this->card)('unknown', 2000);
    $clock = $this->services['clients']->clock();
    (new Reviews($clock))->raise(azohoConnections()->get($this->id), Reviews::VOUCHER_TREATMENT, Reviews::voucher($card->source_entity_id), ['payment_id' => $card->source_entity_id, 'order' => '813']);
    $source = new ZohoReviewSource(fn () => new Reviews($clock), fn () => new PaymentRows($clock), fn () => true, fn () => null,
        fn (string $id, string $payment, string $treatment) => azohoMapping(MappingDomains::VOUCHER_TREATMENT, $payment, $treatment, $id));
    [$item] = $source->open(1);
    DB::connection()->setTransactionManager(new DatabaseTransactionsManager());
    $answer = fn () => $source->resolveWith($item->id, 'promotional', 'manager:5', 'Asked before.');
    $answered && $answer();
    $outcome = ($this->deliver)($card);
    $late = $answered ? null : azohoCatch($answer);
    $review = DB::table(Reviews::TABLE)->first();

    expect($outcome->code)->toBe('AZOHO_POLICY_VOUCHER_CURRENCY')
        ->and($late === null ? null : $late::class)->toBe($answered ? null : ReviewException::class)
        ->and([$review->status, $review->closed_by, $review->action])->toBe($answered ? ['resolved', 'manager:5', 'promotional'] : ['resolved', Reviews::ITSELF, null])
        ->and((new MappingRepository())->getExact(new MappingQuery(MappingDomains::VOUCHER_TREATMENT, $card->source_entity_id, $this->id, 'live'))?->value)->toBe($answered ? 'promotional' : null)
        ->and(DB::table(Reviews::TABLE)->count())->toBe(1);
})->with(['answered first' => true, 'delivered first' => false]);

it('goes on, or asks, once the currency of the order is corrected', function (string $kind, string $code, array $asked) {
    ($this->promotionalItem)();
    $this->shop = azohoShop([azohoCrownOrder()]);
    $card = ($this->card)($kind, 2000);
    $waits = ($this->deliver)($card);
    $this->shop = azohoShop([azohoSimpleOrder(['revision' => 2])]);

    expect($waits->code)->toBe('AZOHO_POLICY_VOUCHER_CURRENCY')
        ->and(($this->deliver)($card)->code)->toBe($code)
        ->and(($this->reviews)())->toBe($asked);
})->with(['known' => ['promotional', '', []], 'not known' => ['unknown', 'AZOHO_POLICY_VOUCHER_TREATMENT', [Reviews::VOUCHER_TREATMENT]]]);

it('does not pass over a card in another currency that was used after the invoice was issued, unless it was returned', function (string $kind) {
    $this->shop = azohoShop([azohoCrownOrder()]);
    azohoInvoices($this->services, $this->shop)['exporter']->export($this->shop->orders['813'], $this->connection, 'on_order');
    $card = ($this->card)($kind, 2000);
    $waits = ($this->deliver)($card);
    $back = ($this->back)(2000, 'use-1');

    expect([$waits->kind, $waits->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_POLICY_VOUCHER_CURRENCY'])
        ->and(($this->records)('customerpayments'))->toBe([])
        ->and($kind === 'unknown' ? ($this->deliver)($back, ['refund' => ['export' => 'auto']])->code : ($this->deliver)($card)->receipt['payment']['skipped'] ?? null)->toBe($kind === 'unknown' ? 'AZOHO_POLICY_VOUCHER_CURRENCY' : 'voucher_discount');
})->with(['promotional', 'unknown']);

it('gives an order with net prices that adds up as before one line for the card that covers it', function () {
    ($this->promotionalItem)();
    ($this->netPrices)();
    $this->shop = azohoShop([azohoCoveredOrder(false, false, 0)]);
    ($this->deliver)(($this->card)('promotional', 12299));
    [$invoice] = ($this->records)('invoices');

    // Rounded by line, as here, Zoho's tax of the goods is a cent above the one of their sum.
    expect(($this->extra)())->toEqual([['Promotional gift card', -99.99, '9000000000111']])
        ->and([azohoTotalByDocument($invoice), $invoice['total']])->toEqual(['0.00', 0.01])
        ->and((bool) DB::table('azoho_documents')->value('drift_flag'))->toBeFalse();
});

it('leaves a card that only pays, in another currency than an issued invoice, to the check of the payment', function () {
    ($this->map)(MappingDomains::VOUCHER_ACCOUNT, '*', AZOHO_LIABILITY);
    $this->shop = azohoShop([azohoCrownOrder()]);
    azohoInvoices($this->services, $this->shop)['exporter']->export($this->shop->orders['813'], $this->connection, 'on_order');
    $outcome = ($this->deliver)(($this->card)('multi_purpose', 2000));

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_PAYMENT_CURRENCY_MISMATCH'])->and(($this->records)('customerpayments'))->toBe([]);
});
