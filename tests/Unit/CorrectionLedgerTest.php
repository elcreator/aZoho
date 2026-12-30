<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\Corrections\Correction;
use Elcreator\aFina\Documents\Corrections\CorrectionException;
use Elcreator\aFina\Documents\Corrections\CorrectionLedger;
use Elcreator\aFina\Documents\Corrections\CorrectionLine;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Documents\Corrections\Settlement;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Delivery\Consumers;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Exceptions\PolicyException;
use Elcreator\aZoho\Refunds\AccountantRefunds;
use Elcreator\aZoho\Refunds\LedgerCorrections;
use Elcreator\aZoho\Refunds\RefundExporter;
use Elcreator\aZoho\Review\Reviews;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Elcreator\aZoho\Testing\Fault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $this->services = azohoServices($this->fake, azohoHttp($this->fake));
    $this->connection = azohoConnected($this->services, $this->fake);
    azohoInvoiceMappings($this->connection);
    azohoMapping(MappingDomains::PAYMENT_MODE, 'stripe', 'creditcard', $this->connection->id());
    azohoMapping(MappingDomains::DEPOSIT_ACCOUNT, 'stripe', '9000000000902', $this->connection->id());
    $this->shop = azohoShop([azohoSimpleOrder()]);
    $this->delivery = fn (array $package) => azohoDelivery($this->services, $this->shop, $package);
    $this->refund = fn ($event, array $package = ['refund' => ['export' => 'auto']]) => ($this->delivery)($package)->refund($this->connection->id(), $event);
    ($this->delivery)(['refund' => ['export' => 'auto']])->payment($this->connection->id(), azohoCapture());
    $this->invoiceId = (string) DB::table('azoho_documents')->where('doc_type', 'invoice')->value('zoho_id');
    $this->original = (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $this->connection->id(), $this->connection->environment(), $this->invoiceId)->id;
    $this->corrections = fn (): array => (new CorrectionQueries())->position($this->original)->corrections;
    $this->key = LedgerCorrections::key($this->connection->id(), 'f0c1d2e3-0000-4000-8000-000000000002');
    $this->creditNotesSent = fn (): int => count(array_filter($this->fake->calls('POST'), fn ($call) => $call->path === '/books/v3/creditnotes'));
    // An aFina refund of a payment made for the order, as the kernel keeps it once the money went back.
    $this->afinaRefund = function (int $minor = 12300): string {
        $link = DB::table('afina_document_links')->where('type', 'order')->first();
        $payment = DB::table('afina_payments')->insertGetId(['uuid' => 'a1b2c3d4-0000-4000-8000-00000000000' . DB::table('afina_payments')->count(), 'connection_id' => $this->connection->id(), 'provider' => 'stripe', 'environment' => $this->connection->environment(),
            'commerce_source' => $link->source, 'order_local_type' => $link->local_type, 'order_local_id' => $link->target_id, 'context' => '{}', 'create_operation_key' => 'test-payment-' . DB::table('afina_payments')->count(), 'amount_minor' => 12300,
            'currency' => 'EUR', 'ledger_kind' => 'final', 'status' => 'captured', 'captured_minor' => 12300, 'created_at' => '2026-12-10 10:00:00', 'updated_at' => '2026-12-10 10:00:00']);
        $uuid = 'b1c2d3e4-0000-4000-8000-00000000000' . DB::table('afina_refunds')->count();
        DB::table('afina_refunds')->insert(['uuid' => $uuid, 'payment_id' => $payment, 'parent_fact_id' => 'f0c1d2e3-0000-4000-8000-000000000001', 'amount_minor' => $minor,
            'currency' => 'EUR', 'status' => 'confirmed', 'created_at' => '2026-12-11 23:30:00', 'updated_at' => '2026-12-11 23:30:00']);

        return $uuid;
    };
    // The accountant voids (or deletes) a credit note in Zoho: the first one unless named; aZoho sees it when it next reads it.
    $this->void = function (?string $id = null, bool $deleted = false): void {
        $notes = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['creditnotes'];
        $id ??= (string) array_key_first($notes);

        if ($deleted) {
            unset($notes[$id]);
        } else {
            $notes[$id]['status'] = 'void';
        }
    };
});

it('records the credit note of a refund as an issued correction of the invoice, settled by aFina\'s refund', function () {
    $refundId = ($this->afinaRefund)();
    $outcome = ($this->refund)(azohoRefund(12300, ['refund_id' => $refundId]));
    [$correction] = ($this->corrections)();
    $creditNote = (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $this->connection->id(), $this->connection->environment(), $outcome->receipt['creditnote_id']);

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt['correction_id'])->toBe($correction->id)
        ->and($correction)->toMatchObject(['source' => 'zoho', 'key' => $this->key, 'status' => CorrectionRecord::ISSUED, 'route' => Correction::API, 'netMinor' => -12300,
            'currency' => 'EUR', 'documentId' => $creditNote->id, 'issuedOn' => '2026-12-12', 'reasonCode' => 'refund'])
        ->and(array_sum(array_map(fn (CorrectionLine $l) => $l->baseDeltaMinor + $l->vatDeltaMinor, $correction->lines)))->toBe(-12300)
        ->and($correction->settlements)->toHaveCount(1)
        ->and($correction->settlements[0])->toMatchObject(['kind' => Settlement::REFUND, 'ref' => $refundId, 'amountMinor' => 12300, 'settledOn' => '2026-12-12', 'actor' => 'azoho'])
        ->and($correction->outstandingMinor())->toBe(0);

    // Delivered again: nothing new in Zoho or in the ledger.
    ($this->refund)(azohoRefund(12300, ['refund_id' => $refundId]));

    expect(($this->corrections)())->toHaveCount(1)->and(($this->creditNotesSent)())->toBe(1);
});

it('reserves the credit note before Zoho is asked, so a refusal of the ledger sends nothing', function () {
    (new CorrectionLedger())->record(new Correction($this->original, 'manager', 'by-hand-1', 'EUR', [new CorrectionLine('23', -813, -187)], route: Correction::EXTERNAL,
        evidence: 'Credit note 7 in the bank file', actor: 'manager:5'));
    $outcome = ($this->refund)(azohoRefund());

    expect($outcome->kind)->toBe(DeliveryOutcome::PARKED)
        ->and($outcome->code)->toBe('AZOHO_REFUND_LEDGER_REFUSED')
        ->and(($this->creditNotesSent)())->toBe(0)
        ->and(DB::table('azoho_documents')->where(['doc_type' => 'credit_note', 'status' => 'pending'])->count())->toBe(0)
        ->and(array_map(fn ($c) => $c->source, ($this->corrections)()))->toBe(['manager'])
        ->and($outcome->wakeAt?->format('Y-m-d H:i:s'))->toBe('2026-12-10 11:00:00')
        ->and($outcome->error)->toContain('correction ledger refuses')
        ->and($outcome->until)->toBeNull();
});

it('makes the credit note once by itself when what the ledger held is taken back, and nothing while it is refused again', function () {
    $ledger = new CorrectionLedger();
    $other = $ledger->reserve(new Correction($this->original, 'manager', 'by-hand-1', 'EUR', [new CorrectionLine('23', -813, -187)], actor: 'manager:5'));
    $codes = [($this->refund)(azohoRefund())->code, ($this->refund)(azohoRefund())->code];

    expect($codes)->toBe(['AZOHO_REFUND_LEDGER_REFUSED', 'AZOHO_REFUND_LEDGER_REFUSED'])->and(($this->creditNotesSent)())->toBe(0);

    $ledger->abandon($other->id, 'not_needed');
    $outcomes = [($this->refund)(azohoRefund())->kind, ($this->refund)(azohoRefund())->kind];

    expect($outcomes)->toBe([DeliveryOutcome::SUCCEEDED, DeliveryOutcome::SUCCEEDED])->and(($this->creditNotesSent)())->toBe(1);
});

