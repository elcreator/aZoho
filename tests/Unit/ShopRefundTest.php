<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\Corrections\CorrectionLedger;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Documents\Corrections\Settlement;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\Internal\InternalCapture;
use Elcreator\aFina\Finance\Internal\InternalPayments;
use Elcreator\aFina\Finance\Internal\InternalRefund;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\Outbox\EventStore;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Delivery\Consumers;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Refunds\AccountantRefunds;
use Elcreator\aZoho\Review\Reviews;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Config\Repository;
use Illuminate\Support\Facades\DB;

/*
 * A return a person recorded in the shop (aFina 0.1.85): the events are those aFina's Finance stores for a row of the
 * sCommerce ledger, read as the consumer sees them.
 */
beforeEach(function () {
    if (!class_exists(InternalRefund::class) || !class_exists(CorrectionLedger::class)) {
        $this->markTestSkipped('This aFina records no refund of a shop payment.');
    }

    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $this->services = azohoServices($this->fake, azohoHttp($this->fake));
    $this->connection = azohoConnected($this->services, $this->fake);
    azohoInvoiceMappings($this->connection);
    azohoMapping(MappingDomains::PAYMENT_MODE, 'cash', 'cash', $this->connection->id());
    azohoMapping(MappingDomains::DEPOSIT_ACCOUNT, 'cash', '9000000000902', $this->connection->id());
    $this->shop = azohoShop([azohoSimpleOrder()]);
    $providers = new ProviderRegistry();
    $providers->registerInternalSource('scommerce');
    $this->finance = new InternalPayments($providers, new OutboxPublisher(new SubscriptionRegistry(), 'eu'));
    // As aFina's ShopPayments reports row $row of the shop's ledger.
    $this->receive = fn (int $row = 41, int $minor = 12300): IntegrationEvent => azohoShopView($this->connection, DB::transaction(fn () => $this->finance->capture(new InternalCapture(
        source: 'scommerce', reference: "ledger:{$row}", money: new Money($minor, 'EUR'), environment: 'live', ledgerKind: 'final', commerceSource: 'scommerce', orderLocalId: '813',
        methodCode: 'cash', occurredAt: '2026-12-09T12:00:00.000Z', actorId: 'manager:5', shopRecorded: true)))->eventId);
    $this->return = fn (int $minor = 12300, int $row = 42, int $of = 41): IntegrationEvent => azohoShopView($this->connection, DB::transaction(fn () => $this->finance->refund(new InternalRefund(
        source: 'scommerce', reference: "ledger:{$row}", captureReference: "ledger:{$of}", money: new Money($minor, 'EUR'), reason: 'Returned', occurredAt: '2026-12-11T12:00:00.000Z')))->eventId);
    $this->deliver = function (IntegrationEvent $event, array $refund = ['export' => 'auto']): DeliveryOutcome {
        $delivery = azohoDelivery($this->services, $this->shop, ['refund' => $refund]);

        return $event->event_type === 'PaymentRefunded' ? $delivery->refund($this->connection->id(), $event) : $delivery->payment($this->connection->id(), $event);
    };
    $this->records = fn (string $collection): array => array_values($this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID][$collection]);
    $this->corrections = function (): array {
        $invoice = (string) DB::table('azoho_documents')->where('doc_type', 'invoice')->value('zoho_id');

        return (new CorrectionQueries())->position((new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $this->connection->id(), $this->connection->environment(), $invoice)->id)->corrections;
    };
    $this->settlements = fn (): array => array_merge(...array_map(fn (CorrectionRecord $c) => array_map(fn ($s) => [$s->kind, $s->ref, $s->amountMinor], $c->settlements), ($this->corrections)()));
});

/** The stored event as the payments consumer of the connection gets it. */
function azohoShopView(Elcreator\aFina\Connections\Connection $connection, string $eventId): IntegrationEvent
{
    $config = new Repository(['cms' => ['settings' => ['aFina' => ['minimisation' => []]]]]);
    [, $consumer] = (new Consumers(static fn () => throw new LogicException('Not delivered here.')))->register(new SubscriptionRegistry(), $config, [$connection]);

    return Minimiser::fromConfig((array) $config->get('cms.settings.aFina.minimisation'))->project((new EventStore())->find($eventId), $consumer)->event;
}

it('makes the credit note of a cash return recorded in the shop, refunded from the account of cash and settled by aFina\'s refund', function () {
    $paid = ($this->deliver)(($this->receive)());
    $event = ($this->return)();
    $outcome = ($this->deliver)($event);
    [$refund] = ($this->records)('creditnote_refunds');

    expect([$event->connection_id, $event->payload['provider'], $event->payload['method_code'], $event->payload['provider_ref']])->toBe([null, 'scommerce', 'cash', 'ledger:42'])
        ->and($paid->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt)->toHaveKeys(['creditnote_id', 'correction_id'])
        ->and($outcome->receipt)->not->toHaveKeys(['correction_error', 'correction_settlement_error'])
        ->and($outcome->receipt['refunded'])->toBe('123.00')
        ->and($refund)->toMatchArray(['date' => '2026-12-11', 'refund_mode' => 'cash', 'from_account_id' => '9000000000902', 'reference_number' => 'ledger:42'])
        ->and(($this->settlements)())->toBe([[Settlement::REFUND, $event->payload['refund_id'], 12300]])
        ->and(($this->corrections)()[0]->outstandingMinor())->toBe(0);
});

