<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\ConflictException;
use Elcreator\aZoho\Exceptions\InDoubtException;
use Elcreator\aZoho\Exceptions\ValidationException;
use Elcreator\aZoho\Invoices\InvoiceBuilder;
use Elcreator\aZoho\Invoices\InvoiceTrigger;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Elcreator\aZoho\Testing\Fault;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;

const AZOHO_INVOICES = '/books/v3/invoices';

beforeEach(function () {
    azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $this->services = azohoServices($this->fake, azohoHttp($this->fake));
    $this->connection = azohoConnected($this->services, $this->fake);
    azohoInvoiceMappings($this->connection);
    $this->shop = azohoShop([azohoSimpleOrder()]);
    $this->exporter = fn (array $package = []) => azohoInvoices($this->services, $this->shop, $package)['exporter'];
    $this->export = fn (array $package = [], string $trigger = InvoiceTrigger::ON_PAYMENT, $cause = null) => ($this->exporter)($package)
        ->export($this->shop->orders['813'], $this->connection, $trigger, null, $cause);
    $this->change = fn (array $o) => $this->shop->orders['813'] = azohoSimpleOrder($o);
    $this->creates = fn () => array_values(array_filter($this->fake->writes(AZOHO_INVOICES), fn ($call) => $call->method === 'POST'));
    // aZoho has no DELETE scope: someone deletes the invoice in Zoho itself.
    $this->remove = function (string $id) {
        unset($this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'][$id]);
    };
    $this->row = fn () => DB::table('azoho_documents')->first();
    $this->reference = fn () => (new ExternalReferenceRepository())->find(new ReferenceQuery('zoho', 'zoho.books.invoice', 'scommerce.order', '813', $this->connection->id(), 'live'));
    $this->events = fn () => DB::table('afina_events')->where('event_type', 'InvoiceCreated')->get();
});

it('creates the invoice, marks it as sent, records it and announces it', function () {
    $cause = azohoCapture();
    $receipt = ($this->export)([], InvoiceTrigger::ON_PAYMENT, $cause);
    $invoice = $this->fake->record('invoices', $receipt['invoice_id']);
    $operations = DB::table('afina_operations')->where('target', 'like', 'invoice.%')->pluck('class', 'idempotency_key')->all();
    $prefix = 'azoho/' . $this->connection->id();
    $event = ($this->events)()[0];
    $payload = json_decode($event->payload, true);

    expect($receipt)->toBe(['invoice_id' => $receipt['invoice_id'], 'number' => 'INV-000001', 'status' => 'sent', 'total' => '123.00', 'currency' => 'EUR', 'trigger' => 'on_payment', 'adopted' => false, 'order_changed' => false, 'drift' => null])
        ->and($invoice)->toMatchArray(['status' => 'sent', 'reference_number' => 'DEMO-813', 'total' => 123.0])
        ->and($operations)->toEqualCanonicalizing(["{$prefix}/invoice.create/scommerce.order-813" => 'normal_write', "{$prefix}/invoice.mark_sent/scommerce.order-813" => 'financial_write'])
        ->and(($this->reference)()->metadata)->toMatchArray(['trigger' => 'on_payment', 'routed_connection_key' => 'shop-new', 'number' => 'INV-000001', 'reference' => 'DEMO-813', 'contact_id' => $invoice['customer_id']])
        ->and((array) ($this->row)())->toMatchArray(['connection_id' => $this->connection->id(), 'external_ref_id' => ($this->reference)()->id, 'zoho_number' => 'INV-000001', 'status' => 'sent', 'finalized' => 1, 'drift_flag' => 0, 'local_id' => '813'])
        ->and([$event->source, $event->source_entity_type, $event->source_entity_id, $event->correlation_id, $event->causation_id])
            ->toBe(['azoho', 'zoho_books_invoice', $receipt['invoice_id'], $cause->correlation_id, $cause->event_id])
        ->and($payload)->toMatchArray(['invoice_number' => 'INV-000001', 'status' => 'sent', 'total_minor' => 12300, 'balance_minor' => 12300, 'drift_amount_minor' => 0, 'trigger' => 'on_payment',
            'local' => ['type' => 'scommerce.order', 'id' => '813']])
        ->and(json_encode([DB::table('afina_external_refs')->get(), $payload]))->not->toContain('jana');
});

it('shows the invoice in the aFina documents of the order with its Zoho contact', function () {
    $receipt = ($this->export)();
    $documents = (new DocumentQueries())->forOrder('813', 'live', 'scommerce', 'order');

    expect($documents)->toHaveCount(1)
        ->and($documents[0]->number)->toBe('INV-000001')
        ->and($documents[0]->status())->toBe(DocumentStatus::ISSUED)
        ->and($documents[0]->externalId)->toBe($receipt['invoice_id'])
        ->and($documents[0]->totals->total->amount_minor)->toBe(12300)
        ->and($documents[0]->identifiers)->toBe(['zoho_contact_id' => ($this->reference)()->metadata['contact_id']]);
});

it('A3: exporting again sends nothing and announces nothing', function () {
    ($this->export)();
    $this->fake->clearJournal();
    $again = ($this->export)();
    ($this->export)([], InvoiceTrigger::ON_ORDER);

    expect($this->fake->calls())->toBe([])
        ->and($again['number'])->toBe('INV-000001')
        ->and($this->fake->records('invoices'))->toHaveCount(1)
        ->and(($this->events)())->toHaveCount(1)
        ->and(($this->reference)()->metadata['trigger'])->toBe('on_payment');
});

it('A4: adopts the invoice whose answer was lost', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', AZOHO_INVOICES);
    $lost = azohoCatch(fn () => ($this->export)());
    $receipt = ($this->export)();

    expect($lost)->toBeInstanceOf(InDoubtException::class)
        ->and($receipt)->toMatchArray(['adopted' => true, 'number' => 'INV-000001', 'status' => 'sent'])
        ->and(($this->creates)())->toHaveCount(1)
        ->and($this->fake->records('invoices'))->toHaveCount(1)
        ->and(json_decode(($this->events)()[0]->payload, true)['adopted'])->toBeTrue();
});