it('sends no credit note the ledger cannot hold because its lines do not tell their tax', function () {
    $invoice = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'][$this->invoiceId];

    foreach ($invoice['line_items'] as &$line) {
        // A tax Zoho does not tell the rate of here and aZoho has no mapping for.
        [$line['tax_id'], $line['tax_percentage']] = ['9000000999999', null];
    }

    unset($line);
    $outcome = ($this->refund)(azohoRefund());

    expect($outcome->kind)->toBe(DeliveryOutcome::PARKED)
        ->and($outcome->code)->toBe('AZOHO_POLICY_CREDITS_UNCLEAR')
        ->and(($this->creditNotesSent)())->toBe(0)
        ->and(DB::table('azoho_documents')->where(['doc_type' => 'credit_note', 'status' => 'pending'])->count())->toBe(0)
        ->and(($this->corrections)())->toBe([]);
});

it('frees the amount aZoho kept for the credit note when the ledger fails, and sends nothing', function () {
    Schema::table('afina_document_corrections', fn ($table) => $table->dropColumn('reason_code'));
    $outcome = ($this->refund)(azohoRefund());

    expect($outcome->kind)->not->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->creditNotesSent)())->toBe(0)
        ->and(DB::table('azoho_documents')->where(['doc_type' => 'credit_note', 'status' => 'pending'])->count())->toBe(0);
});

it('keeps the reservation while the answer of Zoho is lost, and issues it with the credit note found after', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/creditnotes');
    ($this->refund)(azohoRefund());
    [$reserved] = ($this->corrections)();

    expect($reserved)->toMatchObject(['key' => $this->key, 'status' => CorrectionRecord::PENDING, 'netMinor' => -12300, 'documentId' => null]);

    $outcome = ($this->refund)(azohoRefund());
    [$issued] = ($this->corrections)();

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->corrections)())->toHaveCount(1)
        ->and($issued)->toMatchObject(['id' => $reserved->id, 'status' => CorrectionRecord::ISSUED, 'route' => Correction::API])
        ->and($issued->documentId)->not->toBeNull()
        ->and(($this->creditNotesSent)())->toBe(1);
});

it('takes the reservation back when Zoho refuses the credit note, and reserves the next one afresh', function () {
    $this->fake->inject(Fault::invalidJson(400), 'POST', '/books/v3/creditnotes');
    $refused = ($this->refund)(azohoRefund());
    [$abandoned] = ($this->corrections)();

    expect($refused->kind)->not->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($abandoned)->toMatchObject(['key' => $this->key, 'status' => CorrectionRecord::ABANDONED, 'reasonCode' => LedgerCorrections::ISSUER_REFUSED]);

    $outcome = ($this->refund)(azohoRefund());
    [, $issued] = ($this->corrections)();

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($issued)->toMatchObject(['key' => $this->key . '/2', 'status' => CorrectionRecord::ISSUED, 'netMinor' => -12300]);
});

it('keeps a settlement the ledger refuses with the credit note and still ends the refund', function () {
    $outcome = ($this->refund)(azohoRefund(12300, ['refund_id' => 'c0ffee00-0000-4000-8000-000000000009']));
    [$correction] = ($this->corrections)();

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt['correction_settlement_error'])->toBe('refund_unknown')
        ->and($correction->status)->toBe(CorrectionRecord::ISSUED)
        ->and($correction->settlements)->toBe([]);
});

it('withdraws a credit note voided in Zoho and reserves the next one of the invoice in the same lock', function () {
    azohoNeedsWithdraw($this);
    $first = ($this->refund)(azohoRefund())->receipt['creditnote_id'];
    ($this->void)($first);
    $outcome = ($this->refund)(azohoRefund(12300, ['fact_id' => 'second']));
    [$withdrawn, $issued] = ($this->corrections)();
    $document = (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $this->connection->id(), $this->connection->environment(), $first);

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt)->not->toHaveKey('correction_error')
        ->and(($this->creditNotesSent)())->toBe(2)
        ->and($document->status())->toBe(DocumentStatus::CANCELLED)
        ->and($withdrawn)->toMatchObject(['documentId' => $document->id, 'status' => CorrectionRecord::WITHDRAWN, 'withdrawnReason' => LedgerCorrections::VOIDED, 'withdrawnBy' => 'azoho'])
        ->and($issued)->toMatchObject(['id' => $outcome->receipt['correction_id'], 'status' => CorrectionRecord::ISSUED, 'netMinor' => -12300]);

    // Delivered again: nothing new in Zoho or in the ledger.
    ($this->refund)(azohoRefund(12300, ['fact_id' => 'second']));

    expect(($this->corrections)())->toEqual([$withdrawn, $issued])->and(($this->creditNotesSent)())->toBe(2);
});

it('takes a replacement larger than the voided credit note when the ledger has room for it', function () {
    azohoNeedsWithdraw($this);
    ($this->refund)(azohoRefund(10000, ['lines' => [['line_key' => 'l1', 'amount_minor' => 10000, 'quantity' => '1']]]));
    ($this->void)();
    $outcome = ($this->refund)(azohoRefund(12300, ['fact_id' => 'second']));

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(array_map(fn ($c) => [$c->status, $c->netMinor], ($this->corrections)()))->toBe([[CorrectionRecord::WITHDRAWN, -10000], [CorrectionRecord::ISSUED, -12300]]);
});

it('does not pass over another correction of the invoice for a credit note voided in Zoho, and still withdraws the voided one', function () {
    azohoNeedsWithdraw($this);
    $line = ['lines' => [['line_key' => 'l1', 'amount_minor' => 10000, 'quantity' => '1']]];
    ($this->refund)(azohoRefund(10000, $line));
    ($this->void)();
    (new CorrectionLedger())->record(new Correction($this->original, 'manager', 'by-hand-1', 'EUR', [new CorrectionLine('23', -813, -187)], route: Correction::EXTERNAL,
        evidence: 'Credit note 7 in the bank file', actor: 'manager:5'));
    // 113.00 is left with the voided credit note taken back.
    $refused = ($this->refund)(azohoRefund(12300, ['fact_id' => 'second']));

    expect($refused->kind)->toBe(DeliveryOutcome::PARKED)
        ->and($refused->code)->toBe('AZOHO_REFUND_LEDGER_REFUSED')
        ->and(($this->creditNotesSent)())->toBe(1)
        ->and(DB::table('azoho_documents')->where(['doc_type' => 'credit_note', 'status' => 'pending'])->count())->toBe(0)
        ->and(array_map(fn ($c) => $c->status, ($this->corrections)()))->toBe([CorrectionRecord::WITHDRAWN, CorrectionRecord::ISSUED]);

    $outcome = ($this->refund)(azohoRefund(10000, ['fact_id' => 'third'] + $line));

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->creditNotesSent)())->toBe(2)
        ->and((new CorrectionQueries())->position($this->original)->remainingMinor)->toBe(1300);
});

it('withdraws a credit note voided or deleted in Zoho once, when it next reads the credit notes of the invoice', function (bool $deleted) {
    azohoNeedsWithdraw($this);
    $refunds = azohoRefunds($this->services, $this->shop, ['refund' => ['export' => 'auto']])['refunds'];
    $first = ($this->refund)(azohoRefund())->receipt['creditnote_id'];
    ($this->void)($first, $deleted);
    $invoice = $this->fake->record('invoices', $this->invoiceId);
    $refunds->credited($this->connection, $this->invoiceId, $invoice);
    [$withdrawn] = ($this->corrections)();
    $this->fake->advance(60);
    $refunds->credited($this->connection, $this->invoiceId, $invoice);

    expect($withdrawn)->toMatchObject(['status' => CorrectionRecord::WITHDRAWN, 'withdrawnReason' => LedgerCorrections::VOIDED])
        ->and(($this->corrections)())->toEqual([$withdrawn])
        ->and((new CorrectionQueries())->position($this->original)->remainingMinor)->toBe(12300);
})->with(['voided' => false, 'deleted' => true]);

it('holds the next credit note of an invoice whose voided credit note was opened again in Zoho', function () {
    azohoNeedsWithdraw($this);
    $line = ['lines' => [['line_key' => 'l1', 'amount_minor' => 10000, 'quantity' => '1']]];
    $first = ($this->refund)(azohoRefund(10000, $line))->receipt['creditnote_id'];
    $status = $this->fake->record('creditnotes', $first)['status'];
    ($this->void)($first);
    expect(($this->refund)(azohoRefund(10000, ['fact_id' => 'second'] + $line))->kind)->toBe(DeliveryOutcome::SUCCEEDED);

    $this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['creditnotes'][$first]['status'] = $status;
    $held = ($this->refund)(azohoRefund(10000, ['fact_id' => 'third'] + $line));

    expect($held->kind)->toBe(DeliveryOutcome::PARKED)
        ->and($held->code)->toBe('AZOHO_POLICY_CREDITS_UNCLEAR')
        ->and(($this->creditNotesSent)())->toBe(2);
});

