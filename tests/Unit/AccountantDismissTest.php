<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Exceptions\ValidationException;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Refunds\AccountantRefunds;
use Elcreator\aZoho\Refunds\LedgerCorrections;
use Elcreator\aZoho\Review\Reviews;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const DISMISS_REFERENCE = 'REFUND-f0c1d2e3-0000-4000-8000-000000000002';

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $this->services = azohoServices($this->fake, $this->http = azohoHttp($this->fake));
    $this->connection = azohoConnected($this->services, $this->fake);
    azohoInvoiceMappings($this->connection);
    azohoMapping(MappingDomains::PAYMENT_MODE, 'stripe', 'creditcard', $this->connection->id());
    azohoMapping(MappingDomains::DEPOSIT_ACCOUNT, 'stripe', '9000000000902', $this->connection->id());
    $this->shop = azohoShop([azohoSimpleOrder()]);
    $this->refund = fn (string $mode = 'accountant', $event = null) => azohoDelivery($this->services, $this->shop, ['refund' => ['export' => $mode]])->refund($this->connection->id(), $event ?? azohoRefund());
    $this->poll = function (string $mode = 'accountant'): array {
        $this->fake->advance(120);

        return azohoPoller($this->services, $this->shop, ['refund' => ['export' => $mode]])->poll(azohoConnections()->get($this->connection->id()));
    };
    $this->tasks = fn (): AccountantRefunds => azohoRefunds($this->services, $this->shop, ['refund' => ['export' => 'accountant']])['accountant'];
    azohoDelivery($this->services, $this->shop, ['refund' => ['export' => 'accountant']])->payment($this->connection->id(), azohoCapture());
    $this->invoiceId = (string) DB::table('azoho_documents')->where('doc_type', 'invoice')->value('zoho_id');
    $this->original = (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $this->connection->id(), $this->connection->environment(), $this->invoiceId)->id;
    $this->fake->advance(3600);
    $this->credit = function (string $reference = DISMISS_REFERENCE, float $refund = 123.0): string {
        $books = $this->services['clients']->forConnection($this->connection);
        $invoice = $this->fake->record('invoices', $this->invoiceId);
        $id = (string) $books->post('/creditnotes', ['customer_id' => $invoice['customer_id'], 'date' => '2026-12-12', 'invoice_id' => $this->invoiceId, 'reference_number' => $reference, 'is_inclusive_tax' => true,
            'line_items' => array_map(fn (array $l) => array_intersect_key($l, array_flip(['item_id', 'name', 'quantity', 'rate', 'tax_id'])), $invoice['line_items'])])->json('creditnote.creditnote_id');
        $books->post("/creditnotes/{$id}/refunds", ['date' => '2026-12-12', 'refund_mode' => 'creditcard', 'from_account_id' => '9000000000902', 'amount' => $refund]);
        $this->fake->advance(60);

        return $id;
    };
    $this->task = fn (): ?object => DB::table(AccountantRefunds::TABLE)->orderBy('id')->first();
    $this->dismiss = fn (string $actor = 'manager:9', string $reason = 'Goodwill, booked elsewhere') => ($this->tasks)()->dismiss((int) ($this->task)()->id, $actor, 'Accountant', $reason);
    $this->position = fn () => (new CorrectionQueries())->position($this->original);
    $this->open = fn (): array => DB::table(Reviews::TABLE)->where('status', 'open')->orderBy('id')->pluck('code')->all();
    $this->written = fn (): int => count($this->fake->calls('POST'));
    $this->error = function (Closure $call): ?string {
        try {
            $call();
        } catch (ValidationException $e) {
            return $e->errorCode;
        }

        return null;
    };
});

it('ends a waiting task with who, when and why, frees its reservation, and sends nothing to Zoho', function () {
    ($this->refund)();
    $sent = ($this->written)();

    expect(($this->position)()->remainingMinor)->toBe(0);

    $task = ($this->dismiss)();
    $review = DB::table(Reviews::TABLE)->where('code', Reviews::CREDIT_NOTE_TASK)->first();

    expect($task)->toMatchObject(['status' => AccountantRefunds::DISMISSED, 'dismissed_by' => 9, 'dismissed_by_name' => 'Accountant', 'dismissal_reason' => 'Goodwill, booked elsewhere',
        'ledger_state' => AccountantRefunds::LEDGER_RELEASED, 'approved_by' => null])
        ->and((int) $task->dismissed_ts)->toBe($this->services['clients']->clock()->now()->getTimestamp())
        ->and($task->dismissed_zone)->not->toBeNull()
        ->and(($this->position)()->remainingMinor)->toBe(12300)
        ->and(($this->position)()->corrections[0])->toMatchObject(['status' => CorrectionRecord::ABANDONED, 'reasonCode' => LedgerCorrections::TASK_ENDED])
        ->and($review)->toMatchObject(['status' => Reviews::DISMISSED, 'open_marker' => null, 'closed_by' => 'Accountant', 'reason' => 'Goodwill, booked elsewhere'])
        ->and(($this->written)())->toBe($sent);
});

