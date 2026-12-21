<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Refunds\AccountantRefunds;
use Elcreator\aZoho\Refunds\CreditNoteDiscovery;
use Elcreator\aZoho\Refunds\CreditNoteReconciler;
use Elcreator\aZoho\Refunds\RefundExporter;
use Elcreator\aZoho\Review\Reviews;
use Elcreator\aZoho\Support\Decimal;
use Elcreator\aZoho\Testing\Fault;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $this->services = azohoServices($this->fake, $this->http = azohoHttp($this->fake));
    $this->connection = azohoConnected($this->services, $this->fake);
    azohoInvoiceMappings($this->connection);
    azohoMapping(MappingDomains::PAYMENT_MODE, 'stripe', 'creditcard', $this->connection->id());
    azohoMapping(MappingDomains::DEPOSIT_ACCOUNT, 'stripe', '9000000000902', $this->connection->id());
    $this->shop = azohoShop([azohoSimpleOrder()]);
    $this->package = ['refund' => ['export' => 'accountant']];
    $this->delivery = fn (array $package = []) => azohoDelivery($this->services, $this->shop, array_replace_recursive($this->package, $package));
    $this->refund = fn ($event = null, array $package = []) => ($this->delivery)($package)->refund($this->connection->id(), $event ?? azohoRefund());
    $this->poll = function (array $package = []): array {
        $this->fake->advance(120);

        return azohoPoller($this->services, $this->shop, array_replace_recursive($this->package, $package))->poll(azohoConnections()->get($this->connection->id()));
    };
    $this->books = fn () => $this->services['clients']->forConnection($this->connection);
    $this->accountant = fn () => azohoRefunds($this->services, $this->shop, $this->package)['accountant'];
    ($this->delivery)()->payment($this->connection->id(), azohoCapture());
    $this->invoiceId = (string) DB::table('azoho_documents')->where('doc_type', 'invoice')->value('zoho_id');
    $this->fake->advance(3600);
    // A credit note the accountant makes in Zoho, refunded unless $refund is null.
    $this->credit = function (array $o = [], ?float $refund = 123.0, array $r = []): string {
        $invoice = $this->fake->record('invoices', $this->invoiceId);
        $lines = array_map(fn (array $line) => array_intersect_key($line, array_flip(['item_id', 'name', 'quantity', 'rate', 'tax_id'])), $invoice['line_items']);
        $id = (string) ($this->books)()->post('/creditnotes', $o + ['customer_id' => $invoice['customer_id'], 'date' => '2026-12-12', 'reference_number' => 'REFUND-f0c1d2e3-0000-4000-8000-000000000002',
            'is_inclusive_tax' => $invoice['is_inclusive_tax'] ?? true, 'line_items' => $lines])->json('creditnote.creditnote_id');

        if ($refund !== null) {
            ($this->books)()->post("/creditnotes/{$id}/refunds", $r + ['date' => '2026-12-12', 'refund_mode' => 'creditcard', 'from_account_id' => '9000000000902', 'amount' => $refund]);
        }

        $this->fake->advance(60);

        return $id;
    };
    $this->task = fn (): ?object => DB::table(AccountantRefunds::TABLE)->orderBy('id')->first();
    $this->reviews = fn (): array => DB::table(Reviews::TABLE)->where('status', 'open')->orderBy('id')->pluck('code')->all();
    $this->creditNotesSent = fn (): int => count(array_filter($this->fake->calls('POST'), fn ($call) => str_starts_with($call->path, '/books/v3/creditnotes')));
});

it('reads the refund export mode, older bools included, and makes nothing for a value it does not know', function (mixed $value, string $mode) {
    $refunds = azohoRefunds($this->services, $this->shop, ['refund' => ['export' => $value]])['refunds'];

    expect($refunds->mode($this->connection))->toBe($mode)->and($refunds->enabled($this->connection))->toBe($mode === RefundExporter::AUTO);
})->with([
    [false, RefundExporter::OFF], ['off', RefundExporter::OFF], [true, RefundExporter::AUTO], ['auto', RefundExporter::AUTO],
    ['accountant', RefundExporter::ACCOUNTANT], ['yes', RefundExporter::OFF], [null, RefundExporter::OFF],
]);

it('leaves a refund to the accountant once, without sending anything to Zoho', function () {
    $outcome = ($this->refund)();
    $again = ($this->refund)();
    $task = ($this->task)();

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($outcome->receipt)->toMatchArray(['order' => '813', 'accountant_task' => (int) $task->id, 'status' => 'waiting', 'invoice_id' => $this->invoiceId, 'amount' => '123.00', 'currency' => 'EUR'])
        ->and($again->receipt['accountant_task'])->toBe((int) $task->id)
        ->and(DB::table(AccountantRefunds::TABLE)->count())->toBe(1)
        ->and(($this->creditNotesSent)())->toBe(0)
        ->and($task)->toMatchObject(['reference' => 'REFUND-f0c1d2e3-0000-4000-8000-000000000002', 'refunded_on' => '2026-12-12', 'payment_mode' => 'creditcard',
            'account_id' => '9000000000902', 'method_code' => 'stripe', 'provider_ref' => 're_demo_1', 'origin' => 'refund', 'customer_id' => $this->fake->record('invoices', $this->invoiceId)['customer_id']])
        ->and(($this->reviews)())->toBe([Reviews::CREDIT_NOTE_TASK]);
});