it('A4: a crash between the answer of Zoho and the commit of it makes no second invoice', function () {
    ($this->export)();
    DB::table('afina_operations')->where('target', 'invoice.create')->update(['state' => 'running', 'result' => null, 'lease_until' => '2020-01-01 00:00:00']);
    DB::table('afina_external_refs')->where('entity_type', 'zoho.books.invoice')->delete();
    DB::table('azoho_documents')->delete();
    DB::table('afina_events')->delete();
    $receipt = ($this->export)();

    expect($receipt)->toMatchArray(['adopted' => true, 'number' => 'INV-000001', 'status' => 'sent'])
        ->and($this->fake->records('invoices'))->toHaveCount(1)
        ->and(($this->events)())->toHaveCount(1);
});

it('A4: a crash before the reference or the row is stored continues from the stored result', function (bool $reference) {
    ($this->export)();
    $reference && DB::table('afina_external_refs')->where('entity_type', 'zoho.books.invoice')->delete();
    DB::table('azoho_documents')->delete();
    $this->fake->clearJournal();
    $receipt = ($this->export)();

    expect($receipt)->toMatchArray(['number' => 'INV-000001', 'status' => 'sent', 'total' => '123.00', 'drift' => null])
        ->and(($this->creates)())->toBe([])
        ->and($this->fake->records('invoices'))->toHaveCount(1);
})->with(['reference and row' => [true], 'row' => [false]]);

it('sends again only after Zoho proved the invoice absent', function () {
    $this->fake->inject(Fault::timeout(), 'POST', AZOHO_INVOICES);
    azohoCatch(fn () => ($this->export)());
    // It may still arrive: a second one now could be one too many.
    $early = azohoCatch(fn () => ($this->export)());
    $sent = count($this->fake->calls('POST', AZOHO_INVOICES));
    $receipt = azohoLater(610, $this->export);

    expect($early)->toBeInstanceOf(InDoubtException::class)
        ->and($sent)->toBe(1)
        ->and($receipt)->toMatchArray(['adopted' => false, 'number' => 'INV-000001'])
        ->and($this->fake->records('invoices'))->toHaveCount(1);
});

