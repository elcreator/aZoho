<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aFina\Commerce\OrderTotals;
use Elcreator\aFina\Commerce\ShippingMethod;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Events\Money;
use Elcreator\aZoho\Differences\Content;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\PolicyException;
use Elcreator\aZoho\Exceptions\ValidationException;
use Elcreator\aZoho\Sync\StatusPoller;
use Elcreator\aZoho\Testing\FakeZohoBooks;
use Elcreator\aZoho\Testing\Fault;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->app = azohoBoot();
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-10T10:00:00Z');
    $this->http = azohoHttp($this->fake);
    $this->services = azohoServices($this->fake, $this->http);
    $this->connection = azohoConnected($this->services, $this->fake);
    azohoInvoiceMappings($this->connection);
    $this->package = [];
    $this->shop = azohoShop([azohoSimpleOrder()]);
    $this->export = fn (string $trigger = 'on_order'): string => azohoInvoices($this->services, $this->shop, $this->package)['exporter']->export($this->shop->orders['813'], $this->connection, $trigger)['invoice_id'];
    $this->poll = fn (?Closure $goOn = null): array => azohoPoller($this->services, $this->shop, $this->package)->poll(azohoConnections()->get($this->connection->id()), $goOn);
    $this->row = fn (string $id): ?object => DB::table('azoho_documents')->where(['doc_type' => 'invoice', 'zoho_id' => $id])->first();
    $this->edit = function (string $id, array $values): void {
        $invoices = &$this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'];
        $invoices[$id] = $values + ['last_modified_time' => $this->fake->now()->format('Y-m-d\TH:i:sO')] + $invoices[$id];
    };
    $this->remote = fn (string $id): array => $this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'][$id];
    // An invoice Zoho itself calculated another total for, so nobody edited it.
    $this->calculated = function (float $total, string $trigger = 'manual'): string {
        $done = false;
        $this->http->globalResponseMiddleware(function ($response) use (&$done, $total) {
            $invoice = json_decode((string) $response->getBody(), true)['invoice'] ?? null;

            if ($done || $invoice === null) {
                return $response;
            }

            $done = true;
            ($this->edit)($invoice['invoice_id'], ['total' => $total, 'balance' => $total]);

            return $response->withBody(GuzzleHttp\Psr7\Utils::streamFor(json_encode(['invoice' => ($this->remote)($invoice['invoice_id'])])));
        });

        return ($this->export)($trigger);
    };
    // An invoice whose total somebody raised to 133.00 in Zoho, as the status check stored it.
    $this->differing = function (string $trigger = 'on_order'): string {
        $id = ($this->export)($trigger);
        $this->fake->advance(600);
        ($this->edit)($id, ['total' => 133.0, 'balance' => 133.0]);
        $this->fake->advance(600);
        ($this->poll)();
        $this->fake->advance(600);

        return $id;
    };
    $this->accept = fn (string $invoice = '133', string $order = '123', int $user = 7, string $reason = 'Agreed by phone'): int => azohoAcceptor($this->services, $this->shop, $this->package)
        ->accept($this->shop->orders['813'], $this->connection, $order, $invoice, $user, 'Eva', $reason);
    $this->accepted = function (): int {
        ($this->differing)();

        return ($this->accept)();
    };
    $this->deliver = fn (string $type = 'OrderUpdated'): DeliveryOutcome => azohoDelivery($this->services, $this->shop, $this->package)->order($this->connection->id(), azohoOrderEvent($type));
    // Somebody saves the order, and aFina delivers that.
    $this->order = function (array $order): void {
        $this->shop->orders['813'] = azohoSimpleOrder($order + ['revision' => 2]);
        ($this->deliver)();
    };
    $this->all = fn (): array => DB::table('azoho_accepted_differences')->orderBy('id')->get()->all();
    $this->ended = fn (): ?string => ($this->all)()[0]->end_reason;
    $this->reads = fn (): int => count(array_filter($this->fake->calls('GET'), fn ($call) => str_starts_with($call->path, '/books/v3/invoices/')));
});