it('leaves unchecked what neither the refund nor Zoho tells, and compares the taxes of a part only with the rates of the invoice', function () {
    $task = (object) ['invoice_id' => 'I1', 'invoice_number' => 'INV-1', 'reference' => 'REFUND-x', 'customer_id' => 'C1', 'currency' => 'EUR', 'amount' => '50.0000', 'returned' => '50.0000',
        'refunded_on' => '2026-12-12', 'payment_mode' => null, 'account_id' => '9000000000902'];
    $invoice = ['total' => '123.00', 'line_items' => [['tax_id' => 'T23', 'tax_percentage' => 23]], 'taxes' => [['tax_id' => 'T23', 'tax_name' => 'VAT', 'tax_amount' => '23.00']]];
    $note = ['creditnote_id' => 'N1', 'invoice_id' => 'I1', 'customer_id' => 'C1', 'currency_code' => 'EUR', 'total' => '50.00', 'balance' => '0', 'status' => 'closed',
        'line_items' => [['tax_id' => 'T23', 'tax_percentage' => 23]], 'taxes' => [['tax_id' => 'T23', 'tax_name' => 'VAT', 'tax_amount' => '9.35']]];
    $refunds = [['amount' => '50.00', 'date' => '2026-12-12', 'refund_mode' => 'cash']];
    $results = fn (array $report) => array_column($report['checks'], 'result', 'field');

    expect($results(CreditNoteReconciler::compare($task, $note, $refunds, $invoice)))->toMatchArray(['method' => 'unchecked', 'account' => 'unchecked', 'taxes' => 'ok'])
        ->and(CreditNoteReconciler::compare($task, $note, $refunds, $invoice)['matched'])->toBeTrue()
        ->and($results(CreditNoteReconciler::compare($task, ['taxes' => [['tax_id' => 'T10', 'tax_amount' => '4.55']], 'line_items' => [['tax_id' => 'T10', 'tax_percentage' => 10]]] + $note, $refunds, $invoice))['taxes'])->toBe('differs')
        ->and($results(CreditNoteReconciler::compare($task, $note, $refunds, null))['taxes'])->toBe('unchecked')
        ->and(CreditNoteReconciler::compare($task, ['invoices_credited' => [['invoice_id' => 'I2', 'amount_applied' => '10']]] + $note, $refunds, $invoice)['differences'])->toContain('invoice');
});

it('does not take the reference of the refund over another invoice the credit note was made from', function () {
    $task = (object) ['invoice_id' => 'I1', 'invoice_number' => 'INV-1', 'reference' => 'REFUND-x', 'customer_id' => 'C1', 'currency' => 'EUR', 'amount' => '123.0000', 'returned' => '123.0000',
        'refunded_on' => '2026-12-12', 'payment_mode' => 'cash', 'account_id' => '9000000000902'];
    $note = ['creditnote_id' => 'N1', 'reference_number' => 'REFUND-x', 'customer_id' => 'C1', 'currency_code' => 'EUR', 'total' => '123.00', 'balance' => '0', 'status' => 'closed'];
    $refunds = [['amount' => '123.00', 'date' => '2026-12-12', 'refund_mode' => 'cash', 'from_account_id' => '9000000000902']];
    $invoice = fn (array $report) => array_column($report['checks'], null, 'field')['invoice'];

    expect(CreditNoteReconciler::compare($task, $note, $refunds, null)['matched'])->toBeTrue()
        ->and(CreditNoteReconciler::compare($task, ['invoice_id' => 'I1'] + $note, $refunds, null)['matched'])->toBeTrue()
        ->and(CreditNoteReconciler::compare($task, ['invoice_id' => 'I1', 'reference_number' => 'by hand'] + $note, $refunds, null)['matched'])->toBeTrue()
        ->and(CreditNoteReconciler::compare($task, ['invoice_id' => 'I2', 'invoice_number' => 'INV-2'] + $note, $refunds, null)['differences'])->toBe(['invoice'])
        ->and($invoice(CreditNoteReconciler::compare($task, ['invoice_id' => 'I2', 'invoice_number' => 'INV-2', 'invoices_credited' => [['invoice_id' => 'I1', 'amount_applied' => '0']]] + $note, $refunds, null)))
        ->toMatchArray(['actual' => 'I1, INV-2', 'result' => 'differs']);
});

it('asks about a credit note for a part of a taxed invoice that credits no tax', function () {
    $task = (object) ['invoice_id' => 'I1', 'invoice_number' => 'INV-1', 'reference' => 'REFUND-x', 'customer_id' => 'C1', 'currency' => 'EUR', 'amount' => '50.0000', 'returned' => '50.0000',
        'refunded_on' => '2026-12-12', 'payment_mode' => null, 'account_id' => null];
    $taxed = ['total' => '123.00', 'line_items' => [['tax_id' => 'T23', 'tax_percentage' => 23]], 'taxes' => [['tax_id' => 'T23', 'tax_name' => 'VAT', 'tax_amount' => '23.00']]];
    $mixed = ['total' => '123.00', 'line_items' => [['tax_id' => 'T23', 'tax_percentage' => 23], ['tax_id' => 'T0', 'tax_percentage' => 0]],
        'taxes' => [['tax_id' => 'T23', 'tax_name' => 'VAT', 'tax_amount' => '13.00'], ['tax_id' => 'T0', 'tax_name' => 'Zero', 'tax_amount' => '0']]];
    $note = ['creditnote_id' => 'N1', 'invoice_id' => 'I1', 'customer_id' => 'C1', 'currency_code' => 'EUR', 'total' => '50.00', 'balance' => '0', 'status' => 'closed'];
    $refunds = [['amount' => '50.00', 'date' => '2026-12-12']];
    $taxes = fn (array $creditNote, array $invoice) => array_column(CreditNoteReconciler::compare($task, $creditNote, $refunds, $invoice)['checks'], 'result', 'field')['taxes'];
    $zero = ['line_items' => [['tax_id' => 'T23', 'tax_percentage' => 23]], 'taxes' => [['tax_id' => 'T23', 'tax_name' => 'VAT', 'tax_amount' => '0']]];

    expect($taxes($note, $taxed))->toBe('differs')
        ->and($taxes($zero + $note, $taxed))->toBe('differs')
        ->and($taxes(['line_items' => [['tax_id' => 'T23', 'tax_percentage' => 23]], 'taxes' => [['tax_id' => 'T23', 'tax_name' => 'VAT', 'tax_amount' => '9.35']]] + $note, $taxed))->toBe('ok')
        ->and($taxes(['line_items' => [['tax_id' => 'T0', 'tax_percentage' => 0]], 'taxes' => [['tax_id' => 'T0', 'tax_name' => 'Zero', 'tax_amount' => '0']]] + $note, $mixed))->toBe('ok')
        ->and($taxes($note, ['total' => '123.00', 'line_items' => [], 'taxes' => []]))->toBe('ok');
});