it('parks a credit note that needs the room of a voided one with an aFina that cannot withdraw, and never sends it unreserved', function () {
    $ledger = new LedgerCorrections(new CorrectionLedger(), new CorrectionQueries(), withdraws: false);
    $package = ['refund' => ['export' => 'auto']];
    $wired = azohoRefunds($this->services, $this->shop, $package, corrections: $ledger);
    $refund = fn ($event) => azohoDelivery($this->services, $this->shop, $package, wired: $wired)->refund($this->connection->id(), $event);
    $refund(azohoRefund());
    ($this->void)();
    $refused = $refund(azohoRefund(12300, ['fact_id' => 'second']));
    $wired['refunds']->credited($this->connection, $this->invoiceId, $this->fake->record('invoices', $this->invoiceId));

    expect($ledger->withdraws())->toBeFalse()
        ->and(LedgerCorrections::make()->withdraws())->toBeTrue()
        ->and($refused->kind)->toBe(DeliveryOutcome::PARKED)
        ->and($refused->code)->toBe('AZOHO_REFUND_LEDGER_REFUSED')
        ->and(($this->creditNotesSent)())->toBe(1)
        ->and(DB::table('azoho_documents')->where(['doc_type' => 'credit_note', 'status' => 'pending'])->count())->toBe(0)
        ->and(array_map(fn ($c) => $c->status, ($this->corrections)()))->toBe([CorrectionRecord::ISSUED]);
});

it('records the part of a credit note applied to its own invoice once, for exactly that amount', function () {
    azohoNeedsWithdraw($this);
    ['correction_id' => $id] = ($this->refund)(azohoRefund())->receipt;
    $ledger = LedgerCorrections::make();
    $settled = $ledger->applied($id, $this->original, 7300, 'EUR', '2026-12-12');

    expect($ledger->applied($id, $this->original, 7300, 'EUR', '2026-12-12'))->toBe($settled)
        ->and(fn () => $ledger->applied($id, $this->original, 7000, 'EUR', null))->toThrow(CorrectionException::class)
        ->and(array_map(fn ($s) => [$s->kind, $s->ref, $s->amountMinor], (new CorrectionQueries())->find($id)->settlements))->toBe([[Settlement::APPLIED, $this->original, 7300]]);
});

it('records the accountant\'s credit note by the external route and settles it with aFina\'s refund', function () {
    $refundId = ($this->afinaRefund)();
    $package = ['refund' => ['export' => 'accountant']];
    ($this->refund)(azohoRefund(12300, ['refund_id' => $refundId]), $package);
    $id = azohoHandCreditNote($this);
    $this->fake->advance(120);
    azohoPoller($this->services, $this->shop, $package)->poll(azohoConnections()->get($this->connection->id()));
    [$correction] = ($this->corrections)();

    expect(DB::table(AccountantRefunds::TABLE)->value('status'))->toBe(AccountantRefunds::MATCHED)
        ->and(DB::table(AccountantRefunds::TABLE)->value('afina_refund_id'))->toBe($refundId)
        ->and($correction)->toMatchObject(['key' => $this->key, 'status' => CorrectionRecord::ISSUED, 'route' => Correction::EXTERNAL, 'actor' => 'accountant', 'netMinor' => -12300])
        ->and($correction->evidence)->toContain("(id {$id})")
        ->and($correction->settlements[0])->toMatchObject(['kind' => Settlement::REFUND, 'ref' => $refundId, 'amountMinor' => 12300]);
});

it('withdraws the accountant\'s credit note voided in Zoho and records the one matched after it by the external route', function () {
    azohoNeedsWithdraw($this);
    $refundId = ($this->afinaRefund)();
    $package = ['refund' => ['export' => 'accountant']];
    $poll = fn () => azohoPoller($this->services, $this->shop, $package)->poll(azohoConnections()->get($this->connection->id()));
    ($this->refund)(azohoRefund(12300, ['refund_id' => $refundId]), $package);
    $first = azohoHandCreditNote($this);
    $this->fake->advance(120);
    $poll();
    // Its refund taken back in Zoho first, then voided.
    ($this->void)($first);
    $second = azohoHandCreditNote($this);
    $this->fake->advance(120);
    $poll();
    $poll();
    [$withdrawn, $issued] = ($this->corrections)() + [null, null];
    $document = fn (string $id) => (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $this->connection->id(), $this->connection->environment(), $id);

    expect(DB::table(AccountantRefunds::TABLE)->first())->toMatchObject(['status' => AccountantRefunds::MATCHED, 'creditnote_id' => $second])
        ->and($document($first)->status())->toBe(DocumentStatus::CANCELLED)
        ->and($withdrawn)->toMatchObject(['key' => $this->key, 'documentId' => $document($first)->id, 'status' => CorrectionRecord::WITHDRAWN, 'withdrawnReason' => LedgerCorrections::VOIDED])
        ->and($issued)->toMatchObject(['key' => $this->key . '/2', 'documentId' => $document($second)->id, 'status' => CorrectionRecord::ISSUED, 'route' => Correction::EXTERNAL])
        // The withdrawn one keeps the record of its settlement, for a person to look at, on every aFina.
        ->and(array_map(fn ($s) => [$s->kind, $s->ref, $s->amountMinor], $withdrawn->settlements))->toBe([[Settlement::REFUND, $refundId, 12300]])
        // Only an aFina that frees the refund of a withdrawn correction (ACC-12y) lets the replacement be settled by it.
        ->and(array_map(fn ($s) => [$s->kind, $s->ref, $s->amountMinor], $issued->settlements))->toBe(azohoFreesWithdrawnRefund() ? [[Settlement::REFUND, $refundId, 12300]] : [])
        // What waits in the ledger: the withdrawn one's settlement for a person, until an aFina sees that the replacement took it over,
        // and, where the refund stays with the withdrawn one, the replacement's too.
        ->and(array_map(fn ($d) => [$d->kind, $d->code, $d->correctionId, $d->amountMinor], (new CorrectionQueries())->position($this->original)->duties))->toBe(array_merge(
            azohoSeesRefundTakenOver() ? [] : [['review', 'withdrawn_settled', $withdrawn->id, 12300]], azohoFreesWithdrawnRefund() ? [] : [['settlement_due', null, $issued->id, 12300]]))
        // aZoho's own task is closed and none of its reviews waits.
        ->and(DB::table(Reviews::TABLE)->pluck('status')->unique()->values()->all())->toBe([Reviews::RESOLVED]);
});

it('withdraws the accountant\'s credit note voided or deleted in Zoho after it stopped fitting its task, when no task holds it', function (bool $deleted) {
    azohoNeedsWithdraw($this);
    $package = ['refund' => ['export' => 'accountant']];
    $poll = fn () => azohoPoller($this->services, $this->shop, $package)->poll(azohoConnections()->get($this->connection->id()));
    ($this->refund)(azohoRefund(12300, ['refund_id' => ($this->afinaRefund)()]), $package);
    $id = azohoHandCreditNote($this);
    $this->fake->advance(120);
    $poll();
    // As when the credit note changed while open: the task lets it go, the document and the correction stay.
    DB::table(AccountantRefunds::TABLE)->update(['status' => AccountantRefunds::WAITING, 'creditnote_id' => null]);
    DB::table('azoho_credit_notes')->update(['task_id' => null]);
    ($this->void)($id, $deleted);
    DB::table('azoho_credit_notes')->update(['state' => 'due']);
    $this->fake->advance(120);
    $poll();
    $document = (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $this->connection->id(), $this->connection->environment(), $id);

    expect($document->status())->toBe(DocumentStatus::CANCELLED)
        ->and(array_map(fn ($c) => [$c->status, $c->withdrawnReason], ($this->corrections)()))->toBe([[CorrectionRecord::WITHDRAWN, LedgerCorrections::VOIDED]]);
})->with([[false], [true]]);

