<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Checkpoints\CheckpointScope;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\Corrections\Correction;
use Elcreator\aFina\Documents\Corrections\CorrectionDuty;
use Elcreator\aFina\Documents\Corrections\CorrectionLine;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\CorrectionLedger;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Documents\Corrections\Settlement;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentRegistry;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Console\CorrectionsBackfillCommand;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Invoices\InvoiceDocuments;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Refunds\AccountantRefunds;
use Elcreator\aZoho\Refunds\CorrectionBackfill;
use Elcreator\aZoho\Refunds\CreditNoteDiscovery;
use Elcreator\aZoho\Refunds\LedgerCorrections;
use Elcreator\aZoho\Refunds\RefundExporter;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Elcreator\aZoho\Testing\Fault;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $this->services = azohoServices($this->fake, azohoHttp($this->fake));
    $this->connection = azohoConnected($this->services, $this->fake);
    azohoInvoiceMappings($this->connection);
    azohoMapping(MappingDomains::PAYMENT_MODE, 'stripe', 'creditcard', $this->connection->id());
    azohoMapping(MappingDomains::DEPOSIT_ACCOUNT, 'stripe', '9000000000902', $this->connection->id());
    $this->shop = azohoShop([azohoSimpleOrder()]);
    $this->refund = fn ($event, array $package = ['refund' => ['export' => 'auto']]) => azohoDelivery($this->services, $this->shop, $package)->refund($this->connection->id(), $event);
    azohoDelivery($this->services, $this->shop, ['refund' => ['export' => 'auto']])->payment($this->connection->id(), azohoCapture());
    $this->invoiceId = (string) DB::table('azoho_documents')->where('doc_type', 'invoice')->value('zoho_id');
    $this->original = (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $this->connection->id(), $this->connection->environment(), $this->invoiceId)->id;
    $this->position = fn () => (new CorrectionQueries())->position($this->original);
    $this->key = LedgerCorrections::key($this->connection->id(), 'f0c1d2e3-0000-4000-8000-000000000002');
    $this->accountant = ['refund' => ['export' => 'accountant']];
    $this->poll = fn () => azohoPoller($this->services, $this->shop, $this->accountant)->poll(azohoConnections()->get($this->connection->id()));
    $this->backfill = fn () => new CorrectionBackfill(azohoRefunds($this->services, $this->shop, $this->accountant)['accountant'], $this->services['clients'],
        new ExternalReferenceRepository(), new CheckpointRepository(), new DocumentRegistry(new OutboxPublisher(new SubscriptionRegistry(), 'eu')), LedgerCorrections::make());
    $this->run = fn (bool $apply = true, ?Closure $goOn = null) => ($this->backfill)()->run(azohoConnections()->get($this->connection->id()), $apply, $goOn);
    $this->reads = fn (): int => count(array_filter($this->fake->calls('GET'), fn ($call) => preg_match('~^/books/v3/creditnotes/\d+$~', $call->path) === 1));
    $this->rows = fn (): array => array_map(fn (string $table) => DB::table($table)->count(),
        ['afina_document_corrections', 'afina_document_correction_lines', 'afina_documents', 'afina_document_links', 'afina_checkpoints', 'azoho_documents', 'azoho_credit_notes']);
    // aZoho's credit note of 100.00 for the first line, and one the accountant made in Zoho for the shipping line (23.00), for no task.
    $this->seed = function (): array {
        $own = ($this->refund)(azohoRefund(10000, ['lines' => [['line_key' => 'l1', 'amount_minor' => 10000, 'quantity' => '1']]]))->receipt['creditnote_id'];
        $hand = azohoBackfillHandNote($this, 1);
        ($this->poll)();
        azohoBackfillForget();

        return [$own, $hand];
    };
});

it('lists in a dry run the credit notes of an exported invoice the ledger does not hold, and writes nothing', function () {
    [$own, $hand] = ($this->seed)();
    $before = ($this->rows)();
    $result = ($this->run)(false);

    expect(($this->position)()->duties(CorrectionDuty::RECORD))->toHaveCount(1)
        ->and($result['ledger'])->toBeTrue()
        ->and($result['stopped'])->toBeNull()
        ->and(array_column($result['notes'], 'made_by', 'creditnote_id'))->toBe([$own => CorrectionBackfill::MADE_BY_AZOHO, $hand => CorrectionBackfill::MADE_BY_HAND])
        ->and(array_column($result['notes'], 'key', 'creditnote_id'))->toBe([$own => $this->key, $hand => LedgerCorrections::creditNoteKey($this->connection->id(), $hand)])
        ->and(array_unique(array_column($result['notes'], 'outcome')))->toBe(['listed'])
        ->and(($this->rows)())->toBe($before);
});

