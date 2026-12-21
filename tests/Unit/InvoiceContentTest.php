<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Reconciliation\Observation;
use Elcreator\aFina\Reconciliation\ObserveResult;
use Elcreator\aFina\Reconciliation\Reconciliation;
use Elcreator\aFina\Reconciliation\ReconciliationPoller;
use Elcreator\aFina\Reconciliation\ReconciliationQueries;
use Elcreator\aFina\Reconciliation\ReconciliationRecord;
use Elcreator\aFina\Reconciliation\ReconciliationSources;
use Elcreator\aFina\Reconciliation\ScanRequest;
use Elcreator\aFina\Reconciliation\Unavailable;
use Elcreator\aZoho\Differences\InvoiceFields;
use Elcreator\aZoho\Differences\InvoiceLedger;
use Elcreator\aZoho\Differences\ZohoReconciliationSource;
use Elcreator\aZoho\Exceptions\PolicyException;
use Elcreator\aZoho\Exceptions\TransientException;
use Elcreator\aZoho\Invoices\InvoiceCanceller;
use Elcreator\aZoho\Sync\StatusPoller;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Elcreator\aZoho\Testing\Fault;
use Illuminate\Support\Facades\DB;

const CONTENT_TAX = '9000000000111';

beforeEach(function () {
    $this->app = azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $this->http = azohoHttp($this->fake);
    $this->services = azohoServices($this->fake, $this->http);
    $this->connection = azohoConnected($this->services, $this->fake);
    azohoInvoiceMappings($this->connection);
    $this->package = [];
    // 100.00 and 20.00 of VAT.
    $this->order = fn (array $change = []) => azohoOrder($change + ['lines' => [azohoLine(['unitPrice' => new Money(12000, 'EUR'), 'lineTotal' => new Money(12000, 'EUR')])],
        'total' => new Money(12000, 'EUR'), 'shipping' => []]);
    $this->shop = azohoShop([($this->order)()]);
    $this->invoices = fn (): array => azohoInvoices($this->services, $this->shop, $this->package);
    $this->export = fn (string $id = '813'): string => ($this->invoices)()['exporter']->export($this->shop->orders[$id], $this->connection, 'on_order')['invoice_id'];
    // An invoice that is still to be sent, which another export does.
    $this->draft = function (): string {
        $this->package = ['invoice' => ['create_as_draft_only' => true]];
        $id = ($this->export)();
        $this->package = [];

        return $id;
    };
    $this->poll = function (): array {
        $this->fake->advance(600);
        $result = azohoPoller($this->services, $this->shop, $this->package)->poll(azohoConnections()->get($this->connection->id()));
        $this->fake->advance(600);

        return $result;
    };
    $this->remote = fn (): array => array_values($this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'])[0];
    // Somebody edits the invoice in Zoho Books. A null takes the field out of the answer.
    $this->edit = function (array $values, array $line = []): void {
        $this->fake->advance(60);
        $invoices = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'];
        $id = array_key_first($invoices);
        $line === [] || $values['line_items'] = [array_filter($line + $invoices[$id]['line_items'][0], static fn (mixed $value) => $value !== null)] + $invoices[$id]['line_items'];
        $invoices[$id] = array_filter($values + ['last_modified_time' => $this->fake->now()->format('Y-m-d\TH:i:sO')] + $invoices[$id], static fn (mixed $value) => $value !== null);
    };
    // 120.00 without VAT instead of 100.00 and 20.00 of VAT.
    $this->taxed = fn () => ($this->edit)(['tax_total' => 0.0, 'taxes' => []], ['tax_id' => '', 'tax_name' => '', 'tax_percentage' => 0.0]);
    $this->queries = new ReconciliationQueries();
    $this->record = fn (): ?ReconciliationRecord => $this->queries->find(InvoiceLedger::identity($this->connection, (string) ($this->remote)()['invoice_id']));
    $this->fields = fn (): array => ($this->invoices)()['ledger']->asked($this->connection, [(string) ($this->remote)()['invoice_id']])[($this->remote)()['invoice_id']] ?? [];
    $this->decide = fn (bool $settles = true): ReconciliationRecord => azohoReconciliation()->decide(($this->record)()->id, ($this->record)()->revision, InvoiceFields::schema(),
        $settles ? Reconciliation::ACCEPT : 'escalate', 'manager:7', 'Agreed by phone', $settles);
    $this->change = function (array $order): DeliveryOutcome {
        $this->fake->advance(60);
        $this->shop->orders['813'] = ($this->order)($order + ['revision' => 2]);

        return azohoDelivery($this->services, $this->shop)->order($this->connection->id(), azohoOrderEvent());
    };
    $this->source = fn (): ZohoReconciliationSource => new ZohoReconciliationSource(fn () => ($this->invoices)()['ledger'], $this->services['clients'], azohoConnections());
    // The button "Read both again" of aFina.
    $this->recheck = function (): ObserveResult {
        $sources = new ReconciliationSources();
        $sources->add(($this->source)());

        return (new ReconciliationPoller(azohoReconciliation(), $this->queries, new CheckpointRepository(), $sources))->recheck(($this->record)()->identity);
    };
    $this->clean = function (): void { $this->fake->advance(60); $this->fake->clearJournal(); };
});

describe('an equal total with another tax', function () {
    it('agrees on the invoice as Zoho created it, and finds nothing in what nobody changed', function () {
        ($this->export)();
        $agreed = $this->queries->history(($this->record)()->id);
        ($this->poll)();

        expect($agreed[0]['event'])->toBe('agreed')
            ->and(($this->remote)()['status'])->toBe('sent')
            ->and(($this->record)())->toMatchObject(['reviewCode' => null])
            ->and(($this->record)()->local->toArray())->toMatchArray(['entity_type' => 'order', 'entity_id' => '813']);
    });

    it('asks a person once about an issued invoice, tells the fields, and writes nothing', function () {
        ($this->export)();
        ($this->poll)();
        ($this->taxed)();
        ($this->clean)();
        $result = ($this->poll)();
        $first = ($this->record)();
        $shown = $this->queries->shown($first->id, InvoiceFields::schema());
        ($this->poll)();

        expect($result)->toMatchArray(['changed' => 0, 'reread' => 1, 'stopped' => null])
            ->and(($this->remote)()['total'])->toEqual(120)
            // The totals agree, so this is nothing the order list would show by them.
            ->and((int) DB::table('azoho_documents')->value('drift_flag'))->toBe(0)
            ->and($first->reviewCode)->toBe(Reconciliation::EXTERNAL_CHANGE)
            ->and(($this->fields)())->toBe(['lines', 'line_details', 'accounts'])
            ->and($shown['lines']['agreed_external'])->toContain(CONTENT_TAX)
            ->and($shown['lines']['external'])->not->toContain(CONTENT_TAX)
            ->and(DB::table(ReconciliationQueries::REVIEWS)->count())->toBe(1)
            ->and($this->fake->writes())->toBe([]);
    });

    it('does not send, rewrite or void it', function (string $write) {
        ($this->draft)();
        ($this->taxed)();
        ($this->clean)();

        if ($write === 'send') {
            ($this->export)();
        } elseif ($write === 'rewrite') {
            expect(($this->change)(['lines' => [azohoLine(['name' => 'Other', 'unitPrice' => new Money(12000, 'EUR'), 'lineTotal' => new Money(12000, 'EUR')])]])->kind)->toBe(DeliveryOutcome::SUCCEEDED);
        } else {
            $this->shop->orders['813'] = ($this->order)(['status' => InvoiceCanceller::CANCELLED, 'revision' => 2]);
            $event = azohoOrderEvent();
            DB::table('afina_source_journal')->insert(['source' => 'scommerce', 'environment' => 'live', 'aggregate_key' => 'order:813', 'revision' => 1, 'mutation_key' => 'scommerce:live:order:813:1',
                'event_id' => $event->event_id, 'fingerprint' => 'f1', 'before' => json_encode(['status' => 3]), 'after' => json_encode(['status' => InvoiceCanceller::CANCELLED])]);
            $outcome = azohoDelivery($this->services, $this->shop)->order($this->connection->id(), $event);
            expect($outcome->kind)->toBe(DeliveryOutcome::PARKED)->and($outcome->code)->toBe(strtoupper(strtr(PolicyException::CANCEL_CHANGED, '.', '_')));
        }

        expect($this->fake->writes())->toBe([])
            ->and(($this->remote)())->toMatchArray(['status' => 'draft', 'total' => 120])
            ->and(($this->remote)()['line_items'][0])->toMatchArray(['tax_id' => '', 'name' => 'Water filter RO 500'])
            ->and(($this->record)()->reviewCode)->not->toBeNull();
    })->with(['send', 'rewrite', 'void']);

    it('does not email it either', function () {
        ($this->draft)();
        $this->package = ['invoice' => ['send_email' => true]];
        ($this->taxed)();
        ($this->clean)();
        ($this->export)();

        expect($this->fake->writes())->toBe([])->and(($this->record)()->reviewCode)->toBe(Reconciliation::EXTERNAL_CHANGE);
    });

    it('goes on by itself once the invoice was repaired in Zoho', function () {
        ($this->draft)();
        $before = ($this->remote)();
        ($this->taxed)();
        ($this->export)();
        $open = ($this->record)()->reviewCode;
        ($this->edit)(array_diff_key($before, ['last_modified_time' => 1]));
        $result = ($this->recheck)();
        ($this->clean)();
        ($this->export)();

        expect($open)->toBe(Reconciliation::EXTERNAL_CHANGE)
            ->and($result->record->reviewCode)->toBeNull()
            ->and(($this->remote)()['status'])->toBe('sent')
            ->and(array_map(fn ($call) => $call->method, $this->fake->writes()))->toBe(['POST']);
    });

    it('asks about an invoice Zoho wrote with another tax than it was sent', function () {
        $this->http->globalResponseMiddleware(function ($response) {
            $body = json_decode((string) $response->getBody(), true);

            if (!isset($body['invoice'])) {
                return $response;
            }

            $body['invoice']['line_items'][0]['tax_id'] = '9000000000112';

            return $response->withBody(GuzzleHttp\Psr7\Utils::streamFor(json_encode($body)));
        });
        ($this->export)();

        expect(($this->record)()->reviewCode)->toBe(Reconciliation::NO_BASELINE)->and(($this->fields)())->toContain('lines')
            ->and(($this->remote)()['status'])->toBe('draft')
            ->and($this->fake->calls('POST', '/books/v3/invoices/*'))->toBe([]);
    });
});

describe('what is a change', function () {
    it('finds an edit that leaves the total as it was', function (array $invoice, array $line, array $fields) {
        ($this->export)();
        ($this->poll)();
        ($this->edit)($invoice, $line);
        ($this->clean)();
        ($this->poll)();

        expect(($this->record)()->reviewCode)->toBe(Reconciliation::EXTERNAL_CHANGE)
            ->and(($this->fields)())->toBe($fields)
            ->and($this->fake->writes())->toBe([]);
    })->with([
        'customer' => [['customer_id' => '9000000009999'], [], ['customer']],
        'reference' => [['reference_number' => 'OTHER'], [], ['reference']],
        'date' => [['date' => '2026-11-30'], [], ['date']],
        'due date' => [['due_date' => '2027-01-31'], [], ['due_date']],
        'currency' => [['currency_code' => 'CZK'], [], ['currency']],
        'exchange rate' => [['exchange_rate' => 1.1], [], ['exchange_rate']],
        'tax inclusive' => [['is_inclusive_tax' => false], [], ['tax_inclusive']],
        // The other rows of a line tell the whole line.
        'item' => [[], ['item_id' => '4600000000001'], ['lines', 'line_details', 'accounts']],
        'quantity and rate' => [[], ['quantity' => 2, 'rate' => 60.0], ['lines', 'line_details', 'accounts']],
        'rate of the same tax' => [[], ['tax_percentage' => 20.0], ['line_details', 'accounts']],
        'shipping against an adjustment' => [['shipping_charge' => 5.0, 'adjustment' => -5.0], [], ['shipping', 'adjustment']],
    ]);

    it('finds a change of what aZoho never sends, once it is known', function (array $before, array $after, string $field) {
        ($this->export)();
        [$inInvoice, $inLine] = isset($before['line']) ? [[], $before['line']] : [$before, []];
        ($this->edit)($inInvoice, $inLine);
        ($this->poll)();
        // Nothing was known about it before.
        $known = ($this->record)()->reviewCode;
        $known === null || ($this->decide)();
        [$inInvoice, $inLine] = isset($after['line']) ? [[], $after['line']] : [$after, []];
        ($this->edit)($inInvoice, $inLine);
        ($this->poll)();

        expect(($this->record)()->reviewCode)->toBe(Reconciliation::EXTERNAL_CHANGE)->and(($this->fields)())->toContain($field);
    })->with([
        'account' => [['line' => ['account_id' => '901']], ['line' => ['account_id' => '902']], 'accounts'],
        'exemption of a line' => [['line' => ['tax_exemption_id' => '1']], ['line' => ['tax_exemption_id' => '2']], 'line_details'],
        'VAT number' => [['vat_reg_no' => 'SK1'], ['vat_reg_no' => 'SK2'], 'vat_number'],
        'VAT treatment' => [['vat_treatment' => 'overseas'], ['vat_treatment' => 'eu_vat_registered'], 'vat_treatment'],
    ]);

    it('finds a value that moved from one line to another', function (string $key, array $values, array $fields) {
        $line = fn (string $key, string $name) => azohoLine(['lineKey' => $key, 'name' => $name, 'unitPrice' => new Money(6000, 'EUR'), 'lineTotal' => new Money(6000, 'EUR')]);
        $this->shop->orders['813'] = ($this->order)(['lines' => [$line('l1', 'Water filter'), $line('l2', 'Spare cartridge')]]);
        ($this->export)();
        $lines = ($this->remote)()['line_items'];
        $lines[0][$key] = $values[0];
        $lines[1][$key] = $values[1];
        ($this->edit)(['line_items' => $lines]);
        ($this->poll)();
        ($this->record)()->reviewCode === null || ($this->decide)();
        ($this->clean)();
        [$lines[0][$key], $lines[1][$key]] = [$values[1], $values[0]];
        ($this->edit)(['line_items' => $lines]);
        ($this->poll)();

        expect(($this->record)()->reviewCode)->toBe(Reconciliation::EXTERNAL_CHANGE)->and(($this->fields)())->toBe($fields)
            ->and($this->fake->writes())->toBe([]);
    })->with([
        'account' => ['account_id', ['901', '902'], ['accounts']],
        'rate of the same tax' => ['tax_percentage', [20.0, 10.0], ['line_details', 'accounts']],
        'tax treatment' => ['tax_treatment_code', ['uk_reverse_charge', 'out_of_scope'], ['line_details', 'accounts']],
        // Not in `lines` either, as aZoho sent neither.
        'exemption' => ['tax_exemption_id', ['1', '2'], ['line_details', 'accounts']],
        'description' => ['description', ['Blue', 'Red'], ['line_details', 'accounts']],
        // A value only one line has.
        'account of one line' => ['account_id', ['901', ''], ['accounts']],
        'tax treatment of one line' => ['tax_treatment_code', ['out_of_scope', ''], ['line_details', 'accounts']],
    ]);

    it('finds accounts swapped between equal lines of other tax treatments', function () {
        $line = fn (string $key) => azohoLine(['lineKey' => $key, 'unitPrice' => new Money(6000, 'EUR'), 'lineTotal' => new Money(6000, 'EUR')]);
        $this->shop->orders['813'] = ($this->order)(['lines' => [$line('l1'), $line('l2')]]);
        ($this->export)();
        $lines = ($this->remote)()['line_items'];
        $lines[0] = ['account_id' => '901', 'tax_treatment_code' => 'uk_reverse_charge'] + $lines[0];
        $lines[1] = ['account_id' => '902', 'tax_treatment_code' => 'out_of_scope'] + $lines[1];
        ($this->edit)(['line_items' => $lines]);
        ($this->poll)();
        ($this->record)()->reviewCode === null || ($this->decide)();
        [$lines[0]['account_id'], $lines[1]['account_id']] = ['902', '901'];
        ($this->edit)(['line_items' => $lines]);
        ($this->poll)();

        expect(($this->record)()->reviewCode)->toBe(Reconciliation::EXTERNAL_CHANGE)->and(($this->fields)())->toBe(['accounts']);
    });

    it('finds nothing in lines that moved along with their accounts and details', function () {
        $line = fn (string $key, string $name) => azohoLine(['lineKey' => $key, 'name' => $name, 'unitPrice' => new Money(6000, 'EUR'), 'lineTotal' => new Money(6000, 'EUR')]);
        $this->shop->orders['813'] = ($this->order)(['lines' => [$line('l1', 'Water filter'), $line('l2', 'Spare cartridge')]]);
        ($this->export)();
        $lines = ($this->remote)()['line_items'];
        $lines[0] = ['account_id' => '901', 'tax_treatment_code' => 'uk_reverse_charge'] + $lines[0];
        $lines[1] = ['account_id' => '902', 'tax_treatment_code' => 'out_of_scope'] + $lines[1];
        ($this->edit)(['line_items' => $lines]);
        ($this->poll)();
        ($this->record)()->reviewCode === null || ($this->decide)();
        ($this->edit)(['line_items' => array_reverse($lines)]);
        ($this->poll)();

        expect(($this->record)()->reviewCode)->toBeNull()->and(($this->fields)())->toBe([]);
    });

    it('finds nothing in another order of the lines, other ways to write a number or a new status', function () {
        $this->shop->orders['813'] = azohoSimpleOrder();
        ($this->export)();
        ($this->poll)();
        $lines = ($this->remote)()['line_items'];
        $lines[0]['rate'] = '100.000';
        $lines[0]['quantity'] = '1.0';
        ($this->edit)(['line_items' => array_reverse($lines), 'total' => '123.00', 'status' => 'partially_paid', 'balance' => 23.0, 'payment_made' => 100.0]);
        ($this->poll)();
        $result = ($this->record)();

        expect($result->reviewCode)->toBeNull()
            ->and(DB::table('azoho_documents')->value('status'))->toBe('partially_paid')
            ->and(DB::table(ReconciliationQueries::REVIEWS)->count())->toBe(0);
    });

    it('counts equal lines: one more or one less is a change', function (int $copies) {
        $line = fn (string $key) => azohoLine(['lineKey' => $key, 'unitPrice' => new Money(6000, 'EUR'), 'lineTotal' => new Money(6000, 'EUR')]);
        $this->shop->orders['813'] = ($this->order)(['lines' => [$line('l1'), $line('l2')]]);
        ($this->export)();
        ($this->poll)();
        $lines = ($this->remote)()['line_items'];
        ($this->edit)(['line_items' => array_fill(0, $copies, $lines[0])]);
        ($this->poll)();

        expect($lines)->toHaveCount(2)->and(($this->fields)())->toBe($copies === 2 ? [] : ['lines', 'line_details', 'accounts']);
    })->with([1, 2, 3]);

    it('takes a field Zoho leaves out for unknown, never for empty, and writes nothing over it', function (array $invoice, array $line) {
        ($this->draft)();
        ($this->edit)($invoice, $line);
        ($this->clean)();

        try {
            ($this->export)();
        } catch (PolicyException) {
            // Whose invoice it is, is asked before its content.
        }

        expect($this->fake->writes())->toBe([])
            ->and(($this->record)()->reviewCode)->toBe(Reconciliation::FIELDS_UNKNOWN)
            ->and(($this->remote)()['status'])->toBe('draft');
    })->with([
        'lines' => [['line_items' => null], []],
        'no lines' => [['line_items' => []], []],
        'customer' => [['customer_id' => null], []],
        'tax of a line' => [[], ['tax_id' => null]],
        'rate of a line' => [[], ['rate' => null]],
        'date' => [['date' => 'soon'], []],
    ]);

    it('tells what it knows of an invoice, and why it does not know the rest', function () {
        ($this->draft)();
        $read = InvoiceFields::external(['total' => '1,5', 'discount' => '10.00%', 'shipping_charge' => [], 'line_items' => array_fill(0, 2001, [])] + ($this->remote)())->fields;

        expect(InvoiceFields::external([])->state)->toBe(Observation::UNAVAILABLE)
            ->and($read['total']->reason)->toBe(Unavailable::INVALID_ANSWER)
            ->and($read['shipping']->reason)->toBe(Unavailable::INVALID_ANSWER)
            ->and($read['lines']->reason)->toBe(Unavailable::INCOMPLETE)
            ->and($read['vat_number'])->toBeInstanceOf(Unavailable::class)
            ->and($read['discount'])->toBe('10%')
            ->and(InvoiceFields::external(['discount' => 0.0] + ($this->remote)())->fields['discount'])->toBeNull();
    });
});

describe('the order', function () {
    it('lets an untouched draft follow it, and agrees on the new content', function () {
        ($this->draft)();
        ($this->clean)();
        ($this->change)(['reference' => 'SK-2', 'lines' => [azohoLine(['name' => 'Other', 'unitPrice' => new Money(12000, 'EUR'), 'lineTotal' => new Money(12000, 'EUR')])]]);

        expect($this->fake->calls('PUT'))->toHaveCount(1)
            ->and(($this->remote)()['line_items'][0]['name'])->toBe('Other')
            ->and(array_column($this->queries->history(($this->record)()->id, 'agreed'), 'event'))->toHaveCount(2)
            ->and(($this->record)()->reviewCode)->toBeNull();
    });

    it('asks about an issued invoice only for what Zoho changed, not for what the order did', function () {
        ($this->export)();
        ($this->poll)();
        ($this->change)(['lines' => [azohoLine(['name' => 'Other', 'unitPrice' => new Money(12000, 'EUR'), 'lineTotal' => new Money(12000, 'EUR')])]]);
        ($this->edit)(['status' => 'viewed']);
        ($this->poll)();
        $quiet = ($this->record)()->reviewCode;
        ($this->taxed)();
        ($this->poll)();

        expect($quiet)->toBeNull()->and(($this->record)()->reviewCode)->toBe(Reconciliation::CONFLICT);
    });

    it('keeps an invoice whose order is gone, and asks about it', function () {
        ($this->export)();
        ($this->poll)();
        $this->shop->orders = [];
        ($this->edit)([]);
        ($this->clean)();
        ($this->poll)();

        expect(($this->record)()->reviewCode)->toBe(Reconciliation::MISSING)->and($this->fake->writes())->toBe([]);
    });

    it('tells why no invoice can be made of it instead of calling it a difference', function () {
        ($this->draft)();
        azohoUnmap(\Elcreator\aZoho\Mappings\MappingDomains::CURRENCY, 'EUR', $this->connection->id());
        ($this->clean)();
        $outcome = ($this->change)(['reference' => 'SK-2']);

        expect($outcome->kind)->toBe(DeliveryOutcome::PARKED)->and($this->fake->writes())->toBe([]);
    });
});

describe('a decision', function () {
    it('is kept for that pair: nothing is sent, and only another change asks again', function () {
        ($this->draft)();
        ($this->taxed)();
        ($this->poll)();
        ($this->decide)();
        ($this->clean)();
        ($this->export)();
        ($this->edit)(['status' => 'draft']);
        ($this->poll)();
        $held = ($this->record)()->reviewCode;
        $writes = $this->fake->writes();
        ($this->edit)([], ['rate' => 119.0]);
        ($this->poll)();

        expect($held)->toBeNull()->and($writes)->toBe([])
            ->and(($this->record)()->reviewCode)->toBe(Reconciliation::EXTERNAL_CHANGE)->and(($this->fields)())->toBe(['lines', 'line_details', 'accounts']);
    });

    it('is asked for again when the order changes, and the draft does not follow it over an accepted one', function () {
        ($this->draft)();
        ($this->taxed)();
        ($this->poll)();
        ($this->decide)();
        ($this->clean)();
        ($this->change)(['lines' => [azohoLine(['name' => 'Other', 'unitPrice' => new Money(12000, 'EUR'), 'lineTotal' => new Money(12000, 'EUR')])]]);

        expect($this->fake->writes())->toBe([])->and(($this->record)()->reviewCode)->toBe(Reconciliation::ACCEPTED_AT_RISK);
    });

    it('takes over what was accepted on the Orders tab, with the person and the reason', function (bool $before) {
        ($this->export)();
        ($this->poll)();
        ($this->edit)(['total' => 130.0, 'balance' => 130.0], ['rate' => 130.0]);
        ($this->poll)();
        $accept = fn () => azohoAcceptor($this->services, $this->shop)->accept($this->shop->orders['813'], $this->connection, '120', '130', 7, 'Eva', 'Agreed by phone');
        $accept();

        if ($before) {
            // As after the update: accepted already, and aFina knows nothing of the invoice.
            foreach ([ReconciliationQueries::REVIEWS, ReconciliationQueries::LOG, ReconciliationQueries::BASELINES, ReconciliationQueries::OBSERVATIONS, ReconciliationQueries::RECORDS] as $table) {
                DB::table($table)->delete();
            }

            DB::table('azoho_documents')->update(['content_read_at' => null]);
            ($this->poll)();
        }

        $history = $this->queries->history(($this->record)()->id, 'decided');

        expect(($this->record)()->reviewCode)->toBeNull()
            ->and($history)->toHaveCount(1)
            ->and($history[0])->toMatchArray(['actor' => 'manager:7', 'reason' => 'Agreed by phone'])
            ->and($history[0]['data']['evidence'])->toContain('Accepted on the Orders tab')
            ->and(DB::table('azoho_accepted_differences')->whereNull('ended_at')->count())->toBe(1);
    })->with(['now' => false, 'before the update' => true]);

    it('takes over an acceptance of another tax rate of a line, which its account comes along with', function () {
        ($this->export)();
        ($this->poll)();
        ($this->edit)(['total' => 130.0, 'balance' => 130.0], ['tax_percentage' => 30.0]);
        ($this->poll)();
        $asked = ($this->fields)();
        azohoAcceptor($this->services, $this->shop)->accept($this->shop->orders['813'], $this->connection, '120', '130', 7, 'Eva', 'Agreed by phone');

        expect($asked)->toBe(['total', 'line_details', 'accounts'])->and(($this->record)()->reviewCode)->toBeNull();
    });

    it('is not taken over for another content than was accepted', function (array $change, array $fields, int $open) {
        ($this->export)();
        ($this->poll)();
        ($this->edit)(['total' => 130.0, 'balance' => 130.0], ['rate' => 130.0, 'account_id' => '901']);
        ($this->poll)();
        azohoAcceptor($this->services, $this->shop)->accept($this->shop->orders['813'], $this->connection, '120', '130', 7, 'Eva', 'Agreed by phone');
        ($this->edit)(...$change);
        ($this->poll)();

        expect(($this->record)()->reviewCode)->toBe(Reconciliation::EXTERNAL_CHANGE)->and(($this->fields)())->toBe($fields)
            ->and(DB::table('azoho_accepted_differences')->whereNull('ended_at')->count())->toBe($open);
    })->with([
        'another rate' => [[['total' => 130.0], ['rate' => 65.0, 'quantity' => 2]], ['lines', 'line_details', 'accounts'], 0],
        // Neither is shown on the Orders tab.
        'another account' => [[[], ['account_id' => '902']], ['accounts'], 1],
        // The acceptance says nothing about the date, so it stays and aFina asks.
        'another date' => [[['date' => '2026-11-30']], ['date'], 1],
    ]);
});

describe('when a write meets another', function () {
    it('does not write while another run is writing the invoice', function () {
        ($this->draft)();
        $record = ($this->record)();
        $ticket = azohoReconciliation()->beginWrite($record->identity, $record->revision, hash('sha256', 'other'));
        ($this->clean)();
        $e = azohoCatch(fn () => ($this->export)());
        $writes = $this->fake->writes();
        azohoReconciliation()->abandonWrite($ticket, 'Over.');
        ($this->export)();

        expect($e)->toBeInstanceOf(TransientException::class)->and($writes)->toBe([])->and(($this->remote)()['status'])->toBe('sent');
    });

    it('releases the invoice after a write that failed, and tries again', function () {
        ($this->draft)();
        $this->fake->inject(Fault::serverError(), 'PUT', '/books/v3/invoices/*', 5);
        $first = ($this->change)(['reference' => 'SK-2']);
        $held = ($this->record)()->writing;
        $this->fake->advance(7200);
        ($this->change)(['reference' => 'SK-2']);

        expect($first->kind)->not->toBe(DeliveryOutcome::SUCCEEDED)->and($held)->toBeFalse()->and(($this->record)()->reviewCode)->toBeNull();
    });

    it('finds an edit made in Zoho right after the rewrite', function () {
        ($this->draft)();
        ($this->change)(['reference' => 'SK-2']);
        ($this->taxed)();
        ($this->poll)();

        expect(($this->record)()->reviewCode)->toBe(Reconciliation::EXTERNAL_CHANGE);
    });

    // Several lines, one with a discount, and shipping, which Zoho gets as a line.
    $rich = ['lines' => [
        azohoLine(['quantity' => '2', 'unitPrice' => new Money(5000, 'EUR'), 'lineTotal' => new Money(10000, 'EUR'), 'discountAmount' => new Money(1500, 'EUR')]),
        azohoLine(['lineKey' => 'l2', 'name' => 'Spare cartridge', 'unitPrice' => new Money(12000, 'EUR'), 'lineTotal' => new Money(12000, 'EUR')]),
    ], 'total' => new Money(22800, 'EUR'), 'shipping' => ['cost' => '23.00']];

    it('agrees on the invoice of a create whose answer was lost only when nobody edited it meanwhile', function (array $invoice, array $line, bool $agreed, array $order = []) {
        $order === [] || $this->shop->orders['813'] = ($this->order)($order);
        // With a description, so that aZoho sends one.
        $this->package = ['invoice' => ['create_as_draft_only' => true, 'line_description_template' => '{title}']];
        $this->fake->inject(Fault::timeoutAfterWrite(), 'POST', '/books/v3/invoices');
        azohoCatch(fn () => ($this->export)());
        ($invoice === [] && $line === []) || ($this->edit)($invoice, $line);
        ($this->export)();
        $history = ($this->record)() === null ? [] : array_column($this->queries->history(($this->record)()->id), 'event');
        $this->package = ['invoice' => ['line_description_template' => '{title}']];
        ($this->clean)();
        ($this->export)();

        expect(in_array('agreed', $history, true))->toBe($agreed)
            ->and(($this->remote)()['status'])->toBe($agreed ? 'sent' : 'draft')
            ->and($this->fake->calls('PUT'))->toBe([])
            ->and(($this->record)()->reviewCode)->toBe($agreed ? null : Reconciliation::NO_BASELINE);
    })->with([
        'untouched' => [[], [], true],
        'untouched, with several lines, a discount and shipping' => [[], [], true, $rich],
        'name of a line' => [[], ['name' => 'Edited in Zoho'], false],
        'description of a line' => [[], ['description' => 'Edited in Zoho'], false],
        'item of a line' => [[], ['item_id' => '4600000000001'], false],
        'discount of a line' => [[], ['discount' => 5.0], false],
        'due date' => [['due_date' => '2027-01-31'], [], false],
    ]);

    it('recognises a lost create line by line, also next to a line that sent less', function () {
        $line = fn (string $item, string $name, float $rate, array $more = []) => ['item_id' => $item, 'name' => $name, 'quantity' => 1.0, 'rate' => $rate, 'tax_id' => CONTENT_TAX] + $more;
        $payload = ['reference_number' => 'DEMO-813', 'date' => '2026-12-07', 'due_date' => '2026-12-21', 'is_inclusive_tax' => true,
            'line_items' => [$line('7', 'Water filter RO 500', 100.0, ['description' => 'Water filter RO 500']), $line('8', 'Shipping', 5.0)]];
        $sent = InvoiceFields::digest(InvoiceFields::local($payload, ['customer' => '15', 'currency' => 'EUR']));
        $zoho = fn (string $description) => InvoiceFields::digest(InvoiceFields::external(['invoice_id' => '9', 'customer_id' => '15', 'currency_code' => 'eur', 'exchange_rate' => 1.0,
            'discount' => 0.0, 'shipping_charge' => 0.0, 'adjustment' => 0.0, 'total' => 105.0, 'status' => 'draft', 'line_items' => [
                $line('7', 'Water filter RO 500', 100.0, ['description' => $description, 'discount' => 0.0, 'tax_exemption_id' => '']),
                $line('8', 'Shipping', 5.0, ['description' => '', 'discount' => 0.0, 'tax_exemption_id' => '']),
            ]] + $payload)->fields, $sent);

        expect($sent)->toStartWith('exchange_rate,lines.exemption,')
            ->and($zoho('Water filter RO 500'))->toBe($sent)
            ->and($zoho('Edited in Zoho'))->not->toBe($sent)
            ->and(InvoiceFields::digest(InvoiceFields::external(['invoice_id' => '9'] + $payload)->fields, 'not a digest'))->toBeNull();
    });
});

describe('the status check', function () {
    it('asks about an invoice voided or deleted in Zoho while its order goes on', function (bool $deleted) {
        ($this->export)();
        ($this->poll)();
        $identity = ($this->record)()->identity;

        if ($deleted) {
            $this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'] = [];
            $this->fake->advance(8 * 86400);
        } else {
            ($this->edit)(['status' => 'void', 'balance' => 0.0]);
        }

        ($this->clean)();
        ($this->poll)();

        expect($this->queries->find($identity)->reviewCode)->toBe($deleted ? Reconciliation::MISSING : Reconciliation::EXTERNAL_CHANGE)->and($this->fake->writes())->toBe([]);
    })->with(['void' => false, 'deleted' => true]);

    it('reads a few changed invoices a run, and the others with the next ones', function () {
        foreach (range(1, StatusPoller::COMPARES + 3) as $i) {
            $this->shop->orders[$id = (string) (900 + $i)] = ($this->order)(['localId' => $id]);
            ($this->export)($id);
        }

        $read = fn (): int => DB::table('azoho_documents')->whereNotNull('content_read_at')->count();
        ($this->clean)();
        $first = [($this->poll)()['reread'], $read()];
        $second = [($this->poll)()['reread'], $read()];

        expect($first)->toBe([StatusPoller::COMPARES, StatusPoller::COMPARES])->and($second)->toBe([3, StatusPoller::COMPARES + 3])->and(($this->poll)()['reread'])->toBe(0);
    });

    it('reads an invoice again when Zoho could not answer, and calls nothing deleted', function () {
        ($this->export)();
        ($this->poll)();
        ($this->taxed)();
        $this->fake->inject(Fault::serverError(), 'GET', '/books/v3/invoices/*', 1);
        azohoCatch($this->poll);
        $failed = ($this->record)()->reviewCode;
        $this->fake->advance(3600);
        ($this->poll)();

        expect($failed)->toBeNull()->and(($this->record)()->reviewCode)->toBe(Reconciliation::EXTERNAL_CHANGE);
    });

    it('does not read every old invoice after the update, only those with an accepted difference', function () {
        ($this->export)();
        ($this->poll)();
        $migration = require azohoPath('database/migrations/2026_12_19_100011_documents_content_read_at.php');
        $migration->down();
        $row = (array) DB::table('azoho_documents')->first();
        $other = DB::table('azoho_documents')->insertGetId(['id' => null, 'zoho_id' => '777', 'local_id' => '814'] + $row);
        DB::table('azoho_accepted_differences')->insert(['document_id' => $other, 'open_document_id' => $other, 'connection_id' => $this->connection->id(), 'zoho_id' => '777', 'local_type' => 'scommerce.order', 'local_id' => '814',
            'currency' => 'EUR', 'order_total' => '1', 'invoice_total' => '2', 'hash_version' => 1, 'order_hash' => 'a', 'invoice_hash' => 'b', 'accepted_by' => 7, 'reason' => 'R', 'accepted_at' => '2026-12-10 10:00:00', 'compare_tried_at' => '2026-12-10 10:00:00']);
        $migration->up();
        // Again, as after a migration that stopped halfway.
        $migration->up();

        expect(array_map(fn (object $row) => $row->zoho_id, ($this->invoices)()['documents']->unread($this->connection->id(), 10)))->toBe(['777']);
    });
});

describe('the Reviews tab of aFina', function () {
    it('reads both sides through aZoho', function () {
        $id = ($this->export)();
        $identity = ($this->record)()->identity;
        $source = ($this->source)();
        $link = $source->links([$identity])[$id];
        $local = $source->readLocal($link, $identity);

        expect($source->provider())->toBe('zoho')
            ->and($source->scan(new ScanRequest('zoho', 'live', InvoiceFields::ENTITY, $this->connection->id()))->entities)->toBe([])
            ->and(fn () => $source->schema('other'))->toThrow(InvalidArgumentException::class)
            ->and($local->fields)->toMatchArray(['currency' => 'EUR', 'total' => '120'])
            ->and($source->readExternal($identity)->fields['customer'])->toBe($local->fields['customer'])
            ->and(($this->recheck)()->record->reviewCode)->toBeNull();
    });

    it('calls an invoice deleted only when Zoho answers for its organization', function (?Closure $fault, string $state, ?string $reason) {
        ($this->export)();
        $identity = ($this->record)()->identity;
        $this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'] = [];
        $fault === null || $fault->call($this);
        $read = ($this->source)()->readExternal($identity);

        expect($read->state)->toBe($state)->and($read->unavailable?->reason)->toBe($reason);
    })->with([
        'it lists invoices' => [null, Observation::DELETED, null],
        'the list fails' => [fn () => $this->fake->inject(Fault::serverError(), 'GET', '/books/v3/invoices', 5), Observation::UNAVAILABLE, Unavailable::OUTAGE],
        'the invoice fails' => [fn () => $this->fake->inject(Fault::serverError(), 'GET', '/books/v3/invoices/*', 5), Observation::UNAVAILABLE, Unavailable::OUTAGE],
    ]);

    it('reads nothing over a connection of another organization', function () {
        ($this->export)();
        $identity = ($this->record)()->identity;
        $other = new \Elcreator\aFina\Reconciliation\EntityIdentity($identity->provider, $identity->environment, $identity->entityType, $identity->stableId, $identity->connectionId, '999');
        ($this->clean)();

        expect(($this->source)()->readExternal($other)->unavailable->reason)->toBe(Unavailable::FORBIDDEN)
            ->and(($this->source)()->readLocal(InvoiceLedger::subject('scommerce.order', '813'), $other)->unavailable->reason)->toBe(Unavailable::FORBIDDEN)
            ->and($this->fake->calls())->toBe([]);
    });
});