it('withdraws the accountant\'s voided credit note the ledger could not withdraw before the one matched after it is recorded', function () {
    azohoNeedsWithdraw($this);
    $package = ['refund' => ['export' => 'accountant']];
    $poll = fn (?LedgerCorrections $ledger = null) => azohoPoller($this->services, $this->shop, $package, corrections: $ledger)->poll(azohoConnections()->get($this->connection->id()));
    ($this->refund)(azohoRefund(12300, ['refund_id' => ($this->afinaRefund)()]), $package);
    $first = azohoHandCreditNote($this);
    $this->fake->advance(120);
    $poll();
    ($this->void)($first);
    $this->fake->advance(120);
    // An aFina that cannot withdraw yet: the voided one keeps counting, the task waits again.
    $poll(new LedgerCorrections(new CorrectionLedger(), new CorrectionQueries(), withdraws: false));
    $kept = array_map(fn ($c) => $c->status, ($this->corrections)());
    $task = DB::table(AccountantRefunds::TABLE)->first();

    // aFina updated: the replacement is matched and recorded, the voided one withdrawn first.
    $second = azohoHandCreditNote($this);
    $this->fake->advance(120);
    $poll();
    $poll();
    $document = fn (string $id) => (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $this->connection->id(), $this->connection->environment(), $id)->id;

    expect($kept)->toBe([CorrectionRecord::ISSUED])
        ->and($task)->toMatchObject(['status' => AccountantRefunds::WAITING, 'creditnote_id' => null])
        ->and(DB::table(AccountantRefunds::TABLE)->first())->toMatchObject(['status' => AccountantRefunds::MATCHED, 'creditnote_id' => $second])
        ->and(array_map(fn ($c) => [$c->documentId, $c->status], ($this->corrections)()))
        ->toBe([[$document($first), CorrectionRecord::WITHDRAWN], [$document($second), CorrectionRecord::ISSUED]]);
});

it('withdraws the accountant\'s voided credit note the ledger could not withdraw when the credit notes of its invoice are next counted', function () {
    azohoNeedsWithdraw($this);
    $package = ['refund' => ['export' => 'accountant']];
    ($this->refund)(azohoRefund(12300, ['refund_id' => ($this->afinaRefund)()]), $package);
    $first = azohoHandCreditNote($this);
    $this->fake->advance(120);
    azohoPoller($this->services, $this->shop, $package)->poll(azohoConnections()->get($this->connection->id()));
    ($this->void)($first);
    $this->fake->advance(120);
    $old = new LedgerCorrections(new CorrectionLedger(), new CorrectionQueries(), withdraws: false);
    azohoPoller($this->services, $this->shop, $package, corrections: $old)->poll(azohoConnections()->get($this->connection->id()));
    $kept = array_map(fn ($c) => $c->status, ($this->corrections)());
    azohoRefunds($this->services, $this->shop, $package)['refunds']->credited($this->connection, $this->invoiceId, $this->fake->record('invoices', $this->invoiceId));

    expect($kept)->toBe([CorrectionRecord::ISSUED])
        ->and(array_map(fn ($c) => [$c->status, $c->withdrawnReason], ($this->corrections)()))->toBe([[CorrectionRecord::WITHDRAWN, LedgerCorrections::VOIDED]]);
});

it('holds the credit notes of an invoice whose accountant\'s voided credit note was opened again in Zoho', function (bool $seen) {
    azohoNeedsWithdraw($this);
    $package = ['refund' => ['export' => 'accountant']];
    $poll = fn () => azohoPoller($this->services, $this->shop, $package)->poll(azohoConnections()->get($this->connection->id()));
    ($this->refund)(azohoRefund(12300, ['refund_id' => ($this->afinaRefund)()]), $package);
    $first = azohoHandCreditNote($this);
    $this->fake->advance(120);
    $poll();
    $status = $this->fake->record('creditnotes', $first)['status'];
    ($this->void)($first);
    $this->fake->advance(120);
    $poll();
    $document = (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $this->connection->id(), $this->connection->environment(), $first);
    expect($document->status())->toBe(DocumentStatus::CANCELLED);

    $this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['creditnotes'][$first]['status'] = $status;
    $this->fake->advance(120);
    // Seen again by discovery, which matches it to its refund again, or not yet read.
    $seen && $poll();
    $refunds = azohoRefunds($this->services, $this->shop, $package)['refunds'];
    $credited = fn () => $refunds->credited($this->connection, $this->invoiceId, $this->fake->record('invoices', $this->invoiceId));
    $held = ($this->refund)(azohoRefund(10000, ['fact_id' => 'second', 'lines' => [['line_key' => 'l1', 'amount_minor' => 10000, 'quantity' => '1']]]));

    expect($credited)->toThrow(PolicyException::class, 'opened again')
        ->and($held->kind)->toBe(DeliveryOutcome::PARKED)
        ->and($held->code)->toBe('AZOHO_POLICY_CREDITS_UNCLEAR')
        // Only the accountant's.
        ->and(($this->creditNotesSent)())->toBe(1);
})->with(['read again' => true, 'not read yet' => false]);

it('does not hold another invoice of the customer by the accountant\'s credit note opened again in Zoho', function () {
    azohoNeedsWithdraw($this);
    $package = ['refund' => ['export' => 'accountant']];
    $poll = fn () => azohoPoller($this->services, $this->shop, $package)->poll(azohoConnections()->get($this->connection->id()));
    ($this->refund)(azohoRefund(12300, ['refund_id' => ($this->afinaRefund)()]), $package);
    $first = azohoHandCreditNote($this);
    $this->fake->advance(120);
    $poll();
    $status = $this->fake->record('creditnotes', $first)['status'];
    ($this->void)($first);
    $this->fake->advance(120);
    $poll();
    $this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['creditnotes'][$first]['status'] = $status;
    // A refund of the same customer from an invoice aFina does not hold.
    $task = (array) DB::table(AccountantRefunds::TABLE)->first();
    unset($task['id']);
    DB::table(AccountantRefunds::TABLE)->insert(['invoice_id' => '9000000777777', 'refund_key' => 'other', 'status' => AccountantRefunds::WAITING, 'creditnote_id' => null] + $task);
    // Known by its customer only: aFina's link to the invoice still tells it is one of this invoice.
    DB::table('azoho_credit_notes')->where('creditnote_id', $first)->update(['invoice_id' => null, 'applied' => null]);
    $refunds = azohoRefunds($this->services, $this->shop, $package)['refunds'];

    expect($refunds->credited($this->connection, '9000000777777', ['total' => '50.00', 'credits_applied' => '0']))->toBeFalse()
        ->and(fn () => $refunds->credited($this->connection, $this->invoiceId, $this->fake->record('invoices', $this->invoiceId)))->toThrow(PolicyException::class, 'opened again');
});

it('records a credit note approved with a difference under the name of who approved it', function () {
    $package = ['refund' => ['export' => 'accountant']];
    ($this->refund)(azohoRefund(), $package);
    azohoHandCreditNote($this, 100.0);
    $this->fake->advance(120);
    azohoPoller($this->services, $this->shop, $package)->poll(azohoConnections()->get($this->connection->id()));
    // Only what the task reserved, blocked as the accountant's, until the difference is approved.
    [$reserved] = ($this->corrections)();

    expect($reserved)->toMatchObject(['status' => CorrectionRecord::PENDING, 'blockedCode' => LedgerCorrections::ACCOUNTANT_ISSUES]);

    azohoRefunds($this->services, $this->shop, $package)['accountant']->approve((int) DB::table(AccountantRefunds::TABLE)->value('id'), 7, 'Accountant', 'Rest paid in cash.');

    expect(($this->corrections)())->toHaveCount(1)
        ->and(($this->corrections)()[0])->toMatchObject(['id' => $reserved->id, 'route' => Correction::EXTERNAL, 'actor' => 'manager:7', 'status' => CorrectionRecord::ISSUED, 'netMinor' => -12300]);
});

it('settles a credit note approved with a difference for what it refunded, leaving the rest outstanding', function () {
    $refundId = ($this->afinaRefund)();
    $package = ['refund' => ['export' => 'accountant']];
    ($this->refund)(azohoRefund(12300, ['refund_id' => $refundId]), $package);
    azohoHandCreditNote($this, 100.0);
    $this->fake->advance(120);
    azohoPoller($this->services, $this->shop, $package)->poll(azohoConnections()->get($this->connection->id()));
    azohoRefunds($this->services, $this->shop, $package)['accountant']->approve((int) DB::table(AccountantRefunds::TABLE)->value('id'), 7, 'Accountant', 'Rest paid in cash.');
    [$correction] = ($this->corrections)();

    expect($correction->settlements)->toHaveCount(1)
        ->and($correction->settlements[0])->toMatchObject(['ref' => $refundId, 'amountMinor' => 10000])
        ->and($correction->outstandingMinor())->toBe(2300);
});