it('records them by the external route with their document, issue day, evidence and actor, and nothing twice', function () {
    [$own, $hand] = ($this->seed)();
    $result = ($this->run)();
    $position = ($this->position)();
    $document = fn (string $id) => (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $this->connection->id(), $this->connection->environment(), $id);
    $byKey = array_column(array_map(fn (CorrectionRecord $r) => ['key' => $r->key, 'r' => $r], $position->corrections), 'r', 'key');
    $handKey = LedgerCorrections::creditNoteKey($this->connection->id(), $hand);
    $number = fn (string $id) => $this->fake->record('creditnotes', $id)['creditnote_number'];
    $perRate = fn (CorrectionRecord $r) => array_map(fn (CorrectionLine $l) => [$l->rate, $l->baseDeltaMinor, $l->vatDeltaMinor], $r->lines);

    expect(array_column($result['notes'], 'outcome'))->toBe(['recorded', 'recorded'])
        ->and($position->duties(CorrectionDuty::RECORD))->toBe([])
        ->and($position->documents)->toBe([])
        // What settled them is not told: the aFina refund of an older credit note is not known to aZoho.
        ->and(array_map(fn (CorrectionDuty $d) => $d->amountMinor, $position->duties(CorrectionDuty::SETTLE)))->toBe([10000, 2300])
        ->and($byKey[$this->key])->toMatchObject(['status' => CorrectionRecord::ISSUED, 'route' => Correction::EXTERNAL, 'documentId' => $document($own)->id,
            'issuedOn' => '2026-12-12', 'actor' => LedgerCorrections::ACTOR, 'reasonCode' => 'refund', 'netMinor' => -10000,
            'evidence' => "Zoho credit note {$number($own)} (id {$own})"])
        ->and($byKey[$handKey])->toMatchObject(['status' => CorrectionRecord::ISSUED, 'route' => Correction::EXTERNAL, 'documentId' => $document($hand)->id,
            'issuedOn' => '2026-12-12', 'actor' => 'accountant', 'reasonCode' => CorrectionBackfill::REASON, 'netMinor' => -2300,
            'evidence' => "Zoho credit note {$number($hand)} (id {$hand})"])
        // Per rate, so the checks of the invoice per rate see them.
        ->and($perRate($byKey[$handKey]))->toBe([['23', -1870, -430]])
        ->and($document($hand)->links)->not->toBe([]);

    $before = ($this->rows)();
    $reads = ($this->reads)();
    $again = ($this->run)();

    expect($again['notes'])->toBe([])
        ->and(($this->rows)())->toBe($before)
        // What the ledger holds is not read from Zoho again.
        ->and(($this->reads)())->toBe($reads)
        ->and(($this->position)()->corrections)->toHaveCount(2);
});

it('skips aZoho\'s credit note since applied to several invoices, as what it took from the original is not known', function () {
    [$own] = ($this->seed)();
    $this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['creditnotes'][$own]['invoices_credited'] = [
        ['invoice_id' => $this->invoiceId, 'amount_applied' => 60.0], ['invoice_id' => '9000000000999', 'amount_applied' => 40.0]];
    $listed = ($this->run)(false);
    $result = ($this->run)();

    expect(array_column($listed['notes'], 'creditnote_id'))->not->toContain($own)
        ->and(array_column($result['notes'], 'creditnote_id'))->not->toContain($own)
        ->and($result['skipped']['several_invoices'])->toBe(1)
        ->and(array_map(fn (CorrectionRecord $r) => $r->key, ($this->position)()->corrections))->not->toContain($this->key);
});