it('keeps who accepted which pair and why, and asks Zoho only to read', function () {
    $id = ($this->differing)();
    $this->fake->clearJournal();
    $accepted = ($this->accept)();

    expect(($this->all)())->toHaveCount(1)
        ->and(($this->all)()[0])->toMatchObject(['id' => $accepted, 'document_id' => ($this->row)($id)->id, 'open_document_id' => ($this->row)($id)->id, 'zoho_id' => $id, 'local_id' => '813', 'currency' => 'EUR',
            'hash_version' => Content::VERSION, 'order_hash' => Content::order($this->shop->orders['813']), 'invoice_hash' => Content::invoice(($this->remote)($id)), 'order_revision' => 1,
            'accepted_by' => 7, 'accepted_by_name' => 'Eva', 'reason' => 'Agreed by phone', 'accepted_at' => '2026-12-10 10:30:00', 'ended_at' => null, 'end_reason' => null])
        ->and((float) ($this->all)()[0]->order_total)->toBe(123.0)
        ->and((float) ($this->all)()[0]->invoice_total)->toBe(133.0)
        // The difference itself stays, so nothing aZoho decides by it changes.
        ->and(($this->row)($id))->toMatchObject(['drift_flag' => 1, 'drift_note' => 'edited_in_zoho'])
        ->and(($this->reads)())->toBe(1)
        ->and($this->fake->writes())->toBe([]);
});

it('accepts once: a second click is the same, another person is told', function () {
    $first = ($this->accepted)();

    expect(($this->accept)())->toBe($first)
        ->and(azohoCatch(fn () => ($this->accept)(user: 9))->errorCode)->toBe(PolicyException::DIFFERENCE_ACCEPTED)
        ->and(azohoCatch(fn () => ($this->accept)(reason: 'Another one'))->errorCode)->toBe(PolicyException::DIFFERENCE_ACCEPTED)
        ->and(($this->all)())->toHaveCount(1);
});

it('holds whatever happens to the invoice that is not its content', function (array $change) {
    $id = ($this->accepted)();
    $id = ($this->all)()[0]->zoho_id;
    ($this->edit)($id, $change);
    $this->fake->advance(600);
    $this->fake->clearJournal();
    ($this->poll)();

    expect(($this->ended)())->toBeNull()
        ->and(($this->row)($id)->status)->toBe($change['status'] ?? 'sent')
        ->and(($this->reads)())->toBe(1);

    // Read only because its time of change was another.
    $this->fake->advance(600);
    ($this->poll)();
    expect(($this->reads)())->toBe(1);
})->with([
    'a payment' => [['status' => 'paid', 'balance' => 0.0, 'payment_made' => 133.0, 'last_payment_date' => '2026-12-10']],
    'a part of the money' => [['status' => 'partially_paid', 'balance' => 33.0, 'payment_made' => 100.0]],
    'a credit' => [['status' => 'partially_paid', 'balance' => 33.0, 'credits_applied' => 100.0]],
    'viewed by the customer' => [['status' => 'viewed', 'is_viewed_by_client' => true]],
    'overdue' => [['status' => 'overdue', 'due_date' => '2026-12-01']],
    'sent again' => [['is_emailed' => true, 'reminders_sent' => 2]],
    'the delivery address' => [['shipping_address' => ['address' => 'Elsewhere 5', 'phone' => '1']]],
]);

it('holds when the accepted draft is sent in Zoho by hand, also after the next payment and order events', function () {
    $id = ($this->differing)('manual');
    ($this->accept)();
    ($this->edit)($id, ['status' => 'sent']);
    $this->fake->advance(600);
    azohoDelivery($this->services, $this->shop)->payment($this->connection->id(), azohoCapture());
    ($this->deliver)();
    ($this->poll)();

    expect(($this->ended)())->toBeNull()->and(($this->row)($id))->toMatchObject(['status' => 'partially_paid', 'drift_flag' => 1]);
});

it('accepts other lines with the same total, until either changes again', function () {
    $id = ($this->export)();
    $this->fake->advance(600);
    ($this->order)(['lines' => [azohoLine(['name' => 'Other'])]]);
    ($this->accept)(invoice: '123.00');
    ($this->order)(['revision' => 3, 'lang' => 'en', 'lines' => [azohoLine(['name' => 'Other'])]]);
    expect(($this->ended)())->toBeNull()->and(($this->row)($id)->drift_flag)->toBe(1);

    ($this->order)(['revision' => 4, 'lines' => [azohoLine(['name' => 'Third'])]]);
    expect(($this->ended)())->toBe('order_changed')->and(($this->row)($id)->drift_flag)->toBe(1);

    $this->fake->advance(600);
    ($this->accept)(invoice: '123.00');
    // Back to what was invoiced: nothing differs any more.
    ($this->order)(['revision' => 5]);
    expect(($this->all)()[1]->end_reason)->toBe('order_changed')->and(($this->row)($id)->drift_flag)->toBe(0);
});