it('closes the task when the accountant\'s credit note fits the refund, and records it in aFina\'s documents as correcting the invoice', function () {
    ($this->refund)();
    $creditNote = ($this->credit)();
    $result = ($this->poll)();
    $task = ($this->task)();
    $report = json_decode($task->report, true);
    $document = (new DocumentQueries())->findByExternal('zoho', $this->connection->id(), 'live', $creditNote);
    $invoice = (new DocumentQueries())->findByExternal('zoho', $this->connection->id(), 'live', $this->invoiceId);

    expect($result['credit_notes'])->toBe(1)
        ->and($task)->toMatchObject(['status' => AccountantRefunds::MATCHED, 'creditnote_id' => $creditNote])
        ->and($report['matched'])->toBeTrue()
        ->and(array_column($report['checks'], 'field'))->toBe(['invoice', 'customer', 'currency', 'amount', 'taxes', 'applied', 'refunded', 'balance', 'date', 'method', 'account', 'status'])
        ->and(array_unique(array_column($report['checks'], 'result')))->toBe(['ok'])
        ->and(($this->reviews)())->toBe([])
        ->and($document?->kind)->toBe(LegalDocument::CREDIT_NOTE)
        ->and(array_map(fn ($link) => [$link->type, $link->relation, $link->id], $document->links))
        ->toContain(['document', 'corrects', $invoice->id], ['order', 'order', '813'], ['payment', 'refund', 'a3f0c1d2-0000-4000-8000-000000000001'])
        // Zoho is only read.
        ->and(($this->creditNotesSent)())->toBe(2);
});

it('leaves the task open with the exact difference when the credit note does not fit', function () {
    ($this->refund)();
    ($this->credit)(['reference_number' => 'REFUND-f0c1d2e3-0000-4000-8000-000000000002'], 100.0, ['date' => '2026-12-13', 'refund_mode' => 'cash']);
    ($this->poll)();
    $task = ($this->task)();
    $checks = array_column(json_decode($task->report, true)['checks'], null, 'field');

    expect($task->status)->toBe(AccountantRefunds::DIFFERS)
        ->and(json_decode($task->report, true)['differences'])->toBe(['refunded', 'balance', 'date', 'method'])
        ->and($checks['refunded'])->toMatchArray(['expected' => '123.00', 'actual' => '100.00', 'result' => 'differs'])
        ->and($checks['balance'])->toMatchArray(['expected' => '0.00', 'actual' => '23.00'])
        ->and($checks['method'])->toMatchArray(['expected' => 'creditcard', 'actual' => 'cash'])
        ->and(($this->reviews)())->toBe([Reviews::CREDIT_NOTE_DIFFERS]);
});

it('finds a credit note made from the invoice without the reference of the refund', function () {
    ($this->refund)();
    ($this->credit)(['reference_number' => 'by hand', 'invoice_id' => $this->invoiceId]);
    ($this->poll)();

    expect(($this->task)()->status)->toBe(AccountantRefunds::MATCHED);
});

it('leaves the task open and records nothing when the credit note with the reference of the refund was made from another invoice', function () {
    $this->shop->orders['814'] = azohoSimpleOrder(['localId' => '814', 'reference' => 'SK-814']);
    ($this->delivery)()->payment($this->connection->id(), azohoCapture(['814'], ['fact_id' => 'f0c1d2e3-0000-4000-8000-000000000003']));
    $other = (string) DB::table('azoho_documents')->where('doc_type', 'invoice')->where('zoho_id', '!=', $this->invoiceId)->value('zoho_id');
    ($this->refund)();
    $creditNote = ($this->credit)(['invoice_id' => $other]);
    ($this->poll)();
    $task = ($this->task)();

    expect($task)->toMatchObject(['status' => AccountantRefunds::DIFFERS, 'creditnote_id' => $creditNote])
        ->and(json_decode($task->report, true)['differences'])->toBe(['invoice'])
        ->and((new DocumentQueries())->findByExternal('zoho', $this->connection->id(), 'live', $creditNote))->toBeNull()
        ->and(($this->reviews)())->toBe([Reviews::CREDIT_NOTE_DIFFERS]);
});