it('credits, refunds and settles a shop return once when the event is delivered twice', function () {
    ($this->deliver)(($this->receive)());
    $event = ($this->return)();
    $first = ($this->deliver)($event);
    $events = DB::table('afina_events')->where('event_type', 'PaymentRefunded')->count();
    $second = ($this->deliver)($event);

    expect($second->receipt)->toBe($first->receipt)
        ->and(($this->records)('creditnotes'))->toHaveCount(1)
        ->and(($this->records)('creditnote_refunds'))->toHaveCount(1)
        ->and(($this->settlements)())->toHaveCount(1)
        // Nothing is given back again: aFina holds the one refund the shop recorded.
        ->and(DB::table('afina_refunds')->count())->toBe(1)
        ->and((int) DB::table('afina_payments')->value('refunded_minor'))->toBe(12300)
        ->and(DB::table('afina_events')->where('event_type', 'PaymentRefunded')->count())->toBe($events);
});

it('takes a part returned in the shop by the setting for parts, and each part on its own', function () {
    ($this->deliver)(($this->receive)());
    $event = ($this->return)(2000);
    $asked = ($this->deliver)($event);
    azohoMapping(MappingDomains::ACCOUNT, 'refund_line', azohoRefundItem($this->services, $this->connection), $this->connection->id());
    $line = ['export' => 'auto', 'partial_mode' => 'single_line'];
    $first = ($this->deliver)($event, $line);
    $rest = ($this->return)(3000, 43);
    $second = ($this->deliver)($rest, $line);

    expect([$asked->kind, $asked->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_CREDITNOTE_PARTIAL_NEEDS_DECISION'])
        ->and([$first->kind, $first->receipt['refunded'] ?? null])->toBe([DeliveryOutcome::SUCCEEDED, '20.00'])
        ->and([$second->kind, $second->receipt['refunded'] ?? null])->toBe([DeliveryOutcome::SUCCEEDED, '30.00'])
        ->and(($this->settlements)())->toEqualCanonicalizing([[Settlement::REFUND, $event->payload['refund_id'], 2000], [Settlement::REFUND, $rest->payload['refund_id'], 3000]]);
});

it('leaves a shop return to the accountant as one task with aFina\'s refund, and sends nothing', function () {
    ($this->deliver)(($this->receive)());
    $event = ($this->return)();
    ($this->deliver)($event, ['export' => 'accountant']);
    ($this->deliver)($event, ['export' => 'accountant']);

    expect(DB::table(AccountantRefunds::TABLE)->count())->toBe(1)
        ->and((array) DB::table(AccountantRefunds::TABLE)->first())->toMatchArray(['afina_refund_id' => $event->payload['refund_id'], 'method_code' => 'cash', 'payment_mode' => 'cash',
            'account_id' => '9000000000902', 'provider_ref' => 'ledger:42', 'refunded_on' => '2026-12-11', 'status' => AccountantRefunds::WAITING])
        ->and(DB::table(Reviews::TABLE)->where('status', 'open')->pluck('code')->all())->toBe([Reviews::CREDIT_NOTE_TASK])
        ->and(($this->records)('creditnotes'))->toBe([]);
});

it('skips a shop return while refunds are off, as any refund', function () {
    ($this->deliver)(($this->receive)());

    expect(($this->deliver)(($this->return)(), ['export' => 'off'])->receipt)->toBe(['skipped' => 'refund_export_off'])
        ->and(($this->records)('creditnotes'))->toBe([]);
});

it('holds the return of a receipt that was never exported where a refund of an unknown gateway payment waits', function (bool $invoiced, string $code) {
    if ($invoiced) {
        azohoInvoices($this->services, $this->shop)['exporter']->export($this->shop->orders['813'], $this->connection, 'on_order');
        $id = (string) DB::table('azoho_documents')->value('zoho_id');
        $this->services['clients']->forConnection($this->connection)->post("/invoices/{$id}/status/sent");
    }

    // In aFina, but no delivery took it to Zoho.
    ($this->receive)();
    $shop = ($this->deliver)(($this->return)());
    $gateway = ($this->deliver)(azohoRefund(12300, ['method_code' => 'cash']));

    expect($shop->code)->toBe($code)
        ->and([$shop->kind, $shop->code])->toBe([$gateway->kind, $gateway->code])
        ->and(($this->records)('creditnotes'))->toBe([]);
})->with(['without an invoice' => [false, 'AZOHO_REFUND_INVOICE_MISSING'], 'with an invoice nobody paid in Zoho' => [true, 'AZOHO_POLICY_REFUND_UNPAID']]);