it('refuses an agent, a command and a missing reason, and a review action never ends the task', function () {
    ($this->refund)();

    foreach (['mcp:9', 'azoho', 'console', 'manager:0', 'manager:', ''] as $actor) {
        expect(($this->error)(fn () => ($this->dismiss)($actor)))->toBe(ValidationException::TASK_PEOPLE_ONLY);
    }

    expect(($this->error)(fn () => ($this->dismiss)('manager:9', '  ')))->toBe(ValidationException::REASON_MISSING)
        ->and(Reviews::SELF_CLOSING)->toContain(Reviews::CREDIT_NOTE_TASK, Reviews::CREDIT_NOTE_DIFFERS)
        ->and(($this->task)()->status)->toBe(AccountantRefunds::WAITING)
        ->and(($this->open)())->toBe([Reviews::CREDIT_NOTE_TASK]);
});

it('does not dismiss a task whose credit note fits or was approved, nor one twice', function () {
    ($this->refund)();
    ($this->credit)();
    ($this->poll)();

    expect(($this->task)()->status)->toBe(AccountantRefunds::MATCHED)
        ->and(($this->error)(fn () => ($this->dismiss)()))->toBe(ValidationException::TASK_NOT_DISMISSIBLE);

    ($this->tasks)()->approve((int) ($this->task)()->id, 9, 'Accountant', 'Checked');

    expect(($this->error)(fn () => ($this->dismiss)()))->toBe(ValidationException::TASK_NOT_DISMISSIBLE);

    DB::table(AccountantRefunds::TABLE)->update(['status' => AccountantRefunds::WAITING, 'creditnote_id' => null]);
    ($this->dismiss)();

    // The second of two people is told, and changes nothing of the first.
    expect(($this->error)(fn () => ($this->tasks)()->dismiss((int) ($this->task)()->id, 'manager:7', 'Owner', 'Mine')))->toBe(ValidationException::TASK_NOT_DISMISSIBLE)
        ->and(($this->task)())->toMatchObject(['dismissed_by' => 9, 'dismissal_reason' => 'Goodwill, booked elsewhere'])
        ->and(($this->error)(fn () => ($this->tasks)()->approve((int) ($this->task)()->id, 9, 'Accountant', 'Late')))->toBe(ValidationException::TASK_NOT_APPROVABLE);
});

it('makes no new task, reservation or credit note when the refund of a dismissed task is delivered again, also in auto mode', function () {
    ($this->refund)();
    ($this->dismiss)();
    $sent = ($this->written)();
    $again = ($this->refund)();
    $auto = ($this->refund)('auto');

    expect($again->receipt)->toMatchArray(['accountant_task' => (int) ($this->task)()->id, 'status' => AccountantRefunds::DISMISSED])
        ->and($auto->receipt)->toMatchArray(['skipped' => 'accountant_task'])
        ->and(DB::table(AccountantRefunds::TABLE)->count())->toBe(1)
        ->and(($this->written)())->toBe($sent)
        ->and(($this->open)())->toBe([])
        ->and(($this->position)()->remainingMinor)->toBe(12300);
});

it('tells a person of a credit note found for a dismissed task, and leaves the task dismissed', function (string $reference) {
    ($this->refund)();
    ($this->dismiss)();
    $note = ($this->credit)($reference);
    ($this->poll)();
    $review = DB::table(Reviews::TABLE)->where(['code' => Reviews::CREDIT_NOTE_UNMATCHED, 'status' => 'open'])->first();

    expect(($this->task)())->toMatchObject(['status' => AccountantRefunds::DISMISSED, 'creditnote_id' => null])
        ->and(json_decode($review->details, true))->toMatchArray(['creditnote_id' => $note, 'why' => ['dismissed'], 'dismissed_task' => (int) ($this->task)()->id, 'order' => '813'])
        ->and(DB::table('azoho_credit_notes')->value('task_id'))->toBeNull();
})->with([DISMISS_REFERENCE, 'by hand']);