it('says so when a top-up under the same aFina refund cannot be settled in the ledger of an older aFina, and leaves it outstanding', function () {
    azohoNeedsWithdraw($this);
    $refundId = ($this->afinaRefund)();
    $package = ['refund' => ['export' => 'accountant']];
    ($this->refund)(azohoRefund(12300, ['refund_id' => $refundId]), $package);
    $id = azohoHandCreditNote($this, 100.0);
    $this->fake->advance(120);
    azohoPoller($this->services, $this->shop, $package)->poll(azohoConnections()->get($this->connection->id()));
    azohoRefunds($this->services, $this->shop, $package)['accountant']->approve((int) DB::table(AccountantRefunds::TABLE)->value('id'), 7, 'Accountant', 'Rest paid in cash.');
    [$correction] = ($this->corrections)();
    $ledger = new LedgerCorrections(new CorrectionLedger(), new CorrectionQueries(), topsUp: false);

    // The accountant refunds the other 23.00 from the credit note in Zoho; aFina's refund was 123.00 from the start.
    $this->services['clients']->forConnection($this->connection)->post("/creditnotes/{$id}/refunds", ['date' => '2026-12-12', 'refund_mode' => 'creditcard',
        'from_account_id' => '9000000000902', 'amount' => 23.0]);
    $this->fake->advance(120);
    azohoPoller($this->services, $this->shop, $package, corrections: $ledger)->poll(azohoConnections()->get($this->connection->id()));
    $refused = array_values(array_filter($this->services['logger']->records, fn ($r) => ($r['context']['reason'] ?? null) === LedgerCorrections::TOP_UP_UNSUPPORTED));

    expect(DB::table(AccountantRefunds::TABLE)->value('status'))->toBe(AccountantRefunds::MATCHED)
        ->and($refused)->toHaveCount(1)
        ->and((new CorrectionQueries())->find($correction->id)->outstandingMinor())->toBe(2300)
        ->and(fn () => $ledger->settle($correction->id, $refundId, 12300, 'EUR', null))->toThrow(CorrectionException::class, $refundId)
        ->and($ledger->settle($correction->id, $refundId, 10000, 'EUR', null))->toBe($correction->settlements[0]->id);
});

it('settles the rest of a credit note the accountant refunds further by the same aFina refund, once', function () {
    azohoNeedsTopUp($this);
    $refundId = ($this->afinaRefund)();
    $package = ['refund' => ['export' => 'accountant']];
    $poll = fn () => azohoPoller($this->services, $this->shop, $package)->poll(azohoConnections()->get($this->connection->id()));
    ($this->refund)(azohoRefund(12300, ['refund_id' => $refundId]), $package);
    $id = azohoHandCreditNote($this, 100.0);
    $this->fake->advance(120);
    $poll();
    azohoRefunds($this->services, $this->shop, $package)['accountant']->approve((int) DB::table(AccountantRefunds::TABLE)->value('id'), 7, 'Accountant', 'Rest paid later.');
    $this->services['clients']->forConnection($this->connection)->post("/creditnotes/{$id}/refunds", ['date' => '2026-12-12', 'refund_mode' => 'creditcard',
        'from_account_id' => '9000000000902', 'amount' => 23.0]);
    $this->fake->advance(120);
    $poll();
    [$correction] = ($this->corrections)();
    // Compared again, as after a change of the credit note that leaves its amounts.
    azohoRefunds($this->services, $this->shop, $package)['accountant']->recordMatched($this->connection, DB::table(AccountantRefunds::TABLE)->first(),
        DB::table('azoho_credit_notes')->where('creditnote_id', $id)->first());

    expect(DB::table(AccountantRefunds::TABLE)->value('status'))->toBe(AccountantRefunds::MATCHED)
        ->and(azohoSettlements($correction))->toBe([[$refundId, 10000], [$refundId . '#after-10000', 2300]])
        ->and($correction->outstandingMinor())->toBe(0)
        ->and(($this->corrections)())->toEqual([$correction]);
});

it('settles two top-ups of a credit note apart, and each once', function () {
    azohoNeedsTopUp($this);
    [$id, $refundId, $ledger] = azohoIssuedCorrection($this);
    $settle = fn (int $minor) => $ledger->settle($id, $refundId, $minor, 'EUR', '2026-12-12');
    $settled = array_map($settle, [10000, 11000, 12300]);

    expect(azohoSettlements(($this->corrections)()[0]))->toBe([[$refundId, 10000], [$refundId . '#after-10000', 1000], [$refundId . '#after-11000', 1300]])
        ->and(array_unique($settled))->toHaveCount(3)
        // Any of the steps again, and more than the credit note has.
        ->and(array_map($settle, [10000, 11000, 12300, 20000]))->toBe(array_fill(0, 4, $settled[2]))
        ->and(($this->corrections)()[0]->settlements)->toHaveCount(3);
});

it('settles no more than the aFina refund holds', function () {
    azohoNeedsTopUp($this);
    [$id, $refundId, $ledger] = azohoIssuedCorrection($this, 11000);
    $ledger->settle($id, $refundId, 10000, 'EUR', null);

    expect(fn () => $ledger->settle($id, $refundId, 12300, 'EUR', null))->toThrow(fn (CorrectionException $e) => expect($e->reason)->toBe('refund_exhausted'))
        ->and(azohoSettlements(($this->corrections)()[0]))->toBe([[$refundId, 10000]]);

    $ledger->settle($id, $refundId, 11000, 'EUR', null);

    expect(azohoSettlements(($this->corrections)()[0]))->toBe([[$refundId, 10000], [$refundId . '#after-10000', 1000]]);
});

it('adds only what is still missing when another worker settles a top-up at the same time', function (int $other, array $rest) {
    azohoNeedsTopUp($this);
    [$id, $refundId, $ledger] = azohoIssuedCorrection($this);
    $ledger->settle($id, $refundId, 5000, 'EUR', null);
    $raced = false;
    // The other worker settles right after this one has read the settlements.
    DB::listen(function ($query) use (&$raced, $id, $refundId, $other) {
        if (!$raced && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'afina_document_correction_settlements')) {
            $raced = true;
            LedgerCorrections::make()->settle($id, $refundId, $other, 'EUR', null);
        }
    });
    $ledger->settle($id, $refundId, 7000, 'EUR', null);

    expect($raced)->toBeTrue()
        ->and(azohoSettlements(($this->corrections)()[0]))->toBe([[$refundId, 5000], ...array_map(fn (array $s) => [$refundId . $s[0], $s[1]], $rest)]);
})->with([
    'the same' => [7000, [['#after-5000', 2000]]],
    'less' => [6000, [['#after-5000', 1000], ['#after-6000', 1000]]],
    'more' => [8000, [['#after-5000', 3000]]],
]);

it('blocks a credit note aZoho reserved and did not finish once refunds go to the accountant, who then issues it', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/creditnotes');
    ($this->refund)(azohoRefund());
    // The credit note never reached Zoho after all.
    $notes = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['creditnotes'];
    $notes = [];
    $package = ['refund' => ['export' => 'accountant']];
    ($this->refund)(azohoRefund(), $package);
    [$blocked] = ($this->corrections)();

    expect($blocked)->toMatchObject(['key' => $this->key, 'status' => CorrectionRecord::PENDING, 'blockedCode' => LedgerCorrections::ACCOUNTANT_ISSUES]);

    azohoHandCreditNote($this);
    $this->fake->advance(120);
    azohoPoller($this->services, $this->shop, $package)->poll(azohoConnections()->get($this->connection->id()));
    [$issued] = ($this->corrections)();

    expect(($this->corrections)())->toHaveCount(1)
        ->and($issued)->toMatchObject(['id' => $blocked->id, 'status' => CorrectionRecord::ISSUED, 'route' => Correction::EXTERNAL, 'blockedCode' => null]);
});