it('holds whatever happens to the order that is not on its invoice', function (array $order) {
    ($this->accepted)();
    $this->fake->clearJournal();
    ($this->order)($order);

    expect(($this->ended)())->toBeNull()->and($this->fake->calls())->toBe([]);
})->with([
    'a save without a change' => [['updatedAt' => '2026-12-11T10:00:00Z']],
    'payment and status' => [['status' => 3, 'paymentStatus' => 3, 'updatedAt' => '2026-12-11T10:00:00Z']],
    'the delivery' => [['shipping' => ['cost' => '23', 'method' => 'courier', 'address' => 'Elsewhere 5', 'city' => 'Nitra', 'tracking' => 'X1', 'country' => 'sk'], 'shippingMethod' => new ShippingMethod('courier', 'Courier')]],
    'the phone and the language' => [['customer' => ['type' => 'person', 'name' => 'Jana Nováková', 'email' => 'Jana@example.test', 'phone' => '+421911111111'], 'lang' => 'en', 'domain' => 'other']],
    'new keys of the same lines' => [['lines' => [azohoLine(['lineKey' => 'x9', 'quantity' => '1.00', 'tracksInventory' => false, 'gtin' => '12345678'])]]],
]);

it('ends when Zoho has another content, also with the same total', function (array $change) {
    $id = ($this->differing)();
    ($this->accept)();
    ($this->edit)($id, array_map(fn ($value) => $value instanceof Closure ? $value(($this->remote)($id)) : $value, $change));
    $this->fake->advance(600);
    ($this->poll)();

    expect(($this->ended)())->toBe('invoice_changed')
        ->and(($this->all)()[0])->toMatchObject(['open_document_id' => null, 'ended_at' => '2026-12-10 10:40:00'])
        ->and(($this->row)($id)->drift_flag)->toBe(1);
    // The new pair needs a new decision.
    $total = (string) ($this->row)($id)->total;

    if (!isset($change['currency_code'])) {
        ($this->accept)($total);
        expect(($this->all)())->toHaveCount(2)->and(($this->all)()[1]->ended_at)->toBeNull();
    }
})->with([
    'one cent' => [['total' => 133.01, 'balance' => 133.01]],
    'the name of a line' => [['line_items' => fn (array $invoice) => [['name' => 'Other'] + $invoice['line_items'][0]] + $invoice['line_items']]],
    'a line more' => [['line_items' => fn (array $invoice) => [...$invoice['line_items'], ['name' => 'Gift', 'quantity' => 1, 'rate' => 0.0, 'item_total' => 0.0]]]],
    'the tax of a line' => [['line_items' => fn (array $invoice) => [['tax_id' => '1', 'tax_percentage' => 10.0] + $invoice['line_items'][0]] + $invoice['line_items']]],
    'the tax total' => [['tax_total' => 1.0]],
    'the customer' => [['customer_id' => '999']],
    'the currency' => [['currency_code' => 'CZK']],
    'the billing address' => [['billing_address' => ['address' => 'Elsewhere 5', 'city' => 'Nitra']]],
]);