it('never picks one of several invoices with the reference, and goes on when one is left', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', AZOHO_INVOICES);
    azohoCatch(fn () => ($this->export)());
    $ours = array_values($this->fake->records('invoices'))[0];
    $client = $this->services['clients']->forConnection($this->connection);
    $extra = $client->post('/invoices', ['customer_id' => $ours['customer_id'], 'reference_number' => 'DEMO-813', 'line_items' => [['name' => 'By hand', 'rate' => 1]]])->json('invoice.invoice_id');
    $e = azohoCatch(fn () => ($this->export)());
    ($this->remove)($extra);
    $receipt = ($this->export)();

    expect($e)->toBeInstanceOf(ConflictException::class)
        ->and($e->errorCode)->toBe(ConflictException::AMBIGUOUS)
        ->and($e->context['candidates'])->toEqualCanonicalizing([$ours['invoice_id'], $extra])
        ->and($receipt['invoice_id'])->toBe($ours['invoice_id']);
});

it('tells its own invoice by the dedupe field from one made by hand with the same reference', function () {
    $package = ['dedupe' => ['custom_field_api_name' => 'cf_key']];
    $this->fake->inject(Fault::timeout(), 'POST', AZOHO_INVOICES);
    azohoCatch(fn () => ($this->export)($package));
    $contact = array_values($this->fake->records('contacts'))[0]['contact_id'];
    $byHand = $this->services['clients']->forConnection($this->connection)
        ->post('/invoices', ['customer_id' => $contact, 'reference_number' => 'DEMO-813', 'line_items' => [['name' => 'By hand', 'rate' => 1]]])->json('invoice.invoice_id');
    $receipt = azohoLater(610, fn () => ($this->export)($package));

    expect($receipt['invoice_id'])->not->toBe($byHand)
        ->and($receipt['adopted'])->toBeFalse()
        ->and($this->fake->records('invoices'))->toHaveCount(2);
});

it('exports an order corrected after Zoho refused it', function () {
    azohoUnmap(MappingDomains::ACCOUNT, 'shipping', $this->connection->id());
    azohoMapping(MappingDomains::ACCOUNT, 'shipping', '404', $this->connection->id());
    $refused = azohoCatch(fn () => ($this->export)());
    $this->shop->orders['813'] = azohoOrder(['lines' => [azohoLine()], 'total' => new Money(10000, 'EUR')]);

    expect($refused)->toBeInstanceOf(AZohoException::class)
        ->and($this->fake->records('invoices'))->toBe([])
        ->and(($this->export)())->toMatchArray(['total' => '100.00', 'status' => 'sent']);
});

it('announces an invoice whose ids and numbers look like a card number', function () {
    $this->shop->orders['813'] = azohoSimpleOrder(['reference' => '4111111111111111']);

    // One Zoho id in ten passes the card check, so ten invoices meet it.
    foreach (range(820, 829) as $id) {
        $this->shop->orders[(string) $id] = azohoSimpleOrder(['localId' => (string) $id, 'reference' => 'DEMO-' . $id]);
        ($this->exporter)()->export($this->shop->orders[(string) $id], $this->connection, InvoiceTrigger::ON_PAYMENT);
    }
    ($this->export)();
    $events = ($this->events)();

    expect($events)->toHaveCount(11)
        ->and($events->pluck('source_entity_id')->filter(fn ($id) => Elcreator\aFina\Minimisation\PanScanner::hasPan($id))->count())->toBeGreaterThan(0)
        ->and(json_decode($events->last()->payload, true)['reference_number'])->toBeNull();
});

it('names a number Zoho already has', function () {
    $package = ['invoice' => ['numbering' => 'evo']];
    ($this->export)($package);
    $this->shop->orders['814'] = azohoSimpleOrder(['localId' => '814']);
    $e = azohoCatch(fn () => ($this->exporter)($package)->export($this->shop->orders['814'], $this->connection, InvoiceTrigger::ON_PAYMENT));

    expect(array_values($this->fake->records('invoices'))[0]['invoice_number'])->toBe('DEMO-813')
        ->and($e)->toBeInstanceOf(ConflictException::class)
        ->and($e->errorCode)->toBe(ConflictException::DUPLICATE_NUMBER);
});