it('reserves the accountant\'s credit note of a whole invoice when the task opens, blocked, and issues that same reservation with it', function () {
    $refundId = ($this->afinaRefund)();
    $package = ['refund' => ['export' => 'accountant']];
    ($this->refund)(azohoRefund(12300, ['refund_id' => $refundId]), $package);
    $task = DB::table(AccountantRefunds::TABLE)->first();
    [$reserved] = ($this->corrections)();

    expect(($this->corrections)())->toHaveCount(1)
        ->and($reserved)->toMatchObject(['key' => $this->key, 'status' => CorrectionRecord::PENDING, 'blockedCode' => LedgerCorrections::ACCOUNTANT_ISSUES, 'netMinor' => -12300])
        ->and(array_map(fn (CorrectionLine $l) => [$l->rate, $l->baseDeltaMinor, $l->vatDeltaMinor], $reserved->lines))->toBe([['23', -10000, -2300]])
        ->and($task)->toMatchObject(['ledger_state' => AccountantRefunds::LEDGER_RESERVED, 'correction_id' => $reserved->id, 'ledger_refusal' => null])
        // aFina shows it as due by the accountant, not as free room.
        ->and((new CorrectionQueries())->position($this->original)->remainingMinor)->toBe(0);

    azohoHandCreditNote($this);
    $this->fake->advance(120);
    azohoPoller($this->services, $this->shop, $package)->poll(azohoConnections()->get($this->connection->id()));

    expect(($this->corrections)())->toHaveCount(1)
        ->and(($this->corrections)()[0])->toMatchObject(['id' => $reserved->id, 'status' => CorrectionRecord::ISSUED, 'route' => Correction::EXTERNAL, 'actor' => 'accountant', 'blockedCode' => null]);
});

it('reserves a whole invoice of two rates at each, and nothing for a part of it, whose lines are the accountant\'s choice', function (int $minor, array $lines) {
    azohoTwoRates($this);
    ($this->refund)(azohoRefund($minor), ['refund' => ['export' => 'accountant']]);
    $corrections = ($this->corrections)();

    expect(array_map(fn (CorrectionLine $l) => [$l->rate, $l->baseDeltaMinor, $l->vatDeltaMinor], $corrections[0]->lines ?? []))->toBe($lines)
        ->and(DB::table(AccountantRefunds::TABLE)->value('ledger_state'))->toBe($lines === [] ? AccountantRefunds::LEDGER_NOT_RESERVED : AccountantRefunds::LEDGER_RESERVED)
        ->and($this->fake->calls('POST'))->each(fn ($call) => $call->not->toMatchObject(['path' => '/books/v3/creditnotes']));
})->with([
    'the whole invoice' => [12300, [['5', -2190, -110], ['23', -8130, -1870]]],
    'a part' => [5000, []],
]);

it('reserves a part of an invoice with a single rate, split at that rate', function () {
    ($this->refund)(azohoRefund(5000), ['refund' => ['export' => 'accountant']]);
    [$reserved] = ($this->corrections)();

    expect(array_map(fn (CorrectionLine $l) => [$l->rate, $l->baseDeltaMinor, $l->vatDeltaMinor], $reserved->lines))->toBe([['23', -4065, -935]])
        ->and($reserved->blockedCode)->toBe(LedgerCorrections::ACCOUNTANT_ISSUES);
});

it('keeps a refusal of the ledger with the task and shows it there, and the task still opens', function () {
    // A manager corrected the invoice first.
    (new CorrectionLedger())->reserve(new Correction($this->original, 'manager', 'm1', 'EUR', [new CorrectionLine('23', -5000, -1150)]));
    $outcome = ($this->refund)(azohoRefund(), ['refund' => ['export' => 'accountant']]);
    $task = DB::table(AccountantRefunds::TABLE)->first();
    $review = DB::table('azoho_reviews')->where(['code' => 'ZOHO_CREDIT_NOTE_TASK', 'status' => 'open'])->first();

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt['accountant_task'])->toBe((int) $task->id)
        ->and($task)->toMatchObject(['status' => AccountantRefunds::WAITING, 'ledger_state' => AccountantRefunds::LEDGER_REFUSED, 'ledger_refusal' => 'exceeds_correctable', 'correction_id' => null])
        ->and(json_decode($review->details, true))->toMatchArray(['ledger_refusal' => 'exceeds_correctable'])
        ->and(AccountantRefunds::details($task))->toMatchArray(['ledger_refusal' => 'exceeds_correctable'])
        ->and(array_column(($this->corrections)(), 'source'))->toBe(['manager']);
});

it('reserves nothing for a task the credit note poller matched while Zoho\'s invoice was being read', function () {
    $package = ['refund' => ['export' => 'accountant']];
    $http = azohoHttp($this->fake);
    $this->services = azohoServices($this->fake, $http);
    azohoHandCreditNote($this);
    $matched = false;
    // The poller matches the accountant's credit note while the task reads the invoice for its reservation.
    $http->globalRequestMiddleware(function ($request) use (&$matched, $package) {
        if (!$matched && $request->getMethod() === 'GET' && str_ends_with($request->getUri()->getPath(), '/invoices/' . $this->invoiceId)
            && DB::table(AccountantRefunds::TABLE)->whereNull('ledger_state')->exists()) {
            $matched = true;
            $this->fake->advance(120);
            azohoPoller($this->services, $this->shop, $package)->poll(azohoConnections()->get($this->connection->id()));
        }

        return $request;
    });
    ($this->refund)(azohoRefund(), $package);
    $task = DB::table(AccountantRefunds::TABLE)->first();

    expect($matched)->toBeTrue()
        ->and($task)->toMatchObject(['status' => AccountantRefunds::MATCHED, 'ledger_refusal' => null])
        ->and($task->ledger_state)->not->toBe(AccountantRefunds::LEDGER_REFUSED)
        ->and(DB::table('azoho_reviews')->where(['code' => 'ZOHO_CREDIT_NOTE_TASK', 'status' => 'open'])->count())->toBe(0)
        ->and(array_map(fn (CorrectionRecord $c) => $c->status, ($this->corrections)()))->toBe([CorrectionRecord::ISSUED]);
});

it('takes back the reservation of a task the poller matched while the ledger reserved it, and asks nothing', function () {
    $matched = false;
    // The poller stores the match while the ledger writes the reservation; it records the credit note after that.
    DB::listen(function ($query) use (&$matched) {
        if (!$matched && str_starts_with($query->sql, 'insert into "afina_document_corrections"')) {
            $matched = true;
            DB::table(AccountantRefunds::TABLE)->update(['status' => AccountantRefunds::MATCHED, 'creditnote_id' => '9000000099001']);
        }
    });
    ($this->refund)(azohoRefund(), ['refund' => ['export' => 'accountant']]);
    $task = DB::table(AccountantRefunds::TABLE)->first();

    expect($matched)->toBeTrue()
        ->and($task)->toMatchObject(['ledger_state' => null, 'correction_id' => null, 'ledger_refusal' => null])
        ->and(($this->corrections)())->toHaveCount(1)
        ->and(($this->corrections)()[0])->toMatchObject(['status' => CorrectionRecord::ABANDONED, 'reasonCode' => LedgerCorrections::TASK_MATCHED])
        ->and((new CorrectionQueries())->position($this->original)->remainingMinor)->toBe(12300);
});

it('keeps the reservation a concurrent delivery of the same refund stored for the task first', function () {
    $stored = false;
    // Another delivery of the refund gets the same reservation from the ledger and stores it with the task first.
    DB::listen(function ($query) use (&$stored) {
        if (!$stored && str_starts_with($query->sql, 'insert into "afina_document_corrections"')) {
            $stored = true;
            DB::table(AccountantRefunds::TABLE)->update(['ledger_state' => AccountantRefunds::LEDGER_RESERVED,
                'correction_id' => DB::table('afina_document_corrections')->orderByDesc('id')->value('uuid')]);
        }
    });
    ($this->refund)(azohoRefund(), ['refund' => ['export' => 'accountant']]);
    $task = DB::table(AccountantRefunds::TABLE)->first();
    [$reserved] = ($this->corrections)();

    expect($stored)->toBeTrue()
        ->and($task)->toMatchObject(['status' => AccountantRefunds::WAITING, 'ledger_state' => AccountantRefunds::LEDGER_RESERVED, 'correction_id' => $reserved->id])
        ->and(($this->corrections)())->toHaveCount(1)
        ->and($reserved->status)->toBe(CorrectionRecord::PENDING)
        ->and((new CorrectionQueries())->position($this->original)->remainingMinor)->toBe(0);
});