it('gives a credit note with the reference of a dismissed refund to no other task of the invoice', function () {
    ($this->refund)();
    ($this->dismiss)();
    ($this->refund)('accountant', azohoRefund(12300, ['fact_id' => 'f0c1d2e3-0000-4000-8000-000000000009']));
    $other = DB::table(AccountantRefunds::TABLE)->where('status', AccountantRefunds::WAITING)->first();
    ($this->credit)();
    ($this->poll)();

    expect($other)->not->toBeNull()
        ->and(DB::table(AccountantRefunds::TABLE)->where('id', $other->id)->value('status'))->toBe(AccountantRefunds::WAITING)
        ->and(($this->open)())->toContain(Reviews::CREDIT_NOTE_UNMATCHED);

    // One without a reference is the open task's.
    ($this->credit)('by hand');
    ($this->poll)();

    expect(DB::table(AccountantRefunds::TABLE)->where('id', $other->id)->value('status'))->toBe(AccountantRefunds::MATCHED);
});

it('takes a credit note from its task when it names a dismissed refund since', function (string $reference) {
    ($this->refund)();
    ($this->dismiss)();
    ($this->refund)('accountant', azohoRefund(12300, ['fact_id' => 'f0c1d2e3-0000-4000-8000-000000000009']));
    $other = (int) DB::table(AccountantRefunds::TABLE)->where('status', AccountantRefunds::WAITING)->value('id');
    $note = ($this->credit)($reference);
    ($this->poll)();
    $before = DB::table(AccountantRefunds::TABLE)->where('id', $other)->value('status');
    $this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['creditnotes'][$note]['reference_number'] = DISMISS_REFERENCE;
    DB::table('azoho_credit_notes')->update(['state' => 'due']);
    ($this->poll)();

    expect([$before, DB::table(AccountantRefunds::TABLE)->where('id', $other)->value('status')])->toBe([AccountantRefunds::MATCHED, AccountantRefunds::WAITING])
        ->and(($this->open)())->toContain(Reviews::CREDIT_NOTE_UNMATCHED)
        ->and(DB::table('azoho_credit_notes')->value('task_id'))->toBeNull();
})->with(['by hand', 'REFUND-f0c1d2e3-0000-4000-8000-000000000009']);

it('dismisses a task whose credit note differs, and hands that credit note to a person', function () {
    ($this->refund)();
    $note = ($this->credit)(DISMISS_REFERENCE, 100.0);
    ($this->poll)();

    expect(($this->open)())->toBe([Reviews::CREDIT_NOTE_DIFFERS]);

    $task = ($this->dismiss)();

    expect($task)->toMatchObject(['status' => AccountantRefunds::DISMISSED, 'creditnote_id' => null, 'ledger_state' => AccountantRefunds::LEDGER_RELEASED])
        ->and($task->creditnote_number)->not->toBeNull()
        ->and(($this->open)())->toBe([])
        ->and(($this->position)()->remainingMinor)->toBe(12300);

    ($this->poll)();

    expect(($this->open)())->toBe([Reviews::CREDIT_NOTE_UNMATCHED])
        ->and(($this->task)()->status)->toBe(AccountantRefunds::DISMISSED)
        ->and(DB::table('azoho_credit_notes')->where('creditnote_id', $note)->value('task_id'))->toBeNull();

    // Its void later opens nothing either.
    $this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['creditnotes'][$note]['status'] = 'void';
    DB::table('azoho_credit_notes')->update(['state' => 'due']);
    ($this->poll)();

    expect(($this->task)()->status)->toBe(AccountantRefunds::DISMISSED)->and(($this->open)())->toBe([]);
});

it('stands when the task is dismissed while the status check compares or loses its credit note', function (bool $void) {
    ($this->refund)();
    $note = ($this->credit)(DISMISS_REFERENCE, $void ? 100.0 : 123.0);

    if ($void) {
        ($this->poll)();
        $this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['creditnotes'][$note]['status'] = 'void';
        DB::table('azoho_credit_notes')->update(['state' => 'due']);
    }

    $done = false;
    $this->http->globalRequestMiddleware(function ($request) use (&$done, $note) {
        if (!$done && str_ends_with($request->getUri()->getPath(), "/creditnotes/{$note}/refunds")) {
            $done = true;
            ($this->dismiss)();
        }

        return $request;
    });
    ($this->poll)();

    expect($done)->toBeTrue()
        ->and(($this->task)())->toMatchObject(['status' => AccountantRefunds::DISMISSED, 'dismissed_by' => 9, 'creditnote_id' => null])
        ->and(($this->open)())->toBe($void ? [] : [Reviews::CREDIT_NOTE_UNMATCHED])
        ->and((new DocumentQueries())->findByExternal('zoho', $this->connection->id(), 'live', $note))->toBeNull()
        ->and(($this->position)()->remainingMinor)->toBe(12300);
})->with(['compares' => false, 'loses' => true]);