it('ends when the order has another content, also with the same total', function (array $order, string $total = '123') {
    ($this->accepted)();
    $id = ($this->all)()[0]->zoho_id;
    ($this->order)($order);

    expect(($this->ended)())->toBe('order_changed')
        ->and(($this->row)($id))->toMatchObject(['drift_flag' => 1, 'drift_note' => 'order_changed'])
        ->and((float) ($this->row)($id)->local_total)->toBe((float) $total);
    $this->fake->advance(600);
    ($this->accept)(order: $total);
    expect(($this->all)()[1]->ended_at)->toBeNull();
})->with([
    'one cent' => [['total' => new Money(12301, 'EUR')], '123.01'],
    'a line' => [['lines' => [azohoLine(['name' => 'Other'])]]],
    'a quantity' => [['lines' => [azohoLine(['quantity' => '2', 'unitPrice' => new Money(5000, 'EUR')])]]],
    'the tax of a line' => [['lines' => [azohoLine(['taxRate' => '10'])]]],
    'the totals' => [['totals' => new OrderTotals(taxTotal: new Money(100, 'EUR'))]],
    'the buyer' => [['customer' => ['type' => 'company', 'name' => 'Jana Nováková', 'company' => 'Firma', 'vatId' => 'SK2020202020', 'email' => 'jana@example.test']]],
    'the billing address' => [['billing' => ['name' => 'Jana Nováková', 'line1' => 'Hlavná 2', 'city' => 'Bratislava', 'postcode' => '81101', 'country' => 'SK', 'countryText' => 'SK']]],
    'the delivery country' => [['shipping' => ['cost' => '23.00', 'country' => 'CZ']]],
]);