it('compares the task with a credit note made before the refund came to the shop', function () {
    ($this->credit)(['reference_number' => 'by hand', 'invoice_id' => $this->invoiceId]);
    ($this->poll)();

    expect(($this->reviews)())->toBe([Reviews::CREDIT_NOTE_UNMATCHED]);

    ($this->refund)();
    ($this->poll)();

    expect(($this->task)()->status)->toBe(AccountantRefunds::MATCHED)->and(($this->reviews)())->toBe([]);
});

it('finishes the task of a refund on a retry when its first run failed after making it', function () {
    ($this->credit)(['reference_number' => 'by hand', 'invoice_id' => $this->invoiceId]);
    ($this->poll)();
    $sent = ($this->creditNotesSent)();
    // The question to the accountant cannot be stored: the run fails after the task was made.
    Schema::rename(Reviews::TABLE, 'azoho_reviews_away');
    $failed = ($this->refund)();
    Schema::rename('azoho_reviews_away', Reviews::TABLE);

    expect($failed->kind)->not->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(DB::table(AccountantRefunds::TABLE)->count())->toBe(0)
        ->and(DB::table(CreditNoteDiscovery::TABLE)->value('state'))->not->toBe(CreditNoteDiscovery::DUE);

    $retry = ($this->refund)();

    expect($retry->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and(DB::table(AccountantRefunds::TABLE)->count())->toBe(1)
        ->and(($this->reviews)())->toBe([Reviews::CREDIT_NOTE_UNMATCHED, Reviews::CREDIT_NOTE_TASK])
        ->and(DB::table(CreditNoteDiscovery::TABLE)->value('state'))->toBe(CreditNoteDiscovery::DUE);

    ($this->refund)();
    ($this->poll)();

    expect(($this->task)()->status)->toBe(AccountantRefunds::MATCHED)->and(($this->reviews)())->toBe([])
        ->and(DB::table(AccountantRefunds::TABLE)->count())->toBe(1)->and(($this->creditNotesSent)())->toBe($sent);
});

it('tells a person of a credit note for a customer of the shop without a refund, and gives nothing back in the shop', function () {
    $creditNote = ($this->credit)(['reference_number' => 'goodwill'], 23.0);
    ($this->poll)();
    $review = DB::table(Reviews::TABLE)->where('status', 'open')->first();

    expect($review->code)->toBe(Reviews::CREDIT_NOTE_UNMATCHED)
        ->and(json_decode($review->details, true))->toMatchArray(['creditnote_id' => $creditNote, 'why' => ['none']])
        ->and(DB::table('afina_payments')->sum('refunded_minor'))->toEqual(0)
        ->and(DB::table(AccountantRefunds::TABLE)->count())->toBe(0)
        ->and(DB::table('azoho_credit_notes')->value('state'))->toBe('read');

    $reads = count($this->fake->calls('GET', "/books/v3/creditnotes/{$creditNote}"));
    ($this->poll)();

    expect(count($this->fake->calls('GET', "/books/v3/creditnotes/{$creditNote}")))->toBe($reads);
});

it('reads a credit note again when a read after its detail fails', function (string $path) {
    ($this->refund)();
    $creditNote = ($this->credit)();
    $this->fake->inject(Fault::serverError(), 'GET', str_replace(['{invoice}', '{creditnote}'], [$this->invoiceId, $creditNote], $path), 50);

    expect(fn () => ($this->poll)())->toThrow(Elcreator\aZoho\Exceptions\AZohoException::class)
        ->and($this->fake->calls('GET', "/books/v3/creditnotes/{$creditNote}"))->not->toBe([]);

    $this->fake->clearFaults();
    // Nothing changed in Zoho: only the note left unread brings the task.
    $result = ($this->poll)();

    expect($result['credit_notes'])->toBe(1)
        ->and(($this->task)())->toMatchObject(['status' => AccountantRefunds::MATCHED, 'creditnote_id' => $creditNote])
        ->and(DB::table('azoho_credit_notes')->value('state'))->toBe('read');
})->with([
    'the invoice' => ['/books/v3/invoices/{invoice}'],
    'the refunds of the credit note' => ['/books/v3/creditnotes/{creditnote}/refunds'],
]);

it('reads a credit note again when Zoho answers its invoice without the invoice', function (Closure $break) {
    ($this->refund)();
    ($this->credit)();
    $mend = $break($this);

    try {
        ($this->poll)();
    } catch (\Elcreator\aZoho\Exceptions\TransientException) {
        // The credit notes are looked for first; the later re-read of the changed invoice meets the same answer.
    }

    expect(($this->task)()->status)->toBe(AccountantRefunds::WAITING)->and(DB::table('azoho_credit_notes')->value('state'))->not->toBe('read');

    $mend();
    ($this->poll)();

    expect(($this->task)()->status)->toBe(AccountantRefunds::MATCHED);
})->with([
    'not readable' => [function ($t) {
        $t->fake->inject(Fault::invalidJson(), 'GET', "/books/v3/invoices/{$t->invoiceId}", 50);

        return fn () => $t->fake->clearFaults();
    }],
    'readable, without the invoice' => [function ($t) {
        $broken = true;
        $stub = function ($request) use (&$broken, $t) {
            return $broken && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), "/invoices/{$t->invoiceId}")
                ? Illuminate\Http\Client\Factory::response(['code' => 0, 'message' => 'success']) : null;
        };
        // Ahead of the fake, which answers every request it knows.
        (fn () => $this->stubCallbacks = $this->stubCallbacks->prepend($stub))->call($t->http);

        return function () use (&$broken) {
            $broken = false;
        };
    }],
]);