it('keeps a manual invoice and one for the accountant a draft', function (array $package, string $trigger) {
    $receipt = ($this->export)($package, $trigger);

    expect($receipt['status'])->toBe('draft')
        ->and((int) ($this->row)()->finalized)->toBe(0)
        ->and($this->fake->writes('/books/v3/invoices/*/status/sent'))->toBe([])
        ->and((new DocumentQueries())->forOrder('813', 'live', 'scommerce', 'order')[0]->status())->toBe(DocumentStatus::DRAFT)
        ->and(($this->events)())->toHaveCount(1);
})->with([
    [[], InvoiceTrigger::MANUAL],
    [['invoice' => ['create_as_draft_only' => true]], InvoiceTrigger::ON_PAYMENT],
    [['invoice' => ['mark_sent' => false]], InvoiceTrigger::ON_PAYMENT],
]);

it('emails the invoice instead of marking it when asked', function () {
    $receipt = ($this->export)(['invoice' => ['send_email' => true]]);
    $mail = $this->fake->writes('/books/v3/invoices/*/email');

    expect($receipt['status'])->toBe('sent')
        ->and($mail)->toHaveCount(1)
        ->and($mail[0]->body)->toBe(['to_mail_ids' => ['jana@example.test']])
        ->and($this->fake->writes('/books/v3/invoices/*/status/sent'))->toBe([]);
});

it('does not email twice when the answer was lost', function () {
    $package = ['invoice' => ['send_email' => true]];
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/invoices/*/email');
    azohoCatch(fn () => ($this->export)($package));
    $receipt = ($this->export)($package);

    expect($receipt['status'])->toBe('sent')
        ->and($this->fake->writes('/books/v3/invoices/*/email'))->toHaveCount(1)
        ->and(($this->events)())->toHaveCount(1);
});

it('leaves an invoice whose Zoho total differs from the order a flagged draft', function () {
    // Zoho adds something aZoho did not send, e.g. a charge of the organization.
    $events = new Illuminate\Events\Dispatcher(new Illuminate\Container\Container());
    $events->listen(Elcreator\aZoho\Invoices\InvoiceBuilder::PAYLOAD_EVENT, function (array &$payload) {
        $payload['line_items'][] = ['name' => 'Packaging', 'quantity' => 1, 'rate' => 2.5];
    });
    $receipt = azohoInvoices($this->services, $this->shop, [], $events)['exporter']->export($this->shop->orders['813'], $this->connection, InvoiceTrigger::ON_PAYMENT);

    expect($receipt)->toMatchArray(['status' => 'draft', 'total' => '125.50', 'drift' => '2.50'])
        ->and((int) ($this->row)()->drift_flag)->toBe(1)
        ->and(json_decode(($this->events)()[0]->payload, true)['drift_amount_minor'])->toBe(250);
});

it('never exports a deleted, cancelled or failed order', function (array $o) {
    ($this->change)($o);

    expect(($this->export)())->toBe(['skipped' => 'azoho.order.not_exportable', 'order' => '813'])
        ->and($this->fake->calls())->toBe([]);
})->with([[['status' => 0]], [['status' => 9]], [['status' => 13]], [['deleted' => true]]]);

it('updates a draft from the changed order, also back to an earlier state', function () {
    ($this->export)([], InvoiceTrigger::MANUAL);
    $exporter = ($this->exporter)();
    $more = ['lines' => [azohoLine(['quantity' => '2', 'lineTotal' => new Money(20000, 'EUR')])], 'total' => new Money(22300, 'EUR')];
    $totals = [];

    foreach ([$more, [], $more] as $o) {
        $exporter->orderChanged(($this->change)($o), $this->connection);
        $totals[] = array_values($this->fake->records('invoices'))[0]['total'];
    }

    expect($totals)->toBe([223.0, 123.0, 223.0])
        ->and(array_values($this->fake->records('invoices'))[0]['invoice_number'])->toBe('INV-000001')
        ->and(($this->reference)()->metadata['revision'])->toBe(3)
        ->and((float) ($this->row)()->total)->toBe(223.0)
        ->and($exporter->orderChanged($this->shop->orders['813'], $this->connection))->toBe(['skipped' => 'unchanged', 'order' => '813']);
});

