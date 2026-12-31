<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Documents\Corrections\CorrectionDuty;
use Elcreator\aFina\Documents\Corrections\CorrectionLedger;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Refunds\AccountantRefunds;
use Elcreator\aZoho\Review\Reviews;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Support\Facades\DB;

const REPLACED_REFERENCE = 'REFUND-f0c1d2e3-0000-4000-8000-000000000002';

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $this->services = azohoServices($this->fake, azohoHttp($this->fake));
    $this->connection = azohoConnected($this->services, $this->fake);
    azohoInvoiceMappings($this->connection);
    azohoMapping(MappingDomains::PAYMENT_MODE, 'stripe', 'creditcard', $this->connection->id());
    azohoMapping(MappingDomains::DEPOSIT_ACCOUNT, 'stripe', '9000000000902', $this->connection->id());
    $this->shop = azohoShop([azohoSimpleOrder()]);
    $this->auto = ['refund' => ['export' => 'auto']];
    $this->refund = fn ($event) => azohoDelivery($this->services, $this->shop, $this->auto)->refund($this->connection->id(), $event);
    $this->poll = function (): array {
        $this->fake->advance(120);

        return azohoPoller($this->services, $this->shop, $this->auto)->poll(azohoConnections()->get($this->connection->id()));
    };
    azohoDelivery($this->services, $this->shop, $this->auto)->payment($this->connection->id(), azohoCapture());
    $this->invoiceId = (string) DB::table('azoho_documents')->where('doc_type', 'invoice')->value('zoho_id');
    $this->original = (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $this->connection->id(), $this->connection->environment(), $this->invoiceId)->id;
    $this->position = fn () => (new CorrectionQueries())->position($this->original);
    $this->notes = function &(): array {
        return $this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['creditnotes'];
    };
    // An aFina refund of the payment of the order, which settles the correction.
    $link = DB::table('afina_document_links')->where('type', 'order')->first();
    $payment = DB::table('afina_payments')->insertGetId(['uuid' => 'a1b2c3d4-0000-4000-8000-000000000001', 'connection_id' => $this->connection->id(), 'provider' => 'stripe',
        'environment' => $this->connection->environment(), 'commerce_source' => $link->source, 'order_local_type' => $link->local_type, 'order_local_id' => $link->target_id, 'context' => '{}',
        'create_operation_key' => 'test-payment', 'amount_minor' => 12300, 'currency' => 'EUR', 'ledger_kind' => 'final', 'status' => 'captured', 'captured_minor' => 12300,
        'created_at' => '2026-12-10 10:00:00', 'updated_at' => '2026-12-10 10:00:00']);
    DB::table('afina_refunds')->insert(['uuid' => $this->refundId = 'b1c2d3e4-0000-4000-8000-000000000001', 'payment_id' => $payment, 'parent_fact_id' => 'f0c1d2e3-0000-4000-8000-000000000001',
        'amount_minor' => 12300, 'currency' => 'EUR', 'status' => 'confirmed', 'created_at' => '2026-12-11 23:30:00', 'updated_at' => '2026-12-11 23:30:00']);
    $this->event = azohoRefund(12300, ['refund_id' => $this->refundId]);
    $this->void = function (string $id, bool $deleted = false): void {
        $notes = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['creditnotes'];

        if ($deleted) {
            unset($notes[$id]);
        } else {
            $notes[$id]['status'] = 'void';
            $notes[$id]['last_modified_time'] = $this->fake->now()->format('Y-m-d\TH:i:sO');
        }
    };
    $this->hand = function (string $reference = 'by hand', float $refund = 123.0, int $lines = 9): string {
        $books = $this->services['clients']->forConnection($this->connection);
        $invoice = $this->fake->record('invoices', $this->invoiceId);
        $id = (string) $books->post('/creditnotes', ['customer_id' => $invoice['customer_id'], 'date' => '2026-12-12', 'invoice_id' => $this->invoiceId, 'reference_number' => $reference, 'is_inclusive_tax' => true,
            'line_items' => array_map(fn (array $l) => array_intersect_key($l, array_flip(['item_id', 'name', 'quantity', 'rate', 'tax_id'])), array_slice($invoice['line_items'], 0, $lines))])->json('creditnote.creditnote_id');
        $books->post("/creditnotes/{$id}/refunds", ['date' => '2026-12-12', 'refund_mode' => 'creditcard', 'from_account_id' => '9000000000902', 'amount' => $refund]);
        $this->fake->advance(60);

        return $id;
    };
    $this->open = fn (): array => DB::table(Reviews::TABLE)->where('status', 'open')->orderBy('id')->pluck('code')->all();
    $this->made = fn (): int => count(array_filter($this->fake->calls('POST'), fn ($call) => $call->path === '/books/v3/creditnotes'));
});