it('reserves nothing twice for the same task, and reserves once Zoho answers the invoice when the refund comes again', function () {
    $package = ['refund' => ['export' => 'accountant']];
    $this->fake->inject(Fault::serverError(), 'GET', '/books/v3/invoices/' . $this->invoiceId, 5);
    ($this->refund)(azohoRefund(), $package);

    expect(($this->corrections)())->toBe([])
        ->and(DB::table(AccountantRefunds::TABLE)->value('ledger_state'))->toBeNull();

    $this->fake->state()->faults = [];
    ($this->refund)(azohoRefund(), $package);
    ($this->refund)(azohoRefund(), $package);

    expect(($this->corrections)())->toHaveCount(1)
        ->and(DB::table(AccountantRefunds::TABLE)->count())->toBe(1)
        ->and(DB::table(AccountantRefunds::TABLE)->value('ledger_state'))->toBe(AccountantRefunds::LEDGER_RESERVED);
});

it('records a credit note of another total than the task reserved by the ledger\'s document_mismatch path once it is approved', function () {
    $package = ['refund' => ['export' => 'accountant']];
    ($this->refund)(azohoRefund(), $package);
    [$reserved] = ($this->corrections)();
    // Only the first line, 100.00 of 123.00.
    $invoice = $this->fake->record('invoices', $this->invoiceId);
    $books = $this->services['clients']->forConnection($this->connection);
    $books->post('/creditnotes', ['customer_id' => $invoice['customer_id'], 'date' => '2026-12-12', 'invoice_id' => $this->invoiceId, 'reference_number' => 'REFUND-f0c1d2e3-0000-4000-8000-000000000002',
        'is_inclusive_tax' => true, 'line_items' => [array_intersect_key($invoice['line_items'][0], array_flip(['item_id', 'name', 'quantity', 'rate', 'tax_id']))]]);
    $this->fake->advance(120);
    azohoPoller($this->services, $this->shop, $package)->poll(azohoConnections()->get($this->connection->id()));

    expect(DB::table(AccountantRefunds::TABLE)->value('status'))->toBe(AccountantRefunds::DIFFERS)
        ->and(($this->corrections)())->toHaveCount(1);

    azohoRefunds($this->services, $this->shop, $package)['accountant']->approve((int) DB::table(AccountantRefunds::TABLE)->value('id'), 7, 'Accountant', 'Shipping kept.');
    [$abandoned, $issued] = ($this->corrections)() + [null, null];

    expect($abandoned)->toMatchObject(['id' => $reserved->id, 'status' => CorrectionRecord::ABANDONED, 'reasonCode' => LedgerCorrections::TOTAL_DIFFERS])
        ->and($issued)->toMatchObject(['key' => $this->key . '/2', 'status' => CorrectionRecord::ISSUED, 'route' => Correction::EXTERNAL, 'actor' => 'manager:7', 'netMinor' => -10000]);
});

it('frees what a task reserved when it ends with no credit note, with a reason', function () {
    $package = ['refund' => ['export' => 'accountant']];
    ($this->refund)(azohoRefund(), $package);
    $tasks = azohoRefunds($this->services, $this->shop, $package)['accountant'];
    $task = DB::table(AccountantRefunds::TABLE)->first();

    expect(fn () => $tasks->release($this->connection, $task, ' '))->toThrow(\Elcreator\aZoho\Exceptions\ValidationException::class)
        ->and($tasks->release($this->connection, $task))->toBeTrue()
        ->and(($this->corrections)()[0])->toMatchObject(['status' => CorrectionRecord::ABANDONED, 'reasonCode' => LedgerCorrections::TASK_ENDED])
        ->and(DB::table(AccountantRefunds::TABLE)->value('ledger_state'))->toBe(AccountantRefunds::LEDGER_RELEASED)
        ->and($tasks->release($this->connection, $task))->toBeFalse()
        ->and((new CorrectionQueries())->position($this->original)->remainingMinor)->toBe(12300);
});

it('opens the accountant\'s task without the ledger, reserving nothing', function () {
    Schema::drop('afina_document_correction_settlements');
    Schema::drop('afina_document_correction_lines');
    Schema::drop('afina_document_corrections');
    $outcome = ($this->refund)(azohoRefund(), ['refund' => ['export' => 'accountant']]);

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(DB::table(AccountantRefunds::TABLE)->first())->toMatchObject(['status' => AccountantRefunds::WAITING, 'ledger_state' => null]);
});

it('takes the credit note of a task from Zoho\'s invoice only when the invoice adds up', function () {
    $line = fn (string $taxId, float $percent, float $total) => ['tax_id' => $taxId, 'tax_percentage' => $percent, 'item_total' => $total];
    $invoice = ['currency_code' => 'EUR', 'is_inclusive_tax' => false, 'total' => 123.0, 'line_items' => [$line('t23', 23.0, 100.0)], 'taxes' => [['tax_id' => 't23', 'tax_amount' => 23.0]]];

    expect(LedgerCorrections::fromInvoice($invoice, 12300, 'EUR'))->toBe(['23' => [-10000, -2300]])
        ->and(LedgerCorrections::fromInvoice($invoice, 12301, 'EUR'))->toBeNull()
        ->and(LedgerCorrections::fromInvoice($invoice, 12300, 'CZK'))->toBeNull()
        // A shipping charge outside the lines.
        ->and(LedgerCorrections::fromInvoice(['total' => 128.0] + $invoice, 12800, 'EUR'))->toBeNull()
        // A tax the lines do not tell the rate of.
        ->and(LedgerCorrections::fromInvoice(['taxes' => [['tax_id' => 'other', 'tax_amount' => 23.0]]] + $invoice, 12300, 'EUR'))->toBeNull()
        // An untaxed line beside a taxed one is a second rate.
        ->and(LedgerCorrections::fromInvoice(['total' => 133.0, 'line_items' => [$line('t23', 23.0, 100.0), ['item_total' => 10.0]]] + $invoice, 13300, 'EUR'))
        ->toBe(['0' => [-1000, 0], '23' => [-10000, -2300]])
        ->and(LedgerCorrections::fromInvoice(['total' => 133.0, 'line_items' => [$line('t23', 23.0, 100.0), ['item_total' => 10.0]]] + $invoice, 5000, 'EUR'))->toBeNull()
        ->and(LedgerCorrections::fromInvoice(['line_items' => []] + $invoice, 12300, 'EUR'))->toBeNull()
        // A discount line below zero at a rate of its own.
        ->and(LedgerCorrections::fromInvoice(['total' => 113.0, 'line_items' => [$line('t23', 23.0, 100.0), ['item_total' => -10.0]]] + $invoice, 11300, 'EUR'))->toBeNull();
});

it('opens the accountant\'s task and reserves nothing when the invoice has amounts the ledger cannot take', function () {
    $invoice = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'][$this->invoiceId];
    $invoice['line_items'][0]['item_total'] = 1.0E+20;
    $invoice['total'] = 1.0E+20;
    $outcome = ($this->refund)(azohoRefund(), ['refund' => ['export' => 'accountant']]);

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(($this->corrections)())->toBe([])
        ->and(DB::table(AccountantRefunds::TABLE)->first())->toMatchObject(['status' => AccountantRefunds::WAITING, 'ledger_state' => AccountantRefunds::LEDGER_NOT_RESERVED]);
});