it('never rewrites a finalized invoice, flags it and takes the flag back', function () {
    ($this->export)();
    $exporter = ($this->exporter)();
    $this->fake->clearJournal();
    $receipt = $exporter->orderChanged(($this->change)(['total' => new Money(11300, 'EUR'), 'shipping' => ['cost' => '13.00']]), $this->connection);
    $flagged = ($this->row)();
    $exporter->orderChanged(($this->change)([]), $this->connection);

    expect($receipt['drift'])->toBe('10.00')
        ->and([(int) $flagged->drift_flag, $flagged->drift_note])->toBe([1, 'order_changed'])
        ->and([(int) ($this->row)()->drift_flag, ($this->row)()->drift_note])->toBe([0, null])
        ->and($this->fake->calls())->toBe([]);
});

it('does not rewrite a draft whose total was changed in Zoho, until it is the one of the order again', function () {
    $export = ($this->exporter)();
    $id = $export->export(azohoSimpleOrder(), $this->connection, InvoiceTrigger::MANUAL)['invoice_id'];
    $invoices = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'];
    $zoho = function (float $total) use (&$invoices, $id): void {
        $invoices[$id] = ['total' => $total, 'balance' => $total] + $invoices[$id];
    };
    $changed = fn (string $reference) => azohoSimpleOrder(['reference' => $reference]);
    $zoho(100.0);

    foreach (['DEMO-813-A', 'DEMO-813-B'] as $reference) {
        expect($export->orderChanged($changed($reference), $this->connection))->toMatchArray(['status' => 'draft', 'total' => '100.00', 'drift' => '-23.00'])
            ->and($invoices[$id]['reference_number'])->toBe('DEMO-813')
            ->and(($this->row)()->drift_note)->toBe('edited_in_zoho');
    }

    $zoho(123.0);

    expect($export->orderChanged($changed('DEMO-813-B'), $this->connection))->toMatchArray(['status' => 'draft', 'drift' => null])
        ->and($invoices[$id]['reference_number'])->toBe('DEMO-813-B');
});

it('looks at an edited draft again on the next export, and sends it once its total is right', function (Closure $meanwhile, array $expected) {
    $draft = ($this->exporter)(['invoice' => ['create_as_draft_only' => true]]);
    $id = $draft->export(azohoSimpleOrder(), $this->connection, InvoiceTrigger::ON_PAYMENT)['invoice_id'];
    $invoices = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'];
    $invoices[$id] = ['total' => 100.0, 'balance' => 100.0] + $invoices[$id];
    $export = ($this->exporter)();
    expect($export->export(azohoSimpleOrder(), $this->connection, InvoiceTrigger::ON_PAYMENT))->toMatchArray(['status' => 'draft', 'drift' => '-23.00']);

    $meanwhile($invoices, $id);
    expect($export->export(azohoSimpleOrder(), $this->connection, InvoiceTrigger::ON_PAYMENT))->toMatchArray($expected);
})->with([
    'corrected' => [function (array &$invoices, string $id) { $invoices[$id] = ['total' => 123.0, 'balance' => 123.0] + $invoices[$id]; }, ['status' => 'sent', 'drift' => null]],
    'left' => [fn () => null, ['status' => 'draft', 'drift' => '-23.00']],
    'sent by hand' => [function (array &$invoices, string $id) { $invoices[$id]['status'] = 'sent'; }, ['status' => 'sent', 'drift' => '-23.00']],
    'deleted' => [function (array &$invoices, string $id) { unset($invoices[$id]); }, ['status' => 'deleted_remote']],
]);