it('settles the hand-made replacement of a voided or deleted credit note of aZoho by its refund', function (string $reference, bool $deleted) {
    $own = ($this->refund)($this->event)->receipt['creditnote_id'];
    $this->fake->advance(3600);
    ($this->void)($own, $deleted);
    $hand = ($this->hand)($reference);
    ($this->poll)();
    $task = DB::table(AccountantRefunds::TABLE)->first();
    $document = fn (string $id) => (new DocumentQueries())->findByExternal('zoho', $this->connection->id(), 'live', $id);
    [$first, $second] = ($this->position)()->corrections + [null, null];

    expect(($this->open)())->toBe([])
        ->and($task)->toMatchObject(['status' => AccountantRefunds::MATCHED, 'creditnote_id' => $hand, 'origin' => 'replaced', 'afina_refund_id' => $this->refundId])
        ->and($first)->toMatchObject(['status' => CorrectionRecord::WITHDRAWN, 'documentId' => $document($own)->id])
        ->and($second)->toMatchObject(['status' => CorrectionRecord::ISSUED, 'documentId' => $document($hand)->id, 'netMinor' => -12300])
        ->and(array_map(fn ($s) => [$s->ref, $s->amountMinor], $second->settlements))->toBe([[$this->refundId, 12300]])
        ->and(($this->position)()->duties(CorrectionDuty::REVIEW))->toHaveCount(method_exists(CorrectionLedger::class, 'identifySettlement') ? 0 : 1);

    // Delivered again: no second credit note beside the hand-made one.
    $made = ($this->made)();
    ($this->refund)($this->event);
    ($this->poll)();

    expect(($this->made)())->toBe($made)->and(DB::table(AccountantRefunds::TABLE)->count())->toBe(1)->and(($this->position)()->corrections)->toHaveCount(2);
})->with(['reference' => REPLACED_REFERENCE, 'invoice and amount' => 'by hand'])->with(['voided' => false, 'deleted' => true]);

it('leaves a hand-made credit note unmatched while aZoho\'s own stands, and takes it once that one is voided', function () {
    $own = ($this->refund)($this->event)->receipt['creditnote_id'];
    $this->fake->advance(3600);
    $hand = ($this->hand)();
    ($this->poll)();

    expect(($this->open)())->toBe([Reviews::CREDIT_NOTE_UNMATCHED])->and(DB::table(AccountantRefunds::TABLE)->count())->toBe(0);

    ($this->void)($own);
    ($this->poll)();

    expect(($this->open)())->toBe([])
        ->and(DB::table(AccountantRefunds::TABLE)->first())->toMatchObject(['status' => AccountantRefunds::MATCHED, 'creditnote_id' => $hand])
        ->and(array_column(array_map(fn ($c) => ['s' => $c->status], ($this->position)()->corrections), 's'))->toBe([CorrectionRecord::WITHDRAWN, CorrectionRecord::ISSUED]);
});

it('does not guess which of two hand-made credit notes replaces the voided one', function () {
    $own = ($this->refund)($this->event)->receipt['creditnote_id'];
    $this->fake->advance(3600);
    ($this->void)($own);
    ($this->hand)();
    ($this->hand)('by hand too');
    ($this->poll)();

    expect(($this->open)())->toBe([Reviews::CREDIT_NOTE_UNMATCHED, Reviews::CREDIT_NOTE_UNMATCHED])->and(DB::table(AccountantRefunds::TABLE)->count())->toBe(0);
});