it('reads a credit note again when its refund comes to the shop while it is read', function () {
    $creditNote = ($this->credit)(['reference_number' => 'by hand', 'invoice_id' => $this->invoiceId]);
    $came = false;
    $stub = function ($request) use (&$came, $creditNote) {
        if (!$came && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), "/creditnotes/{$creditNote}/refunds")) {
            $came = true;
            ($this->refund)();
        }

        return null;
    };
    (fn () => $this->stubCallbacks = $this->stubCallbacks->prepend($stub))->call($this->http);
    ($this->poll)();

    expect($came)->toBeTrue()->and(DB::table('azoho_credit_notes')->value('state'))->toBe('due');

    ($this->poll)();

    expect(($this->task)()->status)->toBe(AccountantRefunds::MATCHED)->and(($this->reviews)())->toBe([]);
});

it('compares a credit note made from the invoice of a refund for another customer with that refund', function (bool $refundFirst) {
    // Another customer of the shop, as the accountant may pick by mistake.
    $this->shop->orders['814'] = azohoSimpleOrder(['localId' => '814', 'reference' => 'SK-814', 'customerId' => '16',
        'customer' => ['type' => 'person', 'name' => 'Peter Horák', 'email' => 'peter@example.test', 'phone' => '+421900000001']]);
    ($this->delivery)()->payment($this->connection->id(), azohoCapture(['814'], ['fact_id' => 'f0c1d2e3-0000-4000-8000-000000000003']));
    $other = (string) $this->fake->record('invoices', (string) DB::table('azoho_documents')->where('doc_type', 'invoice')->where('zoho_id', '!=', $this->invoiceId)->value('zoho_id'))['customer_id'];
    $refundFirst && ($this->refund)();
    $creditNote = ($this->credit)(['reference_number' => 'by hand', 'invoice_id' => $this->invoiceId]);
    $this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['creditnotes'][$creditNote]['customer_id'] = $other;
    ($this->poll)();

    if (!$refundFirst) {
        expect(($this->reviews)())->toBe([Reviews::CREDIT_NOTE_UNMATCHED]);
        ($this->refund)();
        ($this->poll)();
    }

    expect(($this->task)())->toMatchObject(['status' => AccountantRefunds::DIFFERS, 'creditnote_id' => $creditNote])
        ->and(json_decode(($this->task)()->report, true)['differences'])->toBe(['customer'])
        ->and(($this->reviews)())->toBe([Reviews::CREDIT_NOTE_DIFFERS]);
})->with(['the refund first' => [true], 'the credit note first' => [false]]);

it('holds a refund in auto mode when a credit note made by hand from its invoice is for another customer', function () {
    $this->shop->orders['814'] = azohoSimpleOrder(['localId' => '814', 'reference' => 'SK-814', 'customerId' => '16',
        'customer' => ['type' => 'person', 'name' => 'Peter Horák', 'email' => 'peter@example.test', 'phone' => '+421900000001']]);
    ($this->delivery)()->payment($this->connection->id(), azohoCapture(['814'], ['fact_id' => 'f0c1d2e3-0000-4000-8000-000000000003']));
    $other = (string) $this->fake->record('invoices', (string) DB::table('azoho_documents')->where('doc_type', 'invoice')->where('zoho_id', '!=', $this->invoiceId)->value('zoho_id'))['customer_id'];
    $creditNote = ($this->credit)(['reference_number' => 'by hand', 'invoice_id' => $this->invoiceId], null);
    $this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['creditnotes'][$creditNote]['customer_id'] = $other;
    ($this->poll)();
    $outcome = ($this->refund)(null, ['refund' => ['export' => 'auto']]);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_CREDITNOTE_SIMILAR'])
        ->and(($this->creditNotesSent)())->toBe(1);
});

it('marks a credit note deleted in Zoho as read once it found it gone', function () {
    $creditNote = ($this->credit)(['reference_number' => 'by hand']);
    ($this->poll)();
    unset($this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['creditnotes'][$creditNote]);
    ($this->refund)();
    ($this->poll)();

    expect(DB::table('azoho_credit_notes')->first())->toMatchObject(['status' => 'deleted_remote', 'state' => 'read', 'task_id' => null])
        ->and(($this->task)()->status)->toBe(AccountantRefunds::WAITING)
        ->and(($this->reviews)())->toBe([Reviews::CREDIT_NOTE_TASK]);
});

it('does not guess between two refunds of the same customer and amount', function () {
    $this->shop->orders['814'] = azohoSimpleOrder(['localId' => '814', 'reference' => 'SK-814']);
    ($this->delivery)()->payment($this->connection->id(), azohoCapture(['814'], ['fact_id' => 'f0c1d2e3-0000-4000-8000-000000000003']));
    ($this->refund)();
    ($this->refund)(azohoRefund(12300, ['fact_id' => 'f0c1d2e3-0000-4000-8000-000000000004', 'allocations' => [['commerce_source' => 'scommerce', 'order_local_id' => '814', 'amount_minor' => 12300]]]));
    ($this->credit)(['reference_number' => 'by hand']);
    ($this->poll)();

    expect(DB::table(AccountantRefunds::TABLE)->pluck('status')->all())->toBe(['waiting', 'waiting'])
        ->and(json_decode(DB::table(Reviews::TABLE)->where('code', Reviews::CREDIT_NOTE_UNMATCHED)->value('details'), true)['why'])->toBe(['ambiguous']);
});