it('does not rewrite a draft the accountant sent or deleted in Zoho meanwhile', function (string $action, string $status) {
    $id = ($this->export)([], InvoiceTrigger::MANUAL)['invoice_id'];
    $action === 'send' ? $this->services['clients']->forConnection($this->connection)->post("/invoices/{$id}/status/sent") : ($this->remove)($id);
    ($this->exporter)()->orderChanged(($this->change)(['reference' => 'DEMO-813-B']), $this->connection);

    expect((array) ($this->row)())->toMatchArray(['status' => $status, 'finalized' => 1, 'drift_flag' => 1])
        ->and(array_filter($this->fake->writes('/books/v3/invoices/*'), fn ($call) => $call->method === 'PUT'))->toBe([]);
})->with([['send', 'sent'], ['delete', 'deleted_remote']]);

it('follows an order whose language, site, contact or delivery country changed', function (array $o) {
    ($this->export)();
    $receipt = ($this->exporter)()->orderChanged(($this->change)($o), $this->connection);

    expect($receipt)->toMatchArray(['status' => 'sent', 'order_changed' => true])
        ->and(($this->row)()->drift_note)->toBe('order_changed');
})->with([
    'language' => [['lang' => 'cs']],
    'site' => [['domain' => 'other.example.test']],
    'contact' => [['contact' => ['name' => 'Someone Else']]],
    'delivery country' => [['shipping' => ['cost' => '23.00', 'country' => 'CZ']]],
]);

it('shows in the aFina documents what the accountant did with the draft in Zoho', function (string $action, string $lifecycle) {
    $id = ($this->export)([], InvoiceTrigger::MANUAL)['invoice_id'];
    $status = fn () => (new DocumentQueries())->forOrder('813', 'live', 'scommerce', 'order')[0]->status();
    $before = $status();
    $this->services['clients']->forConnection($this->connection)->post("/invoices/{$id}/status/{$action}");
    $order = ($this->change)(['reference' => 'DEMO-813-B']);
    ($this->exporter)()->orderChanged($order, $this->connection);
    ($this->exporter)()->orderChanged($order, $this->connection);
    ($this->export)();

    expect([$before, $status()])->toBe([DocumentStatus::DRAFT, $lifecycle]);
})->with([['sent', DocumentStatus::ISSUED], ['void', DocumentStatus::CANCELLED]]);

it('ignores payment and status changes of the order', function () {
    ($this->export)();
    $this->fake->clearJournal();

    expect(($this->exporter)()->orderChanged(($this->change)(['status' => 6, 'paymentStatus' => 3, 'updatedAt' => '2026-12-11T10:00:00Z']), $this->connection))->toBe(['skipped' => 'unchanged', 'order' => '813'])
        ->and((int) ($this->row)()->drift_flag)->toBe(0)
        ->and($this->fake->calls())->toBe([]);
});

it('catches an order changed while its invoice was being created', function () {
    $exported = $this->shop->orders['813'];
    ($this->change)(['lines' => [azohoLine(['quantity' => '2', 'lineTotal' => new Money(20000, 'EUR')])], 'total' => new Money(22300, 'EUR')]);
    $receipt = ($this->exporter)()->export($exported, $this->connection, InvoiceTrigger::MANUAL);

    expect($receipt['total'])->toBe('223.00')
        ->and(array_values($this->fake->records('invoices'))[0]['total'])->toBe(223.0);
});

it('A4: finds the invoice of a lost answer after the order got another customer and reference', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', AZOHO_INVOICES);
    azohoCatch(fn () => ($this->export)());
    $sent = array_values($this->fake->records('invoices'))[0];

    ($this->change)(['reference' => 'DEMO-813-B', 'customerId' => '16', 'customer' => ['type' => 'person', 'name' => 'Peter Novák', 'email' => 'peter@example.test']]);
    $receipt = ($this->export)();
    $invoices = $this->fake->records('invoices');

    expect($invoices)->toHaveCount(1)
        ->and($receipt)->toMatchArray(['invoice_id' => $sent['invoice_id'], 'adopted' => true, 'status' => 'sent', 'drift' => null])
        // The adopted draft follows the changed order before it is finalized.
        ->and($invoices[0]['reference_number'])->toBe('DEMO-813-B')
        ->and($invoices[0]['customer_id'])->not->toBe($sent['customer_id'])
        ->and(($this->reference)()->metadata['contact_id'])->toBe($invoices[0]['customer_id']);
});