it('records aZoho\'s credit note under its refund\'s key, so the refund delivered again finds it', function () {
    [$own] = ($this->seed)();
    ($this->run)();
    $document = (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $this->connection->id(), $this->connection->environment(), $own)->id;
    $backfilled = array_values(array_filter(($this->position)()->corrections, fn (CorrectionRecord $r) => $r->key === $this->key))[0]->id;
    // What the delivery of the refund records once its credit note is made.
    $again = LedgerCorrections::make()->record($this->original, $this->key, 'EUR', $document, '2026-12-12', 'refund');
    $outcome = ($this->refund)(azohoRefund(10000, ['lines' => [['line_key' => 'l1', 'amount_minor' => 10000, 'quantity' => '1']]]));

    expect($again)->toBe(['id' => $backfilled, 'status' => CorrectionRecord::ISSUED])
        ->and($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(array_map(fn (CorrectionRecord $r) => $r->key, ($this->position)()->corrections))->toContain($this->key)
        ->and(array_filter(($this->position)()->corrections, fn (CorrectionRecord $r) => str_starts_with($r->key, $this->key . '/')))->toBe([]);
});

it('records the accountant\'s credit note of a task matched before, as the match does: under the task\'s key, settled by its refund', function () {
    $refundId = azohoBackfillAfinaRefund($this->connection);
    ($this->refund)(azohoRefund(12300, ['refund_id' => $refundId]), $this->accountant);
    $id = azohoBackfillHandNote($this, null, 'REFUND-f0c1d2e3-0000-4000-8000-000000000002');
    ($this->poll)();
    azohoBackfillForget();
    $listed = ($this->run)(false);
    $result = ($this->run)();
    [$correction] = ($this->position)()->corrections;

    expect(DB::table(AccountantRefunds::TABLE)->value('status'))->toBe(AccountantRefunds::MATCHED)
        ->and((object) $listed['notes'][0])->toMatchObject(['creditnote_id' => $id, 'made_by' => CorrectionBackfill::MADE_FOR_TASK, 'key' => $this->key])
        ->and($result['notes'][0]['outcome'])->toBe('recorded')
        ->and($correction)->toMatchObject(['key' => $this->key, 'status' => CorrectionRecord::ISSUED, 'route' => Correction::EXTERNAL, 'actor' => 'accountant', 'netMinor' => -12300])
        ->and($correction->settlements[0])->toMatchObject(['kind' => Settlement::REFUND, 'ref' => $refundId]);
});

it('reports a task\'s credit note whose settlement the ledger refused, and settles it on a later run', function () {
    // The task names an aFina refund the kernel does not hold yet: the ledger refuses to settle by it.
    $refundId = 'b1c2d3e4-0000-4000-8000-000000000009';
    ($this->refund)(azohoRefund(12300, ['refund_id' => $refundId]), $this->accountant);
    $id = azohoBackfillHandNote($this, null, 'REFUND-f0c1d2e3-0000-4000-8000-000000000002');
    ($this->poll)();
    azohoBackfillForget();
    [, $output] = azohoBackfillCommand($this, ['connection' => $this->connection->id(), '--apply' => true]);
    [$correction] = ($this->position)()->corrections;

    expect($output)->toContain("recorded under {$this->key}, but the ledger refused its settlement (refund_unknown)")
        ->and($output)->toContain('0 recorded, 0 refused by the ledger, 1 recorded with their settlement refused.')
        ->and($correction)->toMatchObject(['key' => $this->key, 'status' => CorrectionRecord::ISSUED, 'settlements' => []]);

    azohoBackfillAfinaRefund($this->connection);
    $result = ($this->run)();
    [$correction] = ($this->position)()->corrections;

    expect((object) $result['notes'][0])->toMatchObject(['creditnote_id' => $id, 'outcome' => 'recorded'])
        ->and($correction->settlements[0])->toMatchObject(['kind' => Settlement::REFUND, 'ref' => $refundId, 'amountMinor' => 12300])
        ->and(($this->position)()->corrections)->toHaveCount(1)
        ->and(($this->run)()['notes'])->toBe([]);
});

it('does not retry a task\'s credit note held under its own key, which the task\'s key cannot take', function () {
    $refundId = azohoBackfillAfinaRefund($this->connection);
    ($this->refund)(azohoRefund(12300, ['refund_id' => $refundId]), $this->accountant);
    $id = azohoBackfillHandNote($this, null, 'REFUND-f0c1d2e3-0000-4000-8000-000000000002');
    ($this->poll)();
    azohoBackfillForget();
    // Recorded for no task before the task matched it: unsettled, and under the credit note's own key.
    $document = (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $this->connection->id(), $this->connection->environment(), $id)->id;
    LedgerCorrections::make()->backfill($this->original, LedgerCorrections::creditNoteKey($this->connection->id(), $id), 'EUR', $document, '2026-12-12',
        CorrectionBackfill::REASON, null, LedgerCorrections::evidence(null, $id), 'accountant');
    $reads = ($this->reads)();

    expect(($this->run)()['notes'])->toBe([])
        ->and(($this->reads)())->toBe($reads);
});

it('leaves a task\'s credit note changed in Zoho since its comparison to the status check, which records it as Zoho has it now', function () {
    $refundId = azohoBackfillAfinaRefund($this->connection);
    ($this->refund)(azohoRefund(12300, ['refund_id' => $refundId]), $this->accountant);
    $id = azohoBackfillHandNote($this, null, 'REFUND-f0c1d2e3-0000-4000-8000-000000000002');
    ($this->poll)();
    azohoBackfillForget();
    $this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['creditnotes'][$id]['date'] = '2026-12-14';
    $listed = ($this->run)(false);
    $state = DB::table('azoho_credit_notes')->where('creditnote_id', $id)->value('state');
    $result = ($this->run)();

    expect($listed['notes'])->toBe([])
        ->and($state)->toBe(CreditNoteDiscovery::READ)
        ->and($result['notes'])->toBe([])
        ->and($result['skipped']['unread'])->toBe(1)
        ->and(($this->position)()->corrections)->toBe([])
        ->and(DB::table('azoho_credit_notes')->where('creditnote_id', $id)->value('state'))->toBe(CreditNoteDiscovery::DUE);

    ($this->poll)();
    [$correction] = ($this->position)()->corrections;

    expect($correction)->toMatchObject(['key' => $this->key, 'issuedOn' => '2026-12-14'])
        ->and(($this->run)()['notes'])->toBe([]);
});

it('leaves a task\'s credit note whose tax by rate changed in Zoho at the same total to the status check', function () {
    $refundId = azohoBackfillAfinaRefund($this->connection);
    ($this->refund)(azohoRefund(12300, ['refund_id' => $refundId]), $this->accountant);
    $id = azohoBackfillHandNote($this, null, 'REFUND-f0c1d2e3-0000-4000-8000-000000000002');
    ($this->poll)();
    azohoBackfillForget();
    $note = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['creditnotes'][$id];
    $note['line_items'] = array_map(fn (array $line) => ['tax_percentage' => 20.0] + $line, $note['line_items']);
    $result = ($this->run)();

    expect($result['notes'])->toBe([])
        ->and($result['skipped']['unread'])->toBe(1)
        ->and(($this->position)()->corrections)->toBe([])
        ->and(DB::table('azoho_credit_notes')->where('creditnote_id', $id)->value('state'))->toBe(CreditNoteDiscovery::DUE);
});

it('hands a credit note the status check read before it stored the tax by rate back to it once, and records it after the next poll', function () {
    [, $hand] = ($this->seed)();
    DB::table('azoho_credit_notes')->update(['taxes' => null]);
    $listed = ($this->run)(false);
    $applied = ($this->run)();
    ($this->poll)();
    $again = ($this->run)();

    expect(array_column($listed['notes'], 'creditnote_id'))->not->toContain($hand)
        ->and($applied['skipped']['unread'])->toBe(1)
        ->and(DB::table('azoho_credit_notes')->whereNull('taxes')->count())->toBe(0)
        ->and(array_column($again['notes'], 'creditnote_id'))->toContain($hand)
        ->and(array_map(fn ($c) => $c->key, ($this->position)()->corrections))->toContain(LedgerCorrections::creditNoteKey($this->connection->id(), $hand));
});

it('leaves a credit note for no task changed in Zoho since the status check read it to the status check, and records it as Zoho has it then', function () {
    [, $hand] = ($this->seed)();
    // Applied in Zoho to a second invoice as well since: what it took from each is not known.
    $this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['creditnotes'][$hand]['invoices_credited'] = [
        ['invoice_id' => $this->invoiceId, 'amount_applied' => 10.0], ['invoice_id' => '9000000000999', 'amount_applied' => 13.0]];
    $listed = ($this->run)(false);
    $state = DB::table('azoho_credit_notes')->where('creditnote_id', $hand)->value('state');
    $result = ($this->run)();

    expect(array_column($listed['notes'], 'creditnote_id'))->not->toContain($hand)
        ->and($state)->toBe(CreditNoteDiscovery::READ)
        ->and(array_column($result['notes'], 'creditnote_id'))->not->toContain($hand)
        ->and($result['skipped']['unread'])->toBe(1)
        ->and(DB::table('azoho_credit_notes')->where('creditnote_id', $hand)->value('state'))->toBe(CreditNoteDiscovery::DUE)
        ->and(array_map(fn ($c) => $c->key, ($this->position)()->corrections))->not->toContain(LedgerCorrections::creditNoteKey($this->connection->id(), $hand));

    ($this->poll)();
    $again = ($this->run)();

    expect(array_column($again['notes'], 'creditnote_id'))->not->toContain($hand)
        ->and($again['skipped']['several_invoices'])->toBe(1)
        ->and(array_map(fn ($c) => $c->key, ($this->position)()->corrections))->not->toContain(LedgerCorrections::creditNoteKey($this->connection->id(), $hand));
});

it('skips void, deleted and draft credit notes, those of an open task and those the status check has not read, and counts them', function () {
    [$own, $hand] = ($this->seed)();
    $notes = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['creditnotes'];
    $notes[$hand]['status'] = 'void';
    // Known as deleted, so not read.
    DB::table('azoho_documents')->where('zoho_id', $own)->update(['status' => InvoiceDocuments::DELETED]);
    $draft = azohoBackfillHandNote($this, 0);
    $unread = azohoBackfillHandNote($this, 0);
    ($this->poll)();
    $notes[$draft]['status'] = 'draft';
    DB::table('azoho_credit_notes')->where('creditnote_id', $unread)->update(['state' => CreditNoteDiscovery::DUE]);
    $result = ($this->run)();

    expect($result['notes'])->toBe([])
        ->and(array_filter($result['skipped']))->toBe(['void' => 1, 'deleted' => 1, 'draft' => 1, 'unread' => 1])
        ->and(($this->position)()->corrections)->toBe([]);
});

it('skips the credit note of a task still open, which waits for its comparison to be approved', function () {
    ($this->refund)(azohoRefund(12300), $this->accountant);
    // Only the shipping line: it does not fit the refund of the whole invoice.
    azohoBackfillHandNote($this, 1, 'REFUND-f0c1d2e3-0000-4000-8000-000000000002');
    ($this->poll)();
    $result = ($this->run)();

    // One left unlinked, as when it fits two tasks, may still be the open task's.
    DB::table('azoho_credit_notes')->update(['task_id' => null]);
    $unlinked = ($this->run)();

    expect(DB::table(AccountantRefunds::TABLE)->value('status'))->toBe(AccountantRefunds::DIFFERS)
        ->and($result['notes'])->toBe([])
        ->and($result['skipped']['task_open'])->toBe(1)
        ->and($unlinked['notes'])->toBe([])
        ->and($unlinked['skipped']['task_open'])->toBe(1);
});

it('records the credit note that differed from a task dismissed since as one made for no task', function () {
    ($this->refund)(azohoRefund(), $this->accountant);
    $hand = azohoBackfillHandNote($this, 1, 'REFUND-f0c1d2e3-0000-4000-8000-000000000002');
    ($this->poll)();
    $tasks = azohoRefunds($this->services, $this->shop, $this->accountant)['accountant'];
    $tasks->dismiss((int) DB::table(AccountantRefunds::TABLE)->value('id'), 'manager:9', 'Accountant', 'Only the shipping is credited');

    expect(($this->run)()['skipped']['unread'])->toBe(1);

    ($this->poll)();
    $result = ($this->run)();

    expect(array_column($result['notes'], 'outcome', 'creditnote_id'))->toBe([$hand => 'recorded'])
        ->and($result['notes'][0]['made_by'])->toBe(CorrectionBackfill::MADE_BY_HAND)
        ->and(DB::table(AccountantRefunds::TABLE)->value('status'))->toBe(AccountantRefunds::DISMISSED);
});

it('counts a credit note whose answer cannot be read and goes on, and stops when Zoho does not answer', function () {
    [$own, $hand] = ($this->seed)();
    $this->fake->inject(Fault::invalidJson(200), 'GET', '/books/v3/creditnotes/' . $own);
    $result = ($this->run)();

    expect($result['skipped']['unreadable'])->toBe(1)
        ->and(array_column($result['notes'], 'outcome', 'creditnote_id'))->toBe([$hand => 'recorded']);

    $this->fake->inject(Fault::serverError(503), 'GET', '/books/v3/creditnotes/' . $own, 5);

    expect(fn () => ($this->run)())->toThrow(AZohoException::class);

    $this->fake->clearFaults();

    // The next run goes on with the one it was reading.
    expect(($this->run)()['notes'][0])->toMatchArray(['creditnote_id' => $own, 'outcome' => 'recorded']);
});

it('prints a refusal of the ledger per credit note and goes on with the next', function () {
    // aZoho's credit note of the whole invoice leaves no room for the accountant's of the shipping line.
    $own = ($this->refund)(azohoRefund())->receipt['creditnote_id'];
    $hand = azohoBackfillHandNote($this, 1);
    $other = azohoBackfillHandNote($this, 1);
    ($this->poll)();
    azohoBackfillForget();
    $result = ($this->run)();
    [$code, $output] = azohoBackfillCommand($this, ['connection' => $this->connection->id(), '--apply' => true]);

    expect(array_column($result['notes'], 'outcome', 'creditnote_id'))->toEqual([$own => 'recorded', $hand => 'refused', $other => 'refused'])
        ->and(array_column($result['notes'], 'reason', 'creditnote_id')[$hand])->toBe('exceeds_correctable')
        ->and($code)->toBe(0)
        // Run again, each is tried once more and refused again: nothing loops.
        ->and(substr_count($output, 'refused it (exceeds_correctable)'))->toBe(2)
        ->and($output)->toContain('0 recorded, 2 refused by the ledger.');
});

it('stops before the share of the day\'s budget the status check keeps, and goes on from there', function () {
    [$own, $hand] = ($this->seed)();
    $this->services['clients']->forConnection($this->connection)->get('/settings/taxes');
    DB::table('azoho_rate_windows')->where('window_kind', 'd')->update(['used' => 1350]);
    $this->fake->clearJournal();
    $stopped = ($this->run)();

    expect($stopped['stopped'])->toBe('budget')
        ->and($stopped['notes'])->toBe([])
        ->and(($this->reads)())->toBe(0);

    DB::table('azoho_rate_windows')->where('window_kind', 'd')->update(['used' => 0]);
    $calls = 0;
    // Stops before its second read of Zoho.
    $first = ($this->run)(true, function () use (&$calls): bool {
        return ++$calls < 2;
    });
    $scope = new CheckpointScope(CorrectionBackfill::CONSUMER, CorrectionBackfill::CURSOR, $this->connection->id(), InvoiceDocuments::SOURCE, $this->connection->environment());
    $saved = (new CheckpointRepository())->get($scope)->cursor;
    $this->fake->clearJournal();
    $rest = ($this->run)();

    expect($first['stopped'])->toBe('cancelled')
        ->and(array_column($first['notes'], 'outcome', 'creditnote_id'))->toBe([$own => 'recorded'])
        ->and($saved['own'])->toBeGreaterThan(0)
        ->and(array_column($rest['notes'], 'outcome', 'creditnote_id'))->toBe([$hand => 'recorded'])
        // The one recorded before is not read again.
        ->and(($this->reads)())->toBe(1)
        // A whole run starts from the first again.
        ->and((new CheckpointRepository())->get($scope)->cursor)->toBe(['own' => 0, 'found' => 0]);
});

it('tells in the command what a dry run found, what --apply recorded, and when there is nothing to record', function () {
    ($this->seed)();
    [$code, $dry] = azohoBackfillCommand($this, ['connection' => $this->connection->id()]);
    [, $applied] = azohoBackfillCommand($this, ['connection' => $this->connection->accountKey(), '--apply' => true]);
    [, $again] = azohoBackfillCommand($this, ['connection' => $this->connection->id(), '--apply' => true]);
    [$missing, $none] = azohoBackfillCommand($this, ['connection' => 'nope']);

    expect($code)->toBe(0)
        ->and($dry)->toContain('made by aZoho: to record under ' . $this->key)
        ->and($dry)->toContain('made in Zoho for no task: to record under creditnote/')
        ->and($dry)->toContain('2 to record; nothing was written. Add --apply to record them.')
        ->and($applied)->toContain('2 recorded, 0 refused by the ledger.')
        ->and($again)->toContain('nothing to record.')
        ->and($missing)->toBe(1)
        ->and($none)->toContain('no matching connection');
});

it('records nothing with an aFina without the ledger, or before its migrations ran', function () {
    Schema::drop('afina_document_correction_settlements');
    Schema::drop('afina_document_correction_lines');
    Schema::drop('afina_document_corrections');
    [$code, $output] = azohoBackfillCommand($this, ['connection' => $this->connection->id(), '--apply' => true]);

    expect(($this->run)()['ledger'])->toBeFalse()
        ->and($code)->toBe(0)
        ->and($output)->toContain('no correction ledger');
});

it('keys a credit note for no task by the connection and the credit note, within the ledger\'s 191 characters', function () {
    expect(LedgerCorrections::creditNoteKey('c1', '900'))->toBe('creditnote/c1/900')
        ->and(LedgerCorrections::creditNoteKey('c1', '900'))->toBe(LedgerCorrections::creditNoteKey('c1', '900'))
        ->and(strlen(LedgerCorrections::creditNoteKey(str_repeat('c', 64), str_repeat('9', 191))))->toBeLessThanOrEqual(191)
        ->and(LedgerCorrections::evidence('', '900'))->toBe('Zoho credit note 900 (id 900)');
});

/**
 * A credit note the accountant makes in Zoho from the invoice: of one of its lines, or of all of them when `$line` is null; with a
 * reference when given.
 */
function azohoBackfillHandNote(object $t, ?int $line, string $reference = ''): string
{
    $books = $t->services['clients']->forConnection($t->connection);
    $invoice = $t->fake->record('invoices', $t->invoiceId);
    $lines = array_map(fn (array $l) => array_intersect_key($l, array_flip(['item_id', 'name', 'quantity', 'rate', 'tax_id'])), $invoice['line_items']);
    $id = (string) $books->post('/creditnotes', ['customer_id' => $invoice['customer_id'], 'date' => '2026-12-12', 'invoice_id' => $t->invoiceId, 'reference_number' => $reference,
        'is_inclusive_tax' => $invoice['is_inclusive_tax'] ?? true, 'line_items' => $line === null ? $lines : [$lines[$line]]])->json('creditnote.creditnote_id');

    if ($line === null) {
        $books->post("/creditnotes/{$id}/refunds", ['date' => '2026-12-12', 'refund_mode' => 'creditcard', 'from_account_id' => '9000000000902', 'amount' => $invoice['total']]);
    }

    $t->fake->advance(120);

    return $id;
}

it('settles, on a later run, the replacement of a voided credit note that an aFina keeping the refund left unsettled', function () {
    if (!method_exists(Settlement::class, 'refundId')) {
        $this->markTestSkipped('This aFina keeps the refund with the withdrawn correction (before ACC-12y).');
    }

    $refundId = azohoBackfillAfinaRefund($this->connection);
    ($this->refund)(azohoRefund(12300, ['refund_id' => $refundId]), $this->accountant);
    $first = azohoBackfillHandNote($this, null, 'REFUND-f0c1d2e3-0000-4000-8000-000000000002');
    $this->fake->advance(120);
    ($this->poll)();
    $this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['creditnotes'][$first]['status'] = 'void';
    azohoBackfillHandNote($this, null, 'REFUND-f0c1d2e3-0000-4000-8000-000000000002');
    $this->fake->advance(120);
    ($this->poll)();
    ($this->poll)();
    [, $replacement] = ($this->position)()->corrections;
    // What such an aFina left: the replacement recorded, its settlement refused.
    DB::table('afina_document_correction_settlements')->where('correction_id', DB::table('afina_document_corrections')->max('id'))->delete();
    ($this->run)();
    [$withdrawn, $settled] = ($this->position)()->corrections;

    expect($withdrawn->status)->toBe(CorrectionRecord::WITHDRAWN)
        ->and($settled->id)->toBe($replacement->id)
        ->and(array_map(fn ($s) => [$s->kind, $s->ref, $s->amountMinor], $settled->settlements))->toBe([[Settlement::REFUND, $refundId, 12300]]);
});

it('settles, on a later run, the top-up an aFina that takes none left outstanding', function () {
    if (!method_exists(Settlement::class, 'refundId')) {
        $this->markTestSkipped('This aFina takes no top-up under the same refund (before ACC-12y).');
    }

    $refundId = azohoBackfillAfinaRefund($this->connection);
    ($this->refund)(azohoRefund(12300, ['refund_id' => $refundId]), $this->accountant);
    azohoBackfillHandNote($this, null, 'REFUND-f0c1d2e3-0000-4000-8000-000000000002');
    ($this->poll)();
    // What such an aFina left: only the first 100.00 of the 123.00 the credit note gave back.
    DB::table('afina_document_correction_settlements')->update(['amount_minor' => 10000]);
    [$correction] = ($this->position)()->corrections;
    $waits = fn (?bool $topsUp) => (new LedgerCorrections(new CorrectionLedger(), new CorrectionQueries(), topsUp: $topsUp))
        ->unsettledBy($this->original, $this->key, $correction->documentId, $refundId, 12300);

    expect($waits(false))->toBeFalse()->and($waits(null))->toBeTrue();

    ($this->run)();

    expect(array_map(fn ($s) => [$s->ref, $s->amountMinor], ($this->position)()->corrections[0]->settlements))->toBe([[$refundId, 10000], [$refundId . '#after-10000', 2300]])
        ->and(($this->run)()['notes'])->toBe([]);
});

/** As before aZoho used aFina's correction ledger: the credit notes stand in aFina's documents with no correction. */
function azohoBackfillForget(): void
{
    DB::table('afina_document_correction_settlements')->delete();
    DB::table('afina_document_correction_lines')->delete();
    DB::table('afina_document_corrections')->delete();
    DB::table(AccountantRefunds::TABLE)->update(['ledger_state' => null, 'correction_id' => null]);

    foreach (DB::table('afina_external_refs')->where('entity_type', RefundExporter::ENTITY)->get() as $reference) {
        $metadata = array_filter((array) json_decode((string) $reference->metadata, true), fn (string $key) => !str_starts_with($key, 'correction'), ARRAY_FILTER_USE_KEY);
        DB::table('afina_external_refs')->where('id', $reference->id)->update(['metadata' => json_encode($metadata)]);
    }
}

/** An aFina refund of a payment made for the order, as the kernel keeps it once the money went back. */
function azohoBackfillAfinaRefund(\Elcreator\aFina\Connections\Connection $connection): string
{
    $link = DB::table('afina_document_links')->where('type', 'order')->first();
    $payment = DB::table('afina_payments')->insertGetId(['uuid' => 'a1b2c3d4-0000-4000-8000-000000000009', 'connection_id' => $connection->id(), 'provider' => 'stripe',
        'environment' => $connection->environment(), 'commerce_source' => $link->source, 'order_local_type' => $link->local_type, 'order_local_id' => $link->target_id, 'context' => '{}',
        'create_operation_key' => 'test-payment-backfill', 'amount_minor' => 12300, 'currency' => 'EUR', 'ledger_kind' => 'final', 'status' => 'captured', 'captured_minor' => 12300,
        'created_at' => '2026-12-10 10:00:00', 'updated_at' => '2026-12-10 10:00:00']);
    DB::table('afina_refunds')->insert(['uuid' => 'b1c2d3e4-0000-4000-8000-000000000009', 'payment_id' => $payment, 'parent_fact_id' => 'f0c1d2e3-0000-4000-8000-000000000001',
        'amount_minor' => 12300, 'currency' => 'EUR', 'status' => 'confirmed', 'created_at' => '2026-12-11 23:30:00', 'updated_at' => '2026-12-11 23:30:00']);

    return 'b1c2d3e4-0000-4000-8000-000000000009';
}

/** @return array{0: int, 1: string} exit code and output of the command */
function azohoBackfillCommand(object $t, array $input): array
{
    $command = new CorrectionsBackfillCommand();
    $output = new BufferedOutput();
    $args = new ArrayInput($input, $command->getDefinition());
    $command->setInput($args);
    $command->setOutput(new OutputStyle($args, $output));

    return [$command->handle($t->services['connections'], ($t->backfill)()), trim($output->fetch())];
}