it('opens the task again when its credit note is voided or deleted in Zoho', function () {
    ($this->refund)();
    $creditNote = ($this->credit)([], null);
    ($this->poll)();

    expect(($this->task)()->status)->toBe(AccountantRefunds::DIFFERS);

    ($this->books)()->post("/creditnotes/{$creditNote}/status/void", []);
    ($this->poll)();

    expect(($this->task)())->toMatchObject(['status' => AccountantRefunds::WAITING, 'creditnote_id' => null])->and(($this->reviews)())->toBe([Reviews::CREDIT_NOTE_TASK])
        ->and(DB::table('azoho_credit_notes')->value('state'))->toBe('read');
});

it('links a second credit note for the same refund to nothing while the first holds its task, and to the task once the first is voided', function () {
    ($this->refund)();
    $first = ($this->credit)([], null);
    ($this->poll)();
    $second = ($this->credit)();
    ($this->poll)();
    $linked = DB::table('azoho_credit_notes')->whereNotNull('task_id')->pluck('creditnote_id')->all();

    expect($linked)->toBe([$first])
        ->and(($this->task)())->toMatchObject(['status' => AccountantRefunds::DIFFERS, 'creditnote_id' => $first])
        ->and(json_decode(DB::table(Reviews::TABLE)->where(['code' => Reviews::CREDIT_NOTE_UNMATCHED, 'status' => 'open'])->value('details'), true)['creditnote_id'])->toBe($second);

    ($this->books)()->post("/creditnotes/{$first}/status/void", []);
    ($this->poll)();
    ($this->poll)();

    expect(($this->task)())->toMatchObject(['status' => AccountantRefunds::MATCHED, 'creditnote_id' => $second])
        ->and(DB::table('azoho_credit_notes')->whereNotNull('task_id')->pluck('creditnote_id')->all())->toBe([$second])
        ->and(($this->reviews)())->toBe([]);
});

it('never makes a second credit note after a switch to auto for a refund the accountant has', function () {
    ($this->refund)();
    $outcome = ($this->refund)(null, ['refund' => ['export' => 'auto']]);

    expect($outcome->receipt)->toMatchArray(['skipped' => 'accountant_task', 'task' => (int) ($this->task)()->id])->and(($this->creditNotesSent)())->toBe(0);
});

it('holds a refund in auto mode when a credit note made by hand may be its own', function () {
    ($this->credit)(['reference_number' => 'by hand']);
    ($this->poll)();
    $outcome = ($this->refund)(null, ['refund' => ['export' => 'auto']]);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_CREDITNOTE_SIMILAR'])
        ->and(($this->creditNotesSent)())->toBe(2);
});

it('holds a refund in auto mode when a credit note made by hand is in Zoho, found by the status check or not yet', function (array $o, ?float $refund, bool $poll) {
    ($this->credit)($o, $refund);
    $poll && ($this->poll)();
    $outcome = ($this->refund)(null, ['refund' => ['export' => 'auto']]);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_CREDITNOTE_SIMILAR'])
        ->and(($this->creditNotesSent)())->toBe($refund === null ? 1 : 2);
})->with([
    'same amount by hand' => [['reference_number' => 'by hand'], 123.0, false],
    'the reference of the refund, another amount' => [['line_items' => [['name' => 'Part', 'quantity' => 1, 'rate' => 10]]], null, false],
    'the reference of the refund, another amount, found' => [['line_items' => [['name' => 'Part', 'quantity' => 1, 'rate' => 10]]], null, true],
]);

it('still makes the credit note in auto mode when what Zoho has by hand cannot be the one of the refund', function (Closure $prepare) {
    $prepare->call($this);
    $outcome = ($this->refund)(null, ['refund' => ['export' => 'auto']]);

    expect($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)->and(DB::table('azoho_documents')->where('doc_type', 'credit_note')->count())->toBe(1);
})->with([
    'another amount' => [function () { ($this->credit)(['reference_number' => 'by hand', 'line_items' => [['name' => 'Part', 'quantity' => 1, 'rate' => 10]]], null); }],
    'void' => [function () {
        $id = ($this->credit)(['reference_number' => 'by hand'], null);
        $this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['creditnotes'][$id]['status'] = 'void';
    }],
    'nothing' => [function () {}],
]);

it('makes a second credit note of the same amount for the same customer in auto mode next to aZoho\'s own first one', function () {
    $this->shop->orders['814'] = azohoSimpleOrder(['localId' => '814', 'reference' => 'SK-814']);
    ($this->delivery)()->payment($this->connection->id(), azohoCapture(['814'], ['fact_id' => 'f0c1d2e3-0000-4000-8000-000000000003']));
    $auto = ['refund' => ['export' => 'auto']];
    $first = ($this->refund)(null, $auto);
    $second = ($this->refund)(azohoRefund(12300, ['fact_id' => 'f0c1d2e3-0000-4000-8000-000000000009', 'provider_ref' => 're_demo_9',
        'allocations' => [['commerce_source' => 'scommerce', 'order_local_id' => '814', 'amount_minor' => 12300]]]), $auto);

    expect([$first->kind, $second->kind])->toBe([DeliveryOutcome::SUCCEEDED, DeliveryOutcome::SUCCEEDED])
        ->and(DB::table('azoho_documents')->where('doc_type', 'credit_note')->count())->toBe(2)
        ->and(count(array_unique(array_column(($this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['creditnotes']), 'customer_id'))))->toBe(1);
});