it('does not finalize a draft of an order cancelled while it was being created', function () {
    // The first read is right before the create, the second right after it.
    $this->shop->onRead = fn ($shop) => $shop->reads !== 2 ?: ($this->change)(['status' => 9]);
    $receipt = ($this->exporter)()->export($this->shop->orders['813'], $this->connection, InvoiceTrigger::ON_PAYMENT);

    expect($receipt['status'])->toBe('draft')
        ->and(($this->events)())->toHaveCount(1);
});

it('flags instead of finalizing a draft it may not rewrite after the order changed', function () {
    $exported = $this->shop->orders['813'];
    ($this->change)(['total' => new Money(11300, 'EUR'), 'shipping' => ['cost' => '13.00']]);
    $receipt = ($this->exporter)(['policy' => ['update_draft' => false]])->export($exported, $this->connection, InvoiceTrigger::ON_PAYMENT);

    expect($receipt)->toMatchArray(['status' => 'draft', 'drift' => '10.00'])
        ->and(($this->row)()->drift_note)->toBe('order_changed')
        ->and(($this->events)())->toHaveCount(1);
});

it('keeps the status Zoho reports after a lost answer to marking it as sent', function () {
    $this->fake->inject(Fault::timeout(), 'POST', '/books/v3/invoices/*/status/sent');
    azohoCatch(fn () => ($this->export)());
    $id = ($this->row)()->zoho_id;
    $this->services['clients']->forConnection($this->connection)->post("/invoices/{$id}/status/void");

    expect(($this->export)()['status'])->toBe('void')
        ->and($this->fake->writes('/books/v3/invoices/*/status/sent'))->toBe([]);
});

it('moves a draft to the contact of another customer with the same details', function () {
    ($this->export)([], InvoiceTrigger::MANUAL);
    $before = $this->fake->records('invoices')[0]['customer_id'];
    ($this->exporter)(['contacts' => ['dedupe_by_email' => false]])->orderChanged(($this->change)(['customerId' => '16']), $this->connection);

    expect($this->fake->records('invoices')[0]['customer_id'])->not->toBe($before);
});

it('reports amounts with the decimals of the currency', function () {
    $receipt = ($this->export)();
    DB::table('azoho_documents')->update(['currency' => 'KWD', 'total' => '1.234']);

    expect($receipt['total'])->toBe('123.00')
        ->and(($this->export)()['total'])->toBe('1.234');
});

it('flags an invoice finalized in Zoho before the lost answer to a draft update was known', function () {
    ($this->export)([], InvoiceTrigger::MANUAL);
    $hash = ($this->reference)()->metadata['order_hash'];
    $id = ($this->row)()->zoho_id;
    $order = ($this->change)(['total' => new Money(11300, 'EUR'), 'shipping' => ['cost' => '13.00']]);
    $this->fake->inject(Fault::timeout(), 'PUT', '/books/v3/invoices/*');
    azohoCatch(fn () => ($this->exporter)()->orderChanged($order, $this->connection));
    // The accountant finalizes it after aZoho read a draft and before it recovers the update.
    $events = new Dispatcher();
    $payloads = 0;
    // The first one is only compared with the draft.
    $events->listen(InvoiceBuilder::PAYLOAD_EVENT, function () use (&$payloads, $id) {
        ++$payloads !== 2 || $this->services['clients']->forConnection($this->connection)->post("/invoices/{$id}/status/sent");
    });
    ['exporter' => $exporter] = azohoInvoices($this->services, $this->shop, [], $events);
    $receipt = $exporter->orderChanged($order, $this->connection);

    expect($this->fake->writes('/books/v3/invoices/*/status/sent'))->toHaveCount(1)
        ->and($receipt)->toMatchArray(['status' => 'sent', 'order_changed' => true, 'drift' => '10.00'])
        ->and(($this->reference)()->metadata['order_hash'])->toBe($hash);
});