it('ends with the difference, the void or the deletion, and a later difference asks again', function (Closure $change, string $reason, int $flag) {
    $id = ($this->differing)();
    ($this->accept)();
    $change($this, $id);
    $this->fake->advance(600);
    ($this->poll)();

    expect(($this->ended)())->toBe($reason)->and(($this->row)($id)->drift_flag)->toBe($flag);

    if ($reason === 'equal') {
        ($this->edit)($id, ['total' => 133.0]);
        $this->fake->advance(600);
        ($this->poll)();
        expect(($this->row)($id)->drift_flag)->toBe(1)->and(DB::table('azoho_accepted_differences')->whereNull('ended_at')->count())->toBe(0);
    } else {
        expect(azohoCatch($this->accept)->errorCode)->toBe(ValidationException::DIFFERENCE_NONE);
    }
})->with([
    'equal in Zoho' => [fn ($t, $id) => ($t->edit)($id, ['total' => 123.0, 'balance' => 123.0]), 'equal', 0],
    'void' => [fn ($t, $id) => ($t->edit)($id, ['status' => 'void', 'balance' => 0.0]), 'void', 1],
    'deleted' => [function ($t, $id) {
        unset($t->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'][$id]);
        $t->fake->advance(8 * 86400);
    }, 'deleted', 1],
]);

it('asks about the new difference also when the flag was gone', function (Closure $change, string $reason) {
    $id = ($this->export)();
    $this->fake->advance(600);
    ($this->order)(['lines' => [azohoLine(['name' => 'Other'])]]);
    ($this->accept)(invoice: '123');
    DB::table('azoho_documents')->update(['drift_flag' => false, 'drift_note' => null]);
    $change($this, $id);

    expect(($this->ended)())->toBe($reason)->and(($this->row)($id))->toMatchObject(['drift_flag' => 1, 'drift_note' => 'order_changed']);
    $this->fake->advance(600);
    ($this->accept)(invoice: (string) ($this->row)($id)->total);
    expect(($this->all)()[1]->ended_at)->toBeNull();
})->with([
    'the content in Zoho' => [function ($t, $id) { ($t->edit)($id, ['customer_id' => '999']); $t->fake->advance(600); ($t->poll)(); }, 'invoice_changed'],
    'a cent in Zoho, which is within the tolerance' => [function ($t, $id) { ($t->edit)($id, ['total' => 123.01]); $t->fake->advance(600); ($t->poll)(); }, 'invoice_changed'],
    'an order that is exported no more' => [fn ($t) => ($t->order)(['status' => 13, 'revision' => 3, 'lines' => [azohoLine(['name' => 'Third'])]]), 'order_changed'],
    'a cancelled order' => [fn ($t) => azohoInvoices($t->services, $t->shop)['exporter']->accepted($t->shop->orders['813'] = azohoSimpleOrder(['status' => 9, 'revision' => 3, 'lines' => [azohoLine(['name' => 'Third'])]]), $t->connection), 'order_changed'],
    'another version of the comparison' => [function ($t, $id) { DB::table('azoho_accepted_differences')->update(['hash_version' => 0]); ($t->edit)($id, []); $t->fake->advance(600); ($t->poll)(); }, 'format'],
]);

it('ends when a payment finds the draft equal before the change of the order is delivered', function () {
    $id = ($this->differing)('manual');
    ($this->accept)();
    $this->shop->orders['813'] = azohoSimpleOrder(['revision' => 2, 'total' => new Money(13300, 'EUR'), 'shipping' => ['cost' => '33.00']]);
    azohoInvoices($this->services, $this->shop)['exporter']->opensForPayment($this->shop->orders['813'], $this->connection);

    expect(($this->ended)())->toBe('equal')->and(($this->row)($id)->drift_flag)->toBe(0);
});

it('ends as equal when the order takes the total of the invoice', function () {
    ($this->accepted)();
    ($this->order)(['total' => new Money(13300, 'EUR')]);

    expect(($this->ended)())->toBe('equal');
});

it('never sends or rewrites an accepted draft, and follows the order again once it ended', function () {
    $id = ($this->calculated)(133.0);
    $this->fake->advance(600);
    ($this->accept)();
    $this->fake->clearJournal();
    azohoDelivery($this->services, $this->shop)->payment($this->connection->id(), azohoCapture());
    ($this->order)(['lang' => 'en']);
    ($this->export)();

    expect($this->fake->writes())->toBe([])->and(($this->row)($id)->status)->toBe('draft')->and(($this->ended)())->toBeNull();

    ($this->order)(['revision' => 3, 'lines' => [azohoLine(['name' => 'Other'])]]);
    expect(($this->ended)())->toBe('order_changed')
        ->and(array_map(fn ($call) => $call->method, $this->fake->calls('PUT')))->toBe(['PUT'])
        ->and(($this->remote)($id)['line_items'][0]['name'])->toBe('Other')
        ->and((float) ($this->row)($id)->total)->toBe(123.0);
});

it('does not rewrite a draft accepted while its export was preparing the change', function () {
    $id = ($this->calculated)(133.0);
    $this->fake->advance(600);
    $changed = azohoSimpleOrder(['revision' => 2, 'lang' => 'en']);
    $done = false;
    $this->http->globalResponseMiddleware(function ($response) use (&$done, $changed) {
        if (!$done) {
            $done = true;
            $this->shop->orders['813'] = $changed;
            ($this->accept)();
        }

        return $response;
    });
    $this->shop->orders['813'] = $changed;
    $outcome = ($this->deliver)();

    expect($done)->toBeTrue()->and($outcome->kind)->toBe(DeliveryOutcome::SUCCEEDED)
        ->and($this->fake->calls('PUT'))->toBe([])->and(($this->ended)())->toBeNull();

    // And goes on once it ended.
    ($this->order)(['revision' => 3, 'lang' => 'en', 'reference' => 'DEMO-9']);
    expect($this->fake->calls('PUT'))->toHaveCount(1)->and(($this->ended)())->toBe('order_changed');
});

it('leaves the cancellation of the order as it is without an acceptance', function () {
    $id = ($this->accepted)();
    $id = ($this->all)()[0]->zoho_id;
    $this->shop->orders['813'] = azohoSimpleOrder(['status' => 9, 'revision' => 2]);
    $event = azohoOrderEvent();
    DB::table('afina_source_journal')->insert(['source' => 'scommerce', 'environment' => 'live', 'aggregate_key' => 'order:813', 'revision' => 2, 'mutation_key' => 'm1',
        'event_id' => $event->event_id, 'fingerprint' => 'f1', 'before' => json_encode(['status' => 3]), 'after' => json_encode(['status' => 9])]);
    $this->fake->clearJournal();
    $outcome = azohoDelivery($this->services, $this->shop)->order($this->connection->id(), $event);

    expect($outcome->kind)->toBe(DeliveryOutcome::PARKED)
        ->and($outcome->code)->toBe('AZOHO_POLICY_CANCEL_INVOICE_CHANGED')
        ->and($this->fake->writes())->toBe([])
        ->and(($this->ended)())->toBeNull();

    // Also an edit of the cancelled order ends it.
    ($this->order)(['status' => 9, 'revision' => 3, 'total' => new Money(12000, 'EUR')]);
    expect(($this->ended)())->toBe('order_changed');
    $this->fake->advance(600);
    // The list showed the old total; it is corrected now and the person decides on that one.
    expect(azohoCatch(fn () => ($this->accept)(order: '123'))->errorCode)->toBe(ValidationException::DIFFERENCE_CHANGED)
        ->and((float) ($this->row)($id)->local_total)->toBe(120.0)
        ->and((float) ($this->row)($id)->drift_amount)->toBe(13.0)
        ->and(($this->accept)(order: '120'))->toBe(2);
});

it('ends with a rewrite that was on its way when somebody accepted', function () {
    $id = ($this->calculated)(133.0);
    $this->fake->advance(600);
    $this->shop->orders['813'] = azohoSimpleOrder(['revision' => 2, 'lang' => 'en']);
    $state = 'waiting';
    // Between the last look at the acceptance and the request; accepting asks Zoho itself.
    $this->http->globalRequestMiddleware(function ($request) use (&$state) {
        if ($state === 'waiting' && $request->getMethod() === 'PUT') {
            $state = 'done';
            ($this->accept)();
        }

        return $request;
    });
    ($this->deliver)();

    expect($state)->toBe('done')->and(($this->ended)())->not->toBeNull()->and(($this->all)())->toHaveCount(1);
});

it('keeps an acceptance of the draft as it was just rewritten, and ends one of the draft before', function (bool $after, float $total, bool $readable, ?string $ended) {
    $this->package = ['invoice' => ['create_as_draft_only' => true]];
    $id = ($this->calculated)($total, 'on_order');
    $this->package = [];
    DB::table('azoho_documents')->update(['drift_flag' => true, 'drift_note' => 'order_changed']);
    $this->fake->advance(600);
    $this->shop->orders['813'] = azohoSimpleOrder(['revision' => 2, 'lang' => 'en']);
    $state = 'waiting';
    $accept = function () use (&$state, $total, $readable, $id): void {
        $state = 'done';
        ($this->accept)(invoice: (string) $total);
        $readable || $this->fake->inject(Fault::serverError(), 'GET', "/books/v3/invoices/{$id}", 50);
    };
    $this->http->globalRequestMiddleware(function ($request) use (&$state, $accept, $after) {
        if ($state === 'waiting' && $request->getMethod() === 'PUT') {
            $state = 'sent';
            $after || $accept();
        }

        return $request;
    });
    $this->http->globalResponseMiddleware(function ($response) use (&$state, $accept, $after, $total, $id) {
        if ($state !== ($after ? 'sent' : 'done') || !isset(($body = json_decode((string) $response->getBody(), true))['invoice']) || $this->fake->calls('PUT') === []) {
            return $response;
        }

        // Zoho calculates the same total as before for the new content.
        $lines = ($this->remote)($id)['line_items'];
        $lines[0]['name'] = 'Rewritten';
        ($this->edit)($id, ['total' => $total, 'balance' => $total, 'line_items' => $lines]);
        $state = 'answered';
        !$after || $accept();

        return $response->withBody(GuzzleHttp\Psr7\Utils::streamFor(json_encode(['invoice' => ($this->remote)($id)] + $body)));
    });
    $this->fake->clearJournal();
    ($this->deliver)();

    expect($state)->not->toBe('waiting')->and(($this->all)())->toHaveCount(1)->and(($this->ended)())->toBe($ended)
        ->and($this->fake->calls('PUT'))->toHaveCount(1)
        ->and(($this->row)($id)->drift_flag)->toBe((int) ($ended !== 'equal'))
        // Only a draft that differs no more is sent.
        ->and(($this->remote)($id)['status'])->toBe($total === 123.0 ? 'sent' : 'draft');
})->with([
    'accepted after the rewrite' => [true, 133.0, true, null],
    'accepted before it' => [false, 133.0, true, 'invoice_changed'],
    'after it, but nothing differs any more' => [true, 123.0, true, 'equal'],
    'Zoho does not tell which one it was' => [true, 133.0, false, 'invoice_changed'],
]);

it('leaves a refund as it is without an acceptance, and holds after it', function (bool $accept) {
    $this->package = ['refund' => ['export' => true]];
    $id = ($this->differing)();
    !$accept || ($this->accept)();
    $delivery = azohoDelivery($this->services, $this->shop, $this->package);
    $delivery->payment($this->connection->id(), azohoCapture());
    $this->fake->clearJournal();
    $outcome = $delivery->refund($this->connection->id(), azohoRefund(10000, ['lines' => [['line_key' => 'l1', 'amount_minor' => 10000, 'quantity' => '1']]]));

    expect([$outcome->kind, $outcome->code, array_map(fn ($call) => preg_replace('/\d{6,}/', '{id}', $call->method . ' ' . $call->path), $this->fake->writes())])->toBe([DeliveryOutcome::SUCCEEDED, '', ['POST /books/v3/creditnotes', 'POST /books/v3/creditnotes/{id}/refunds']]);

    $this->fake->advance(600);
    $this->fake->clearJournal();
    ($this->poll)();
    expect(($this->reads)())->toBe(1)->and(DB::table('azoho_accepted_differences')->whereNull('ended_at')->count())->toBe((int) $accept);
})->with(['accepted' => true, 'not accepted' => false]);

it('is not ended by an order read before the accepted one', function () {
    $this->shop->orders['813'] = azohoSimpleOrder(['revision' => 5]);
    ($this->accepted)();
    azohoInvoices($this->services, $this->shop)['exporter']->accepted(azohoSimpleOrder(['revision' => 4, 'reference' => 'OLD']), $this->connection);

    expect(($this->ended)())->toBeNull();
});

it('accepts nothing but the pair the person saw', function (Closure $change, string $code, array $shown = []) {
    $id = ($this->differing)();
    $change($this, $id);

    expect(azohoCatch(fn () => ($this->accept)(...$shown))->errorCode)->toBe($code)->and(($this->all)())->toBe([]);
})->with([
    'another total in Zoho by now' => [fn ($t, $id) => ($t->edit)($id, ['total' => 140.0]), ValidationException::DIFFERENCE_CHANGED],
    'equal by now' => [fn ($t, $id) => ($t->edit)($id, ['total' => 123.0]), ValidationException::DIFFERENCE_NONE],
    'void by now' => [fn ($t, $id) => ($t->edit)($id, ['status' => 'void']), ValidationException::DIFFERENCE_NONE],
    'deleted by now' => [function ($t, $id) { unset($t->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'][$id]); }, ValidationException::DIFFERENCE_NONE],
    'another currency' => [fn ($t, $id) => ($t->edit)($id, ['currency_code' => 'CZK']), ValidationException::DIFFERENCE_CURRENCY],
    'the order has another total by now' => [fn ($t) => $t->shop->orders['813'] = azohoSimpleOrder(['total' => new Money(12500, 'EUR')]), ValidationException::DIFFERENCE_CHANGED],
    'the order is saved meanwhile' => [fn ($t) => $t->shop->onRead = fn ($shop) => $shop->orders['813'] = azohoSimpleOrder(['lines' => [azohoLine(['name' => 'Other'])]]), ValidationException::DIFFERENCE_CHANGED],
    'the order is gone meanwhile' => [fn ($t) => $t->shop->onRead = function ($shop) { $shop->orders = []; }, ValidationException::DIFFERENCE_CHANGED],
    'the form showed other totals' => [fn () => null, ValidationException::DIFFERENCE_CHANGED, ['invoice' => '133.01']],
    'the form showed none' => [fn () => null, ValidationException::DIFFERENCE_CHANGED, ['order' => '']],
    'Zoho does not answer' => [fn ($t) => $t->fake->inject(Fault::serverError(), 'GET', '/books/v3/invoices/*', 10), 'azoho.http.5xx'],
]);

it('compares again what was changed within the same minute as it was accepted', function () {
    $id = ($this->differing)();
    ($this->edit)($id, []);
    ($this->accept)();
    expect(($this->all)()[0]->compared_modified_at)->toBeNull();
    // In the same second, so the time of change tells nothing.
    ($this->edit)($id, ['customer_id' => '999']);
    $this->fake->advance(600);
    ($this->poll)();

    expect(($this->ended)())->toBe('invoice_changed');
});

it('goes on in the next run with the invoices a stopped check did not compare', function () {
    $id = ($this->differing)();
    ($this->accept)();
    ($this->edit)($id, ['customer_id' => '999']);
    $this->fake->advance(600);
    $asked = 0;

    expect(($this->poll)(function () use (&$asked) { return ++$asked < 2; })['stopped'])->toBe('cancelled')->and(($this->ended)())->toBeNull();
    $this->fake->advance(4000);
    ($this->poll)();
    expect(($this->ended)())->toBe('invoice_changed');
});

it('gives every accepted invoice its turn when others cannot be compared', function (int $broken, Closure $break) {
    $first = ($this->differing)();
    ($this->accept)();
    $document = (array) ($this->row)($first);
    $acceptance = (array) ($this->all)()[0];
    $ids = [$first];

    for ($i = 2; $i <= $broken + 1; $i++) {
        $ids[] = $id = $first . $i;
        $copy = ['id' => 100 + $i, 'zoho_id' => $id, 'local_id' => (string) (900 + $i)];
        DB::table('azoho_documents')->insert($copy + $document);
        DB::table('azoho_accepted_differences')->insert(['document_id' => 100 + $i, 'open_document_id' => 100 + $i] + $copy + $acceptance);
        $this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'][$id] = ['invoice_id' => $id] + ($this->remote)($first);
    }

    $last = array_pop($ids);
    array_walk($ids, fn (string $id) => $break($this, $id));
    ($this->edit)($last, ['customer_id' => '999']);

    foreach ([1, 2] as $run) {
        $this->fake->advance(900);

        try {
            ($this->poll)();
        } catch (AZohoException) {
        }
    }

    expect(DB::table('azoho_accepted_differences')->whereNotNull('ended_at')->pluck('end_reason', 'zoho_id')->all())->toBe([$last => 'invoice_changed']);
})->with([
    'as many as one run reads, answered without their content' => [StatusPoller::COMPARES, fn ($t, $id) => ($t->edit)($id, ['line_items' => null])],
    'one Zoho fails on every time, which ends the run' => [1, function ($t, $id) {
        ($t->edit)($id, []);
        $t->fake->inject(Fault::serverError(), 'GET', "/books/v3/invoices/{$id}", 50);
    }],
]);

it('compares an accepted invoice once a day when Zoho gives no time of change', function () {
    $id = ($this->differing)();
    ($this->accept)();
    ($this->edit)($id, ['customer_id' => '999']);
    $this->fake->state()->organizations[FakeZohoBooks::ORGANIZATION_ID]['invoices'][$id]['last_modified_time'] = '';
    DB::table('azoho_documents')->update(['zoho_last_modified_at' => null]);
    $this->fake->advance(23 * 3600);
    ($this->poll)();
    expect(($this->ended)())->toBeNull();

    $this->fake->advance(3600);
    ($this->poll)();
    expect(($this->ended)())->toBe('invoice_changed');
});

it('keeps an acceptance when Zoho answers without the invoice', function () {
    $id = ($this->differing)();
    ($this->accept)();
    ($this->edit)($id, ['line_items' => null]);
    $this->fake->advance(600);
    ($this->poll)();

    expect(($this->ended)())->toBeNull();
});

it('ends what another version of the comparison accepted', function () {
    ($this->accepted)();
    DB::table('azoho_accepted_differences')->update(['hash_version' => 0]);
    ($this->order)([]);

    expect(($this->ended)())->toBe('format');
});

it('compares numbers and empty fields by what they mean', function () {
    $invoice = ['total' => 10, 'currency_code' => 'EUR', 'line_items' => [['name' => 'A', 'quantity' => 1, 'rate' => 10.0, 'discount' => 0], ['name' => 'B', 'quantity' => 2]]];
    $same = ['total' => '10.00', 'currency_code' => 'eur', 'status' => 'paid', 'adjustment' => 0.0, 'customer_id' => '', 'billing_address' => [], 'taxes' => [],
        'line_items' => [['name' => 'B', 'quantity' => '2.0', 'line_item_id' => '5'], ['name' => ' A ', 'quantity' => 1.0, 'rate' => '10', 'description' => null]]];

    $order = azohoSimpleOrder(['customer' => null, 'billing' => null]);

    expect(Content::invoice($same))->toBe(Content::invoice($invoice))
        ->and(Content::invoice(['line_items' => [['name' => 'A', 'quantity' => 1, 'rate' => 10.0, 'discount' => '10%'], ['name' => 'B', 'quantity' => 2]]] + $invoice))->not->toBe(Content::invoice($invoice))
        ->and(Content::invoice(['total' => 10]))->toBeNull()
        ->and(Content::order($order))->not->toBe(Content::order(azohoSimpleOrder(['billing' => null])));
});