it('stands when the ledger fails or is not there, and the status check frees the reservation later, also with refunds off', function (bool $missing) {
    ($this->refund)();
    $missing ? Schema::rename('afina_document_corrections', 'corrections_away')
        : DB::statement("create trigger refuse before update on afina_document_corrections begin select raise(abort, 'refused'); end");
    $task = ($this->dismiss)();

    expect($task)->toMatchObject(['status' => AccountantRefunds::DISMISSED, 'ledger_state' => AccountantRefunds::LEDGER_RELEASING]);

    $missing ? Schema::rename('corrections_away', 'afina_document_corrections') : ($this->poll)('off');

    expect(($this->task)()->ledger_state)->toBe(AccountantRefunds::LEDGER_RELEASING)->and(($this->position)()->remainingMinor)->toBe(0);

    $missing || DB::statement('drop trigger refuse');
    ($this->poll)('off');
    ($this->poll)('off');

    expect(($this->task)()->ledger_state)->toBe(AccountantRefunds::LEDGER_RELEASED)
        ->and(($this->position)()->remainingMinor)->toBe(12300)
        ->and(($this->position)()->corrections)->toHaveCount(1);
})->with(['fails' => false, 'missing' => true]);

it('takes back a reservation made while the task is dismissed', function () {
    $done = false;
    DB::listen(function ($query) use (&$done) {
        if (!$done && str_starts_with($query->sql, 'insert into "afina_document_corrections"')) {
            $done = true;
            DB::table(AccountantRefunds::TABLE)->update(['status' => AccountantRefunds::DISMISSED, 'dismissed_by' => 9]);
        }
    });
    ($this->refund)();

    expect($done)->toBeTrue()
        ->and(($this->task)())->toMatchObject(['status' => AccountantRefunds::DISMISSED, 'ledger_state' => AccountantRefunds::LEDGER_RELEASED])
        ->and(($this->position)()->corrections[0])->toMatchObject(['status' => CorrectionRecord::ABANDONED, 'reasonCode' => LedgerCorrections::TASK_ENDED])
        ->and(($this->open)())->toBe([Reviews::CREDIT_NOTE_TASK]); // the raw update above closed no question
});

it('frees a reservation made while the task is dismissed at a later status check when the ledger fails first', function () {
    DB::statement("create trigger refuse before update on afina_document_corrections when new.status = 'abandoned' begin select raise(abort, 'refused'); end");
    $done = false;
    DB::listen(function ($query) use (&$done) {
        if (!$done && str_starts_with($query->sql, 'insert into "afina_document_corrections"')) {
            $done = true;
            // Dismissed before the reservation was there: its release found nothing.
            DB::table(AccountantRefunds::TABLE)->update(['status' => AccountantRefunds::DISMISSED, 'dismissed_by' => 9]);
        }
    });
    ($this->refund)();
    $held = [($this->task)()->ledger_state, ($this->position)()->remainingMinor];
    DB::statement('drop trigger refuse');
    ($this->poll)('off');

    expect($held)->toBe([AccountantRefunds::LEDGER_RELEASING, 0])
        ->and(($this->task)()->ledger_state)->toBe(AccountantRefunds::LEDGER_RELEASED)
        ->and(($this->position)()->remainingMinor)->toBe(12300);
});

it('keeps the release open when a reservation appears right after the dismissal looked for one', function () {
    ($this->refund)();
    DB::table('afina_document_correction_lines')->delete();
    DB::table('afina_document_corrections')->delete();
    DB::table(AccountantRefunds::TABLE)->update(['ledger_state' => null, 'correction_id' => null]);
    $done = false;
    DB::listen(function ($query) use (&$done) {
        if (!$done && str_contains($query->sql, 'from "afina_document_corrections"') && ($this->task)()->status === AccountantRefunds::DISMISSED) {
            $done = true;
            DB::table(AccountantRefunds::TABLE)->update(['correction_id' => 'made-meanwhile']);
        }
    });

    ($this->dismiss)();

    expect($done)->toBeTrue()->and(($this->task)()->ledger_state)->toBe(AccountantRefunds::LEDGER_RELEASING);
});

it('shows no reservation once it was issued with a credit note that differs since', function () {
    ($this->refund)();
    $note = ($this->credit)();
    ($this->poll)();
    $this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['creditnotes'][$note]['date'] = '2026-12-11';
    $this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['creditnotes'][$note]['balance'] = 5.0;
    DB::table('azoho_credit_notes')->update(['state' => 'due']);
    ($this->poll)();

    expect(($this->task)()->status)->toBe(AccountantRefunds::DIFFERS)
        ->and(($this->dismiss)())->toMatchObject(['status' => AccountantRefunds::DISMISSED, 'ledger_state' => null])
        ->and(($this->position)()->corrections[0]->status)->toBe(CorrectionRecord::ISSUED);
});