it('A4: records the invoice of a lost answer although the order cannot be invoiced any more', function () {
    $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', AZOHO_INVOICES);
    azohoCatch(fn () => ($this->export)());
    ($this->change)(['total' => new Money(1, 'EUR')]);
    $e = azohoCatch(fn () => ($this->export)());

    expect($e->errorCode)->toBe(ValidationException::COST_MISMATCH)
        ->and($this->fake->records('invoices'))->toHaveCount(1)
        ->and(($this->reference)()->externalId)->toBe($this->fake->records('invoices')[0]['invoice_id'])
        ->and(($this->row)())->toMatchObject(['status' => 'draft']);
});

it('sends nothing for an order that became wrong after a create that never arrived', function () {
    $this->fake->inject(Fault::timeout(), 'POST', AZOHO_INVOICES);
    azohoCatch(fn () => ($this->export)());
    $order = $this->shop->orders['813'];
    ($this->change)(['total' => new Money(1, 'EUR')]);
    $e = azohoLater(610, fn () => azohoCatch(fn () => ($this->export)()));
    $none = $this->fake->records('invoices');
    $this->shop->orders['813'] = $order;

    expect($e->errorCode)->toBe(ValidationException::COST_MISMATCH)
        ->and($none)->toBe([])
        ->and(($this->export)())->toMatchArray(['number' => 'INV-000001', 'status' => 'sent']);
});

it('still flags a change of the order the draft did not get, once the draft was sent by hand and paid', function () {
    $export = azohoInvoices($this->services, $shop = azohoShop([azohoSimpleOrder()]), $package = ['policy' => ['update_draft' => false]])['exporter'];
    $id = $export->export($shop->orders['813'], $this->connection, InvoiceTrigger::MANUAL)['invoice_id'];
    $shop->orders['813'] = $changed = azohoSimpleOrder(['lines' => [azohoLine(['name' => 'Other'])]]);
    $export->orderChanged($changed, $this->connection);
    $invoices = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'];
    $invoices[$id]['status'] = 'sent';

    expect($export->opensForPayment($changed, $this->connection))->toBeFalse()
        ->and((array) ($this->row)())->toMatchArray(['status' => 'sent', 'drift_flag' => 1, 'drift_note' => 'order_changed']);
    // Until the order is again as it was invoiced.
    $export->orderChanged(azohoSimpleOrder(), $this->connection);
    expect((int) ($this->row)()->drift_flag)->toBe(0);
});

it('looks at the draft in Zoho before it finalizes it', function (string $change, string $status, ?string $drift) {
    ($this->export)(['invoice' => ['create_as_draft_only' => true]]);
    $id = ($this->row)()->zoho_id;
    $client = $this->services['clients']->forConnection($this->connection);
    match ($change) {
        'deleted' => ($this->remove)($id),
        'edited' => $client->put("/invoices/{$id}", ['line_items' => [['name' => 'By hand', 'quantity' => 1, 'rate' => 100]]]),
        'sent' => $client->post("/invoices/{$id}/status/sent"),
    };
    $this->fake->clearJournal();
    $receipt = ($this->export)();

    expect($receipt)->toMatchArray(['status' => $status, 'drift' => $drift])
        ->and($this->fake->writes('/books/v3/invoices/*/status/sent'))->toBe([]);
})->with([
    'deleted' => ['deleted', 'deleted_remote', null],
    'edited' => ['edited', 'draft', '-23.00'],
    'sent' => ['sent', 'sent', null],
]);

it('repeats a draft update that stopped before its reference was moved', function () {
    ($this->export)([], InvoiceTrigger::MANUAL);
    $before = json_encode(($this->reference)()->metadata);
    $order = ($this->change)(['total' => new Money(11300, 'EUR'), 'shipping' => ['cost' => '13.00']]);
    ($this->exporter)()->orderChanged($order, $this->connection);
    $row = ($this->row)();
    DB::table('afina_external_refs')->where('entity_type', 'zoho.books.invoice')->update(['metadata' => $before]);
    $this->fake->clearJournal();
    $receipt = ($this->exporter)()->orderChanged($order, $this->connection);

    expect($row->local_total)->toEqual(113)
        ->and($receipt)->toMatchArray(['total' => '113.00', 'drift' => null, 'order_changed' => false])
        ->and($this->fake->writes('/books/v3/invoices/*'))->toBe([]);
});