it('takes nothing from Zoho\'s invoice whose taxed lines miss their tax', function () {
    $line = fn (string $taxId, float $percent, float $total) => ['tax_id' => $taxId, 'tax_percentage' => $percent, 'item_total' => $total];
    // Tax-inclusive lines add up to the total without a tax breakdown, which would reserve all of it as tax base.
    $inclusive = ['currency_code' => 'EUR', 'is_inclusive_tax' => true, 'total' => 123.0, 'line_items' => [$line('t23', 23.0, 123.0)], 'taxes' => [['tax_id' => 't23', 'tax_amount' => 23.0]]];
    $twoTaxes = ['total' => 246.0, 'line_items' => [$line('t23', 23.0, 123.0), $line('u23', 23.0, 123.0)]] + $inclusive;

    expect(LedgerCorrections::fromInvoice($inclusive, 12300, 'EUR'))->toBe(['23' => [-10000, -2300]])
        ->and(LedgerCorrections::fromInvoice(array_diff_key($inclusive, ['taxes' => 0]), 12300, 'EUR'))->toBeNull()
        ->and(LedgerCorrections::fromInvoice(['taxes' => []] + $inclusive, 12300, 'EUR'))->toBeNull()
        ->and(LedgerCorrections::fromInvoice(['taxes' => [['tax_id' => 't23', 'tax_amount' => 0.0]]] + $inclusive, 12300, 'EUR'))->toBeNull()
        // Two taxes of the same rate, only one of them told.
        ->and(LedgerCorrections::fromInvoice($twoTaxes, 24600, 'EUR'))->toBeNull()
        ->and(LedgerCorrections::fromInvoice(['taxes' => [['tax_id' => 't23', 'tax_amount' => 23.0], ['tax_id' => 'u23', 'tax_amount' => 23.0]]] + $twoTaxes, 24600, 'EUR'))
        ->toBe(['23' => [-20000, -4600]])
        // A 0 % tax needs no tax told.
        ->and(LedgerCorrections::fromInvoice(['total' => 100.0, 'line_items' => [$line('t0', 0.0, 100.0)], 'taxes' => []] + $inclusive, 10000, 'EUR'))->toBe(['0' => [-10000, 0]]);
});

it('works without the ledger: an older aFina, or one whose migrations have not made its tables', function () {
    $refunds = azohoRefunds($this->services, $this->shop, ['refund' => ['export' => 'auto']])['refunds'];
    Schema::drop('afina_document_correction_settlements');
    Schema::drop('afina_document_correction_lines');
    Schema::drop('afina_document_corrections');
    $outcome = ($this->refund)(azohoRefund());

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt)->not->toHaveKey('correction_id')
        ->and((new LedgerCorrections(new CorrectionLedger(), new CorrectionQueries()))->installed())->toBeFalse()
        ->and($refunds->ledger())->toBeNull();
});

it('lets the payments consumer see the aFina refund of a refund event', function () {
    expect(Consumers::PAYMENTS_ALLOW)->toContain('/refund_id');
});

it('estimates the tax base and VAT per rate of a credit note, rounding put on the largest rate', function () {
    $invoice = ['is_inclusive_tax' => true, 'line_items' => [['tax_id' => 't23', 'tax_percentage' => 23.0], ['tax_id' => 't5', 'tax_percentage' => 5.0]]];
    $lines = [['rate' => 100.0, 'quantity' => 1.0, 'tax_id' => 't23'], ['rate' => 10.5, 'quantity' => 2.0, 'tax_id' => 't5'], ['rate' => 2.0, 'quantity' => 1.0]];

    expect(LedgerCorrections::estimate($this->connection, $lines, $invoice, '123.00', 'EUR'))->toBe([0 => [-200, 0], 5 => [-2000, -100], 23 => [-8130, -1870]])
        // Net prices are taxed at the rate.
        ->and(LedgerCorrections::estimate($this->connection, [['rate' => 100.0, 'quantity' => 1.0, 'tax_id' => 't23']], ['is_inclusive_tax' => false] + $invoice, '123.00', 'EUR'))
        ->toBe(['23' => [-10000, -2300]])
        // A cent of rounding goes to the largest rate.
        ->and(LedgerCorrections::estimate($this->connection, $lines, $invoice, '123.01', 'EUR'))->toBe([0 => [-200, 0], 5 => [-2000, -100], 23 => [-8131, -1870]])
        ->and(LedgerCorrections::estimate($this->connection, $lines, $invoice, '130.00', 'EUR'))->toBeNull()
        ->and(LedgerCorrections::estimate($this->connection, [['rate' => 10.0, 'quantity' => 1.0, 'tax_id' => 'unknown']], $invoice, '10.00', 'EUR'))->toBeNull()
        ->and(LedgerCorrections::estimate($this->connection, [['rate' => 10.0, 'quantity' => 1.0, 'tax_id' => 't23', 'discount' => '10%']], $invoice, '9.00', 'EUR'))->toBeNull()
        ->and(LedgerCorrections::estimate($this->connection, [], $invoice, '0', 'EUR'))->toBeNull();
});

it('keys a correction by the connection and the refund, within the ledger\'s 191 characters', function () {
    expect(LedgerCorrections::key('c1', 'f1'))->toBe('refund/c1/f1')
        ->and(strlen(LedgerCorrections::key(str_repeat('c', 64), str_repeat('f', 191))))->toBeLessThanOrEqual(191);
});

/** A credit note the accountant makes in Zoho from the invoice, with the refund's reference, refunded unless $refund is null. */
function azohoHandCreditNote(object $t, ?float $refund = 123.0): string
{
    $books = $t->services['clients']->forConnection($t->connection);
    $invoice = $t->fake->record('invoices', $t->invoiceId);
    $lines = array_map(fn (array $line) => array_intersect_key($line, array_flip(['item_id', 'name', 'quantity', 'rate', 'tax_id'])), $invoice['line_items']);
    $id = (string) $books->post('/creditnotes', ['customer_id' => $invoice['customer_id'], 'date' => '2026-12-12', 'invoice_id' => $t->invoiceId,
        'reference_number' => 'REFUND-f0c1d2e3-0000-4000-8000-000000000002', 'is_inclusive_tax' => $invoice['is_inclusive_tax'] ?? true, 'line_items' => $lines])->json('creditnote.creditnote_id');

    if ($refund !== null) {
        $books->post("/creditnotes/{$id}/refunds", ['date' => '2026-12-12', 'refund_mode' => 'creditcard', 'from_account_id' => '9000000000902', 'amount' => $refund]);
    }

    $t->fake->advance(60);

    return $id;
}

/** Skips a test of what an aFina without withdraw() (ACC-12w) and the applied settlement (ACC-12s) cannot do. */
function azohoNeedsWithdraw(object $t): void
{
    if (!method_exists(CorrectionLedger::class, 'withdraw') || !defined(Settlement::class . '::APPLIED')) {
        $t->markTestSkipped('This aFina cannot withdraw a correction or settle an applied credit (ACC-12w, ACC-12s).');
    }
}

/** More of a refund under a ref of its own came with aFina 0.1.85 (ACC-12y). */
function azohoNeedsTopUp(object $t): void
{
    if (!method_exists(Settlement::class, 'refundId')) {
        $t->markTestSkipped('This aFina takes no top-up under the same refund (before ACC-12y).');
    }
}

/**
 * An issued correction of 123.00 with no settlement, and an aFina refund of `$minor` to settle it by.
 *
 * @return array{0: string, 1: string, 2: LedgerCorrections}
 */
function azohoIssuedCorrection(object $t, int $minor = 12300): array
{
    ($t->refund)(azohoRefund());

    return [($t->corrections)()[0]->id, ($t->afinaRefund)($minor), LedgerCorrections::make()];
}

/** @return list<array{0: string, 1: int}> ref and amount of each settlement */
function azohoSettlements(CorrectionRecord $correction): array
{
    return array_map(fn ($s) => [$s->ref, $s->amountMinor], $correction->settlements);
}

/** Whether a withdrawn correction stops holding its refund (ACC-12y), told by the refund refs that came with it. */
function azohoFreesWithdrawnRefund(): bool
{
    return method_exists(Settlement::class, 'refundId');
}

/** Whether the review of a withdrawn correction closes once standing ones use the whole refund (aFina 0.1.87), told by a method that came with it. */
function azohoSeesRefundTakenOver(): bool
{
    return method_exists(CorrectionLedger::class, 'identifySettlement');
}

/** The invoice in Zoho with its shipping line at 5%: 100.00 at 23% and 23.00 at 5%, prices with tax. */
function azohoTwoRates(object $t): void
{
    $invoice = &$t->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'][$t->invoiceId];
    $invoice['line_items'][1] = array_replace($invoice['line_items'][1], ['tax_id' => '9000000000113', 'tax_name' => 'VAT 5%', 'tax_percentage' => 5]);
    $invoice['taxes'] = [['tax_id' => '9000000000111', 'tax_name' => 'VAT 23%', 'tax_amount' => 18.7], ['tax_id' => '9000000000113', 'tax_name' => 'VAT 5%', 'tax_amount' => 1.1]];
}