it('holds a refund in auto mode when the Zoho customer of its invoice is not known', function () {
    $ref = DB::table('afina_external_refs')->where('external_id', $this->invoiceId)->first();
    DB::table('afina_external_refs')->where('id', $ref->id)->update(['metadata' => json_encode(['contact_id' => ''] + json_decode($ref->metadata, true))]);
    $outcome = ($this->refund)(null, ['refund' => ['export' => 'auto']]);

    expect([$outcome->kind, $outcome->code])->toBe([DeliveryOutcome::PARKED, 'AZOHO_CREDITNOTE_SIMILAR'])->and(($this->creditNotesSent)())->toBe(0);
});

it('makes no credit note in auto mode when Zoho answers the list of the customer\'s credit notes without a list', function () {
    $this->fake->inject(Fault::invalidJson(), 'GET', '/books/v3/creditnotes');
    $outcome = ($this->refund)(null, ['refund' => ['export' => 'auto']]);

    expect($outcome->kind)->toBe(DeliveryOutcome::RETRY)->and(($this->creditNotesSent)())->toBe(0);
});

it('reads the customer\'s credit notes page by page in auto mode, and holds the refund when there are more than it reads', function (bool $same, int $other, string $kind) {
    $first = ($this->credit)(['reference_number' => 'by hand'] + ($same ? [] : ['line_items' => [['name' => 'Part', 'quantity' => 1, 'rate' => 10]]]), null);

    for ($i = 0; $i < $other; $i++) {
        $this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['creditnotes']["9{$i}"] = ['creditnote_id' => "9{$i}", 'total' => 10.0]
            + $this->fake->record('creditnotes', $first);
    }

    $outcome = ($this->refund)(null, ['refund' => ['export' => 'auto']]);

    expect($outcome->kind)->toBe($kind)->and($outcome->code)->toBe($kind === DeliveryOutcome::PARKED ? 'AZOHO_CREDITNOTE_SIMILAR' : $outcome->code);
})->with([
    // The first one is the oldest, so on the last page.
    'by hand on the third page' => [true, 450, DeliveryOutcome::PARKED],
    'none on three pages' => [false, 450, DeliveryOutcome::SUCCEEDED],
    'more than three pages' => [false, 600, DeliveryOutcome::PARKED],
]);

it('does not look for credit notes while refunds are off', function () {
    ($this->credit)();
    ($this->poll)(['refund' => ['export' => 'off']]);

    expect($this->fake->calls('GET', '/books/v3/creditnotes'))->toBe([])->and(DB::table('azoho_credit_notes')->count())->toBe(0);
});

it('records who approved a reconciliation and why, also one with a difference', function () {
    ($this->refund)();
    ($this->credit)([], 100.0);
    ($this->poll)();
    $accountant = ($this->accountant)();
    $id = (int) ($this->task)()->id;

    expect(fn () => $accountant->approve($id, 7, 'Accountant', ' '))->toThrow(Elcreator\aZoho\Exceptions\ValidationException::class);

    $task = $accountant->approve($id, 7, 'Accountant', 'The rest was paid out in cash, see the bank statement.');

    expect($task)->toMatchObject(['status' => AccountantRefunds::APPROVED, 'approved_by' => 7, 'approved_by_name' => 'Accountant', 'approval_reason' => 'The rest was paid out in cash, see the bank statement.'])
        ->and($task->approved_report)->toBe($task->report)
        ->and(($this->reviews)())->toBe([])
        ->and(fn () => $accountant->approve($id, 7, 'Accountant', 'again'))->toThrow(Elcreator\aZoho\Exceptions\ValidationException::class, 'only once');
});

it('records an approved credit note that differs in aFina\'s documents and tells the order, once', function () {
    $matched = [];
    $accountant = azohoRefunds($this->services, $this->shop, $this->package, onMatched: function (string $source, string $order) use (&$matched) {
        $matched[] = [$source, $order];
    })['accountant'];
    ($this->refund)();
    $creditNote = ($this->credit)([], 100.0);
    ($this->poll)();
    $documents = new DocumentQueries();

    expect(($this->task)()->status)->toBe(AccountantRefunds::DIFFERS)->and($documents->findByExternal('zoho', $this->connection->id(), 'live', $creditNote))->toBeNull();

    $accountant->approve((int) ($this->task)()->id, 7, 'Accountant', 'The rest was paid out in cash.');
    $document = $documents->findByExternal('zoho', $this->connection->id(), 'live', $creditNote);
    $invoice = $documents->findByExternal('zoho', $this->connection->id(), 'live', $this->invoiceId);

    expect($document?->kind)->toBe(LegalDocument::CREDIT_NOTE)
        ->and(array_map(fn ($link) => [$link->type, $link->relation, $link->id], $document->links))
        ->toContain(['document', 'corrects', $invoice->id], ['order', 'order', '813'], ['payment', 'refund', 'a3f0c1d2-0000-4000-8000-000000000001'])
        ->and($matched)->toBe([['scommerce', '813']]);
});

it('still records the approval of a credit note that differs when its connection was removed meanwhile', function () {
    ($this->refund)();
    $creditNote = ($this->credit)([], 100.0);
    ($this->poll)();
    DB::table('afina_connections')->where('id', $this->connection->id())->delete();
    $task = ($this->accountant)()->approve((int) ($this->task)()->id, 7, 'Accountant', 'Checked.');

    expect($task->status)->toBe(AccountantRefunds::APPROVED)
        ->and((new DocumentQueries())->findByExternal('zoho', $this->connection->id(), 'live', $creditNote))->toBeNull();
});