it('does not take a hand-made credit note of another amount or with the reference of another refund', function (string $reference, int $lines, float $amount) {
    $own = ($this->refund)($this->event)->receipt['creditnote_id'];
    $this->fake->advance(3600);
    ($this->void)($own);
    ($this->hand)($reference, $amount, $lines);
    ($this->poll)();

    expect(($this->open)())->toBe([Reviews::CREDIT_NOTE_UNMATCHED])->and(DB::table(AccountantRefunds::TABLE)->count())->toBe(0);
})->with([['by hand', 1, 100.0], ['REFUND-somebody-else', 9, 123.0]]);

it('does not guess between two voided credit notes of the same amount, and takes the one the reference names', function (?string $reference) {
    DB::table('afina_refunds')->update(['amount_minor' => 5000]);
    $part = fn (string $fact) => azohoRefund(5000, ['fact_id' => $fact]);
    $package = ['refund' => ['export' => 'auto', 'partial_mode' => 'single_line']];
    azohoMapping(MappingDomains::ACCOUNT, 'refund_line', azohoRefundItem($this->services, $this->connection), $this->connection->id());
    $delivery = azohoDelivery($this->services, $this->shop, $package);

    foreach (['f0c1d2e3-0000-4000-8000-000000000002', 'f0c1d2e3-0000-4000-8000-000000000004'] as $fact) {
        $id = $delivery->refund($this->connection->id(), $part($fact))->receipt['creditnote_id'] ?? null;
        expect($id)->not->toBeNull();
        $ids[] = $id;
    }

    $this->fake->advance(3600);
    array_map($this->void, $ids);
    $books = $this->services['clients']->forConnection($this->connection);
    $line = $this->fake->record('creditnotes', $ids[0])['line_items'][0];
    $hand = (string) $books->post('/creditnotes', ['customer_id' => $this->fake->record('invoices', $this->invoiceId)['customer_id'], 'date' => '2026-12-12', 'invoice_id' => $this->invoiceId,
        'reference_number' => $reference ?? 'by hand', 'is_inclusive_tax' => true, 'line_items' => [array_intersect_key($line, array_flip(['item_id', 'name', 'quantity', 'rate', 'tax_id']))]])->json('creditnote.creditnote_id');
    $books->post("/creditnotes/{$hand}/refunds", ['date' => '2026-12-12', 'refund_mode' => 'creditcard', 'from_account_id' => '9000000000902', 'amount' => 50.0]);
    ($this->poll)();

    expect(DB::table(AccountantRefunds::TABLE)->pluck('status', 'refund_key')->all())->toBe($reference === null ? [] : ['f0c1d2e3-0000-4000-8000-000000000004' => AccountantRefunds::MATCHED])
        ->and(($this->open)())->toBe($reference === null ? [Reviews::CREDIT_NOTE_UNMATCHED] : []);
})->with([null, 'REFUND-f0c1d2e3-0000-4000-8000-000000000004']);

it('gives the replacement of a voided credit note to its own refund, not to an open task of the same invoice', function (bool $linkedFirst) {
    $own = ($this->refund)($this->event)->receipt['creditnote_id'];
    $this->fake->advance(3600);
    ($this->void)($own);
    ($this->poll)();
    azohoDelivery($this->services, $this->shop, ['refund' => ['export' => 'accountant']])->refund($this->connection->id(), azohoRefund(12300, ['fact_id' => 'f0c1d2e3-0000-4000-8000-000000000009']));
    $other = (int) DB::table(AccountantRefunds::TABLE)->value('id');
    $hand = ($this->hand)($linkedFirst ? 'REFUND-f0c1d2e3-0000-4000-8000-000000000009' : REPLACED_REFERENCE);

    if ($linkedFirst) {
        ($this->poll)();
        expect(DB::table(AccountantRefunds::TABLE)->where('id', $other)->value('creditnote_id'))->toBe($hand);
        ($this->notes)()[$hand]['reference_number'] = REPLACED_REFERENCE;
        DB::table('azoho_credit_notes')->where('creditnote_id', $hand)->update(['state' => 'due']);
    }

    ($this->poll)();
    $tasks = DB::table(AccountantRefunds::TABLE)->orderBy('id')->get();

    expect($tasks)->toHaveCount(2)
        ->and([$tasks[0]->status, $tasks[0]->creditnote_id])->toBe([AccountantRefunds::WAITING, null])
        ->and([$tasks[1]->reference, $tasks[1]->creditnote_id])->toBe([REPLACED_REFERENCE, $hand]);
})->with(['found with the reference' => false, 'linked to the other task before' => true]);