it('does not tell the order again when a person approves a credit note that fits', function () {
    $matched = [];
    $accountant = azohoRefunds($this->services, $this->shop, $this->package, onMatched: function (string $source, string $order) use (&$matched) {
        $matched[] = [$source, $order];
    })['accountant'];
    ($this->refund)();
    ($this->credit)();
    ($this->poll)();
    $accountant->approve((int) ($this->task)()->id, 7, 'Accountant', 'Checked.');

    expect(($this->task)()->status)->toBe(AccountantRefunds::APPROVED)->and($matched)->toBe([]);
});

it('opens an approved task again when its credit note is voided, and keeps who approved it', function () {
    ($this->refund)();
    $creditNote = ($this->credit)([], null);
    ($this->poll)();
    $id = (int) ($this->task)()->id;
    ($this->accountant)()->approve($id, 7, 'Accountant', 'Refunded by bank transfer.');
    ($this->books)()->post("/creditnotes/{$creditNote}/status/void", []);
    ($this->poll)();

    expect(($this->task)())->toMatchObject(['status' => AccountantRefunds::WAITING, 'creditnote_id' => null, 'report' => null, 'approved_by' => 7, 'approval_reason' => 'Refunded by bank transfer.'])
        ->and(($this->reviews)())->toBe([Reviews::CREDIT_NOTE_TASK])
        ->and(DB::table(Reviews::TABLE)->where(['code' => Reviews::CREDIT_NOTE_DIFFERS, 'action' => 'approved'])->value('reason'))->toBe('Refunded by bank transfer.');
});

it('asks again when an approved credit note is changed in Zoho, also with the same differences', function () {
    ($this->refund)();
    $creditNote = ($this->credit)([], null);
    ($this->poll)();
    $id = (int) ($this->task)()->id;
    ($this->accountant)()->approve($id, 7, 'Accountant', 'Refunded by bank transfer.');
    ($this->books)()->post("/creditnotes/{$creditNote}/refunds", ['date' => '2026-12-12', 'refund_mode' => 'creditcard', 'from_account_id' => '9000000000902', 'amount' => 50]);
    $this->fake->advance(60);
    ($this->poll)();
    $task = ($this->task)();

    expect($task)->toMatchObject(['status' => AccountantRefunds::DIFFERS, 'creditnote_id' => $creditNote, 'approved_by' => 7])
        ->and(json_decode($task->report, true)['differences'])->toBe(json_decode($task->approved_report, true)['differences'])
        ->and($task->report)->not->toBe($task->approved_report)
        ->and(($this->reviews)())->toBe([Reviews::CREDIT_NOTE_DIFFERS])
        ->and(($this->accountant)()->approve($id, 8, 'Auditor', 'The rest was paid out in cash.'))->toMatchObject(['status' => AccountantRefunds::APPROVED, 'approved_by' => 8])
        ->and(($this->reviews)())->toBe([]);
});

it('keeps the approval when an approved credit note is read again unchanged', function () {
    ($this->refund)();
    ($this->credit)([], 100.0);
    ($this->poll)();
    ($this->accountant)()->approve((int) ($this->task)()->id, 7, 'Accountant', 'The rest was paid out in cash.');
    DB::table('azoho_credit_notes')->update(['state' => 'due']);
    $result = ($this->poll)();

    expect($result['credit_notes'])->toBe(1)->and(($this->task)()->status)->toBe(AccountantRefunds::APPROVED)->and(($this->reviews)())->toBe([]);
});

it('asks again when a credit note approved as fitting is changed in Zoho to differ', function () {
    ($this->refund)();
    $creditNote = ($this->credit)();
    ($this->poll)();
    ($this->accountant)()->approve((int) ($this->task)()->id, 7, 'Accountant', 'Checked.');
    $org = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID];

    foreach ($org['creditnote_refunds'] as &$refund) {
        $refund['refund_mode'] = 'cash';
    }

    unset($refund);
    $org['creditnotes'][$creditNote]['last_modified_time'] = $this->fake->now()->format('Y-m-d\TH:i:sO');
    $this->fake->advance(60);
    ($this->poll)();

    expect(($this->task)()->status)->toBe(AccountantRefunds::DIFFERS)
        ->and(json_decode(($this->task)()->report, true)['differences'])->toBe(['method'])
        ->and(($this->reviews)())->toBe([Reviews::CREDIT_NOTE_DIFFERS]);
});

it('closes the task as fitting when an approved credit note is changed in Zoho to fit', function () {
    ($this->refund)();
    $creditNote = ($this->credit)([], 100.0);
    ($this->poll)();
    ($this->accountant)()->approve((int) ($this->task)()->id, 7, 'Accountant', 'The rest follows.');
    ($this->books)()->post("/creditnotes/{$creditNote}/refunds", ['date' => '2026-12-12', 'refund_mode' => 'creditcard', 'from_account_id' => '9000000000902', 'amount' => 23]);
    $this->fake->advance(60);
    ($this->poll)();

    expect(($this->task)())->toMatchObject(['status' => AccountantRefunds::MATCHED, 'approved_by' => 7])->and(($this->reviews)())->toBe([]);
});

it('counts what the accountant\'s fitting credit notes gave back towards crediting the whole invoice', function () {
    ($this->refund)();
    ($this->credit)();
    ($this->poll)();
    $refunds = azohoRefunds($this->services, $this->shop, $this->package)['refunds'];

    expect(Decimal::cmp(($this->accountant)()->refundedCredits($this->connection, $this->invoiceId), '123'))->toBe(0)
        ->and($refunds->credited($this->connection, $this->invoiceId, $this->fake->record('invoices', $this->invoiceId)))->toBeTrue();
});