it('gives a credit note with the reference of a refund whose own credit note stands to no other task', function () {
    ($this->refund)($this->event);
    $this->fake->advance(3600);
    azohoDelivery($this->services, $this->shop, ['refund' => ['export' => 'accountant']])->refund($this->connection->id(), azohoRefund(12300, ['fact_id' => 'f0c1d2e3-0000-4000-8000-000000000009']));
    ($this->hand)(REPLACED_REFERENCE);
    ($this->poll)();

    expect(DB::table(AccountantRefunds::TABLE)->pluck('creditnote_id')->all())->toBe([null])
        ->and(($this->open)())->toContain(Reviews::CREDIT_NOTE_UNMATCHED);
});

it('makes no second credit note when the voided one was never settled and the refund comes again', function () {
    $own = ($this->refund)($this->event)->receipt['creditnote_id'];
    $this->fake->advance(3600);
    // As an attempt that stopped before it settled left it.
    foreach (DB::table('afina_external_refs')->where('external_id', $own)->get() as $row) {
        DB::table('afina_external_refs')->where('id', $row->id)->update(['metadata' => json_encode(['settled' => false] + json_decode($row->metadata, true))]);
    }
    ($this->void)($own);
    ($this->hand)(REPLACED_REFERENCE);
    ($this->poll)();
    $made = ($this->made)();

    expect(($this->refund)($this->event)->receipt)->toMatchArray(['skipped' => 'accountant_task'])->and(($this->made)())->toBe($made);
});

it('finishes on the next check a replacement whose task was stored right before the run ended', function () {
    $own = ($this->refund)($this->event)->receipt['creditnote_id'];
    $this->fake->advance(3600);
    ($this->void)($own);
    ($this->hand)(REPLACED_REFERENCE);
    $stopped = false;
    DB::listen(function ($query) use (&$stopped) {
        if (!$stopped && str_starts_with($query->sql, 'update "afina_document_corrections"')) {
            $stopped = true;
            throw new RuntimeException('killed');
        }
    });

    try {
        ($this->poll)();
    } catch (RuntimeException) {
    }

    expect($stopped)->toBeTrue()->and(DB::table(AccountantRefunds::TABLE)->value('status'))->toBe(AccountantRefunds::WAITING);

    ($this->poll)();

    expect(DB::table(AccountantRefunds::TABLE)->pluck('status')->all())->toBe([AccountantRefunds::MATCHED])
        ->and(($this->open)())->toBe([])
        ->and(array_map(fn ($c) => [$c->status, $c->settledMinor()], ($this->position)()->corrections))->toBe([[CorrectionRecord::WITHDRAWN, 12300], [CorrectionRecord::ISSUED, 12300]]);
});

it('takes the payment and the refund from aFina for a credit note of an earlier version, and leaves one without a payment unmatched', function (bool $known) {
    $own = ($this->refund)($this->event)->receipt['creditnote_id'];
    $this->fake->advance(3600);

    foreach (DB::table('afina_external_refs')->where('external_id', $own)->get() as $row) {
        DB::table('afina_external_refs')->where('id', $row->id)->update(['metadata' => json_encode(array_diff_key(json_decode($row->metadata, true), ['payment_id' => 1, 'afina_refund_id' => 1]))]);
    }

    $known || DB::table('afina_document_links')->where(['type' => 'payment', 'relation' => 'refund'])->delete();
    ($this->void)($own);
    ($this->hand)(REPLACED_REFERENCE);
    ($this->poll)();
    $task = DB::table(AccountantRefunds::TABLE)->first();

    if (!$known) {
        expect($task)->toBeNull()->and(($this->open)())->toBe([Reviews::CREDIT_NOTE_UNMATCHED]);

        return;
    }

    expect($task)->toMatchObject(['status' => AccountantRefunds::MATCHED, 'payment_id' => 'a3f0c1d2-0000-4000-8000-000000000001', 'afina_refund_id' => $this->refundId])
        ->and(($this->position)()->corrections[1]->settledMinor())->toBe(12300)
        // The column holds 8 characters.
        ->and(strlen(AccountantRefunds::FROM_REPLACED))->toBeLessThanOrEqual(8);
})->with(['known' => true, 'no payment' => false]);
