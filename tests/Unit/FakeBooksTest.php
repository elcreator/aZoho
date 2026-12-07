<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aZoho\Testing\FakeErrors;
use Elcreator\aZoho\Testing\FakeZohoBooks;

const AZOHO_VAT_23 = '9000000000111';

beforeEach(function () {
    $this->fake = FakeZohoBooks::seeded()->freeze('2026-12-07T10:00:00Z');
    $this->http = azohoHttp($this->fake);
    $this->token = azohoTokens($this->http, $this->fake)['access_token'];
    $this->api = fn () => azohoBooks($this->http, $this->token);
});

function azohoPost(string $path, array $body, array $query = []): \Illuminate\Http\Client\Response
{
    $query = azohoOrg() + $query;

    return (test()->api)()->post($path . '?' . http_build_query($query), $body);
}

function azohoContact(array $override = []): array
{
    return azohoPost('/contacts', $override + [
        'contact_name' => 'Jana Example',
        'contact_persons' => [['first_name' => 'Jana', 'email' => 'jana@example.test', 'is_primary_contact' => true]],
    ])->json('contact');
}

function azohoInvoice(string $customerId, array $override = [], array $query = []): \Illuminate\Http\Client\Response
{
    return azohoPost('/invoices', $override + [
        'customer_id' => $customerId,
        'reference_number' => 'ORD-1001',
        'line_items' => [
            ['name' => 'Kettle', 'rate' => 40.0, 'quantity' => 2, 'tax_id' => AZOHO_VAT_23],
            ['name' => 'Delivery', 'rate' => 5.0, 'quantity' => 1, 'tax_id' => AZOHO_VAT_23],
        ],
    ], $query);
}

it('requires a Zoho-oauthtoken header from the same data centre', function () {
    $noHeader = $this->http->acceptJson()->get('https://www.zohoapis.eu/books/v3/contacts', azohoOrg());
    $bearer = $this->http->withToken($this->token)->get('https://www.zohoapis.eu/books/v3/contacts', azohoOrg());
    $unknown = azohoBooks($this->http, '1000.unknown')->get('/contacts', azohoOrg());

    expect($noHeader->status())->toBe(401)
        ->and($noHeader->json('code'))->toBe(FakeErrors::UNAUTHORIZED)
        ->and($bearer->status())->toBe(401)
        ->and($unknown->status())->toBe(401)
        ->and(($this->api)()->get('/contacts', azohoOrg())->status())->toBe(200);
});

it('answers 401 when the token lacks the scope for the module and operation', function () {
    $token = azohoTokens($this->http, $this->fake, ['ZohoBooks.invoices.READ', 'ZohoBooks.settings.READ'])['access_token'];
    $api = azohoBooks($this->http, $token);

    expect($api->get('/invoices', azohoOrg())->status())->toBe(200)
        ->and($api->get('/settings/taxes', azohoOrg())->status())->toBe(200)
        ->and($api->post('/invoices?organization_id=' . FakeZohoBooks::ORGANIZATION_ID, ['customer_id' => '1'])->status())->toBe(401)
        ->and($api->get('/contacts', azohoOrg())->status())->toBe(401);
});

it('needs organization_id everywhere but GET /organizations, and only for an organization of that DC', function () {
    $organizations = ($this->api)()->get('/organizations');

    expect($organizations->json('organizations.*.organization_id'))->toBe([FakeZohoBooks::ORGANIZATION_ID, FakeZohoBooks::SECOND_ORGANIZATION_ID])
        ->and(($this->api)()->get('/organizations/' . FakeZohoBooks::ORGANIZATION_ID)->json('organization.currency_code'))->toBe('EUR')
        ->and(($this->api)()->get('/contacts')->status())->toBe(400)
        ->and(($this->api)()->get('/contacts')->json('code'))->toBe(FakeErrors::ORGANIZATION)
        ->and(($this->api)()->get('/contacts', ['organization_id' => '999'])->status())->toBe(400);
});

it('serves the organization taxes and currencies', function () {
    $taxes = ($this->api)()->get('/settings/taxes', azohoOrg())->json('taxes');
    $czCurrencies = ($this->api)()->get('/settings/currencies', azohoOrg(FakeZohoBooks::SECOND_ORGANIZATION_ID))->json('currencies');

    expect(array_column($taxes, 'tax_percentage', 'tax_name'))->toBe(['VAT 23%' => 23.0, 'VAT 19%' => 19.0, 'VAT 5%' => 5.0, 'VAT 0%' => 0.0])
        ->and(($this->api)()->get('/settings/taxes/' . AZOHO_VAT_23, azohoOrg())->json('tax.tax_name'))->toBe('VAT 23%')
        ->and(array_column($czCurrencies, 'is_base_currency', 'currency_code'))->toBe(['CZK' => true, 'EUR' => false]);
});

it('creates contacts, finds them by email and refuses a duplicate name', function () {
    $contact = azohoContact();
    $czk = azohoContact(['contact_name' => 'Jana Example (CZK)', 'currency_id' => '9000000000102']);

    $found = ($this->api)()->get('/contacts', azohoOrg() + ['email' => 'JANA@example.test'])->json('contacts');
    $duplicate = azohoPost('/contacts', ['contact_name' => 'jana example']);

    expect($contact)->toMatchArray(['contact_type' => 'customer', 'currency_code' => 'EUR', 'email' => 'jana@example.test', 'status' => 'active'])
        ->and($czk['currency_code'])->toBe('CZK')
        ->and(array_column($found, 'contact_id'))->toEqualCanonicalizing([$contact['contact_id'], $czk['contact_id']])
        ->and($duplicate->status())->toBe(400)
        ->and($duplicate->json('code'))->toBe(FakeErrors::DUPLICATE_NAME);
});

it('updates a contact and stamps last_modified_time', function () {
    $contact = azohoContact();
    $this->fake->advance(60);

    $updated = ($this->api)()->put('/contacts/' . $contact['contact_id'] . '?organization_id=' . FakeZohoBooks::ORGANIZATION_ID, ['vat_reg_no' => 'SK1234567890'])->json('contact');

    expect($updated['vat_reg_no'])->toBe('SK1234567890')
        ->and($updated['created_time'])->toBe('2026-12-07T10:00:00+0000')
        ->and($updated['last_modified_time'])->toBe('2026-12-07T10:01:00+0000')
        ->and(($this->api)()->get('/contacts/460999', azohoOrg())->status())->toBe(404);
});

it('creates items, finds them by SKU and validates name, type and tax', function () {
    $item = azohoPost('/items', ['name' => 'Kettle', 'sku' => 'KET-1', 'rate' => 40, 'tax_id' => AZOHO_VAT_23]);

    expect($item->status())->toBe(201)
        ->and($item->json('item'))->toMatchArray(['sku' => 'KET-1', 'rate' => 40.0, 'product_type' => 'goods', 'tax_percentage' => 23.0])
        ->and(($this->api)()->get('/items', azohoOrg() + ['sku' => 'KET-1'])->json('items.0.item_id'))->toBe($item->json('item.item_id'))
        ->and(($this->api)()->get('/items', azohoOrg() + ['sku' => 'NOPE'])->json('items'))->toBe([])
        ->and(azohoPost('/items', ['name' => str_repeat('x', 101)])->status())->toBe(400)
        ->and(azohoPost('/items', ['name' => 'Other', 'product_type' => 'gadget'])->status())->toBe(400)
        ->and(azohoPost('/items', ['name' => 'Other', 'tax_id' => '1'])->status())->toBe(400)
        ->and(azohoPost('/items', ['name' => 'Copy', 'sku' => 'KET-1'])->status())->toBe(400);
});

it('creates a draft invoice with tax-exclusive totals and an auto number', function () {
    $contact = azohoContact();
    $response = azohoInvoice($contact['contact_id'], ['shipping_charge' => 0, 'adjustment' => -0.01, 'adjustment_description' => 'Rounding']);
    $invoice = $response->json('invoice');

    expect($response->status())->toBe(201)
        ->and($response->json('code'))->toBe(0)
        ->and($invoice)->toMatchArray([
            'invoice_number' => 'INV-000001', 'status' => 'draft', 'currency_code' => 'EUR', 'reference_number' => 'ORD-1001',
            'sub_total' => 85.0, 'tax_total' => 19.55, 'adjustment' => -0.01, 'total' => 104.54, 'balance' => 104.54,
            'date' => '2026-12-07', 'due_date' => '2026-12-07',
        ])
        ->and(array_column($invoice['line_items'], 'item_total'))->toBe([80.0, 5.0])
        ->and($invoice['taxes'])->toBe([['tax_id' => AZOHO_VAT_23, 'tax_name' => 'VAT 23%', 'tax_amount' => 19.55]])
        ->and(azohoInvoice($contact['contact_id'])->json('invoice.invoice_number'))->toBe('INV-000002');
});

it('computes tax-inclusive totals from gross rates', function () {
    $contact = azohoContact();
    $invoice = azohoInvoice($contact['contact_id'], [
        'is_inclusive_tax' => true,
        'line_items' => [['name' => 'Kettle', 'rate' => 123.0, 'quantity' => 1, 'tax_id' => AZOHO_VAT_23]],
    ])->json('invoice');

    expect($invoice)->toMatchArray(['sub_total' => 123.0, 'tax_total' => 23.0, 'total' => 123.0]);
});

it('takes the caller number with ignore_auto_number_generation and refuses a duplicate', function () {
    $contact = azohoContact();
    $query = ['ignore_auto_number_generation' => 'true'];

    $first = azohoInvoice($contact['contact_id'], ['invoice_number' => 'SK-2026-0001'], $query);
    $duplicate = azohoInvoice($contact['contact_id'], ['invoice_number' => 'SK-2026-0001'], $query);
    $missing = azohoInvoice($contact['contact_id'], [], $query);

    expect($first->json('invoice.invoice_number'))->toBe('SK-2026-0001')
        ->and($duplicate->status())->toBe(400)
        ->and($duplicate->json('code'))->toBe(FakeErrors::DUPLICATE_NUMBER)
        ->and($missing->status())->toBe(400)
        ->and($this->fake->records('invoices'))->toHaveCount(1);
});

it('refuses an auto number that a manual document already took and keeps the series', function () {
    $contact = azohoContact();
    $manual = azohoInvoice($contact['contact_id'], ['invoice_number' => 'INV-000001'], ['ignore_auto_number_generation' => 'true']);
    $auto = azohoInvoice($contact['contact_id']);
    $creditNote = fn (array $query = [], array $override = []) => azohoPost('/creditnotes', $override + [
        'customer_id' => $contact['contact_id'],
        'line_items' => [['name' => 'Kettle', 'rate' => 40.0, 'quantity' => 1, 'tax_id' => AZOHO_VAT_23]],
    ], $query);
    $manualCredit = $creditNote(['ignore_auto_number_generation' => 'true'], ['creditnote_number' => 'CN-00001']);
    $autoCredit = $creditNote();

    expect($manual->status())->toBe(201)
        ->and($auto->status())->toBe(400)
        ->and($auto->json('code'))->toBe(FakeErrors::DUPLICATE_NUMBER)
        ->and($this->fake->records('invoices'))->toHaveCount(1)
        ->and($manualCredit->status())->toBe(201)
        ->and($autoCredit->status())->toBe(400)
        ->and($autoCredit->json('code'))->toBe(FakeErrors::DUPLICATE_NUMBER)
        ->and($this->fake->records('creditnotes'))->toHaveCount(1);
});

it('validates the customer, lines, item and tax of an invoice', function () {
    $contact = azohoContact();

    expect(azohoInvoice('404')->status())->toBe(400)
        ->and(azohoInvoice($contact['contact_id'], ['line_items' => []])->status())->toBe(400)
        ->and(azohoInvoice($contact['contact_id'], ['line_items' => [['item_id' => '1', 'rate' => 1]]])->status())->toBe(400)
        ->and(azohoInvoice($contact['contact_id'], ['line_items' => [['name' => 'X', 'rate' => 1, 'tax_id' => '1']]])->status())->toBe(400)
        ->and(azohoInvoice($contact['contact_id'], ['line_items' => [['name' => 'X', 'rate' => 1, 'quantity' => 0]]])->status())->toBe(400)
        ->and($this->fake->records('invoices'))->toBe([]);
});

it('takes name, rate and tax of an invoice line from the item', function () {
    $contact = azohoContact();
    $item = azohoPost('/items', ['name' => 'Kettle', 'sku' => 'KET-1', 'rate' => 40, 'tax_id' => AZOHO_VAT_23])->json('item');

    $line = azohoInvoice($contact['contact_id'], ['line_items' => [['item_id' => $item['item_id'], 'quantity' => 1]]])->json('invoice.line_items.0');

    expect($line)->toMatchArray(['item_id' => $item['item_id'], 'name' => 'Kettle', 'rate' => 40.0, 'tax_id' => AZOHO_VAT_23]);
});

it('walks an invoice from draft to sent, partially paid and paid', function () {
    $contact = azohoContact();
    $invoice = azohoInvoice($contact['contact_id'])->json('invoice');
    $id = $invoice['invoice_id'];
    $pay = fn (float $amount) => azohoPost('/customerpayments', [
        'customer_id' => $contact['contact_id'], 'payment_mode' => 'creditcard', 'amount' => $amount, 'date' => '2026-12-07',
        'reference_number' => 'pi_demo', 'invoices' => [['invoice_id' => $id, 'amount_applied' => $amount]],
    ]);

    $beforeSent = $pay(10);
    $sent = azohoPost("/invoices/{$id}/status/sent", []);
    $first = $pay(50);
    $afterFirst = $this->fake->record('invoices', $id);
    $second = $pay(54.55);

    expect($beforeSent->status())->toBe(400)
        ->and($sent->json())->toBe(['code' => 0, 'message' => 'Invoice status has been changed to Sent.'])
        ->and($first->status())->toBe(201)
        ->and($first->json('payment'))->toMatchArray(['payment_number' => '1', 'amount' => 50.0, 'unused_amount' => 0.0, 'payment_mode' => 'creditcard'])
        ->and($afterFirst)->toMatchArray(['status' => 'partially_paid', 'payment_made' => 50.0, 'balance' => 54.55])
        ->and($second->status())->toBe(201)
        ->and($this->fake->record('invoices', $id))->toMatchArray(['status' => 'paid', 'balance' => 0.0])
        ->and($pay(1)->status())->toBe(400);
});

it('records an overpayment as unused amount and rejects applying more than paid', function () {
    $contact = azohoContact();
    $id = azohoInvoice($contact['contact_id'])->json('invoice.invoice_id');
    azohoPost("/invoices/{$id}/status/sent", []);

    $over = azohoPost('/customerpayments', ['customer_id' => $contact['contact_id'], 'payment_mode' => 'banktransfer', 'amount' => 120, 'invoices' => [['invoice_id' => $id, 'amount_applied' => 104.55]]]);
    $tooMuch = azohoPost('/customerpayments', ['customer_id' => $contact['contact_id'], 'payment_mode' => 'banktransfer', 'amount' => 1, 'invoices' => []]);

    expect($over->json('payment.unused_amount'))->toBe(15.45)
        ->and($tooMuch->status())->toBe(201)
        ->and(azohoPost('/customerpayments', ['customer_id' => $contact['contact_id'], 'payment_mode' => '', 'amount' => 1])->status())->toBe(400)
        ->and(azohoPost('/customerpayments', ['customer_id' => '404', 'payment_mode' => 'cash', 'amount' => 1])->status())->toBe(400);
});

it('checks several rows for one invoice against its balance together', function () {
    $contact = azohoContact();
    $id = azohoInvoice($contact['contact_id'])->json('invoice.invoice_id');
    azohoPost("/invoices/{$id}/status/sent", []);

    $twice = azohoPost('/customerpayments', ['customer_id' => $contact['contact_id'], 'payment_mode' => 'cash', 'amount' => 120, 'invoices' => [
        ['invoice_id' => $id, 'amount_applied' => 60],
        ['invoice_id' => $id, 'amount_applied' => 60],
    ]]);
    azohoPost('/customerpayments', ['customer_id' => $contact['contact_id'], 'payment_mode' => 'cash', 'amount' => 84.55, 'invoices' => [['invoice_id' => $id, 'amount_applied' => 84.55]]]);
    $creditId = azohoPost('/creditnotes', [
        'customer_id' => $contact['contact_id'],
        'line_items' => [['name' => 'Kettle', 'rate' => 40.0, 'quantity' => 1, 'tax_id' => AZOHO_VAT_23]],
    ])->json('creditnote.creditnote_id');
    $credits = azohoPost("/creditnotes/{$creditId}/invoices", ['invoices' => [
        ['invoice_id' => $id, 'amount_applied' => 15],
        ['invoice_id' => $id, 'amount_applied' => 15],
    ]]);

    expect($twice->status())->toBe(400)
        ->and($credits->status())->toBe(400)
        ->and($this->fake->records('customerpayments'))->toHaveCount(1)
        ->and($this->fake->record('invoices', $id))->toMatchArray(['balance' => 20.0, 'credits_applied' => 0.0])
        ->and($this->fake->record('creditnotes', $creditId))->toMatchArray(['balance' => 49.2]);
});

it('refuses to apply a payment to another customer invoice', function () {
    $jana = azohoContact();
    $petr = azohoContact(['contact_name' => 'Petr Example', 'contact_persons' => []]);
    $id = azohoInvoice($jana['contact_id'])->json('invoice.invoice_id');
    azohoPost("/invoices/{$id}/status/sent", []);

    $response = azohoPost('/customerpayments', ['customer_id' => $petr['contact_id'], 'payment_mode' => 'cash', 'amount' => 10, 'invoices' => [['invoice_id' => $id, 'amount_applied' => 10]]]);

    expect($response->status())->toBe(400)
        ->and($this->fake->records('customerpayments'))->toBe([]);
});

it('deletes a payment and restores the invoice balance', function () {
    $contact = azohoContact();
    $id = azohoInvoice($contact['contact_id'])->json('invoice.invoice_id');
    azohoPost("/invoices/{$id}/status/sent", []);
    $payment = azohoPost('/customerpayments', ['customer_id' => $contact['contact_id'], 'payment_mode' => 'cash', 'amount' => 104.55, 'invoices' => [['invoice_id' => $id, 'amount_applied' => 104.55]]])->json('payment');

    $deleted = ($this->api)()->delete('/customerpayments/' . $payment['payment_id'] . '?organization_id=' . FakeZohoBooks::ORGANIZATION_ID);

    expect($deleted->json('code'))->toBe(0)
        ->and($this->fake->record('invoices', $id))->toMatchArray(['status' => 'sent', 'balance' => 104.55, 'payment_made' => 0.0]);
});

it('voids an unpaid invoice, refuses to void a paid one and converts void back to draft', function () {
    $contact = azohoContact();
    $unpaid = azohoInvoice($contact['contact_id'])->json('invoice.invoice_id');
    $paid = azohoInvoice($contact['contact_id'])->json('invoice.invoice_id');
    azohoPost("/invoices/{$unpaid}/status/sent", []);
    azohoPost("/invoices/{$paid}/status/sent", []);
    azohoPost('/customerpayments', ['customer_id' => $contact['contact_id'], 'payment_mode' => 'cash', 'amount' => 5, 'invoices' => [['invoice_id' => $paid, 'amount_applied' => 5]]]);

    $void = azohoPost("/invoices/{$unpaid}/status/void", []);
    $refused = azohoPost("/invoices/{$paid}/status/void", []);

    expect($void->json('code'))->toBe(0)
        ->and($this->fake->record('invoices', $unpaid))->toMatchArray(['status' => 'void', 'balance' => 0.0])
        ->and($refused->status())->toBe(400)
        ->and($refused->json('code'))->toBe(FakeErrors::INVALID_STATE)
        ->and(azohoPost("/invoices/{$unpaid}/status/sent", [])->status())->toBe(400)
        ->and(($this->api)()->put("/invoices/{$unpaid}?organization_id=" . FakeZohoBooks::ORGANIZATION_ID, ['notes' => 'x'])->status())->toBe(400)
        ->and(azohoPost("/invoices/{$unpaid}/status/draft", [])->json('code'))->toBe(0)
        ->and($this->fake->record('invoices', $unpaid))->toMatchArray(['status' => 'draft', 'balance' => 104.55])
        ->and(azohoPost("/invoices/{$paid}/status/draft", [])->status())->toBe(400);
});

it('updates a draft invoice and recomputes it, and deletes an unpaid one', function () {
    $contact = azohoContact();
    $id = azohoInvoice($contact['contact_id'])->json('invoice.invoice_id');

    $updated = ($this->api)()->put("/invoices/{$id}?organization_id=" . FakeZohoBooks::ORGANIZATION_ID, [
        'line_items' => [['name' => 'Kettle', 'rate' => 10.0, 'quantity' => 1]],
    ])->json('invoice');
    $deleted = ($this->api)()->delete("/invoices/{$id}?organization_id=" . FakeZohoBooks::ORGANIZATION_ID);

    expect($updated)->toMatchArray(['invoice_number' => 'INV-000001', 'total' => 10.0, 'balance' => 10.0, 'status' => 'draft'])
        ->and($deleted->json('code'))->toBe(0)
        ->and(($this->api)()->get("/invoices/{$id}", azohoOrg())->status())->toBe(404);
});

it('lists invoices by reference, status and modification time with pagination', function () {
    $contact = azohoContact();

    foreach (range(1, 5) as $n) {
        azohoInvoice($contact['contact_id'], ['reference_number' => "ORD-{$n}"]);
        $this->fake->advance(60);
    }

    $page1 = ($this->api)()->get('/invoices', azohoOrg() + ['per_page' => 2, 'page' => 1]);
    $page3 = ($this->api)()->get('/invoices', azohoOrg() + ['per_page' => 2, 'page' => 3]);
    $ascending = ($this->api)()->get('/invoices', azohoOrg() + ['sort_column' => 'created_time', 'sort_order' => 'A']);

    expect($page1->json('invoices.*.reference_number'))->toBe(['ORD-5', 'ORD-4'])
        ->and($page1->json('page_context'))->toMatchArray(['page' => 1, 'per_page' => 2, 'has_more_page' => true])
        ->and($page3->json('invoices.*.reference_number'))->toBe(['ORD-1'])
        ->and($page3->json('page_context.has_more_page'))->toBeFalse()
        ->and($ascending->json('invoices.0.reference_number'))->toBe('ORD-1')
        ->and(($this->api)()->get('/invoices', azohoOrg() + ['reference_number' => 'ORD-3'])->json('invoices'))->toHaveCount(1)
        ->and(($this->api)()->get('/invoices', azohoOrg() + ['status' => 'draft'])->json('invoices'))->toHaveCount(5)
        ->and(($this->api)()->get('/invoices', azohoOrg() + ['last_modified_time' => '2026-12-07T10:03:00+0000'])->json('invoices.*.reference_number'))->toBe(['ORD-5', 'ORD-4'])
        ->and(($this->api)()->get('/invoices', azohoOrg() + ['per_page' => 500])->json('page_context.per_page'))->toBe(200);
});

it('applies a credit note to an invoice and refunds the rest', function () {
    $contact = azohoContact();
    $invoiceId = azohoInvoice($contact['contact_id'])->json('invoice.invoice_id');
    azohoPost("/invoices/{$invoiceId}/status/sent", []);

    $creditNote = azohoPost('/creditnotes', [
        'customer_id' => $contact['contact_id'], 'invoice_id' => $invoiceId, 'reference_number' => 'RET-1',
        'line_items' => [['name' => 'Kettle', 'rate' => 40.0, 'quantity' => 1, 'tax_id' => AZOHO_VAT_23]],
    ])->json('creditnote');
    $id = $creditNote['creditnote_id'];

    $apply = azohoPost("/creditnotes/{$id}/invoices", ['invoices' => [['invoice_id' => $invoiceId, 'amount_applied' => 30.0]]]);
    $refund = azohoPost("/creditnotes/{$id}/refunds", ['date' => '2026-12-07', 'amount' => 19.2, 'refund_mode' => 'creditcard', 'reference_number' => 're_demo']);

    expect($creditNote)->toMatchArray(['creditnote_number' => 'CN-00001', 'status' => 'open', 'total' => 49.2, 'balance' => 49.2])
        ->and($apply->json('message'))->toBe('Credits have been applied to the invoice(s).')
        ->and($apply->json('apply_to_invoices.invoices.0.amount_applied'))->toBe(30.0)
        ->and($this->fake->record('invoices', $invoiceId))->toMatchArray(['status' => 'partially_paid', 'credits_applied' => 30.0, 'balance' => 74.55])
        ->and($refund->status())->toBe(201)
        ->and($refund->json('creditnote_refund'))->toMatchArray(['creditnote_id' => $id, 'amount' => 19.2])
        ->and($this->fake->record('creditnotes', $id))->toMatchArray(['status' => 'closed', 'balance' => 0.0])
        ->and(($this->api)()->get("/creditnotes/{$id}/refunds", azohoOrg())->json('creditnote_refunds'))->toHaveCount(1)
        ->and(azohoPost("/creditnotes/{$id}/refunds", ['amount' => 1])->status())->toBe(400)
        ->and(azohoPost("/creditnotes/{$id}/status/void", [])->status())->toBe(400)
        ->and(azohoPost("/invoices/{$invoiceId}/status/void", [])->status())->toBe(400);
});

it('voids an unused credit note and moves it between draft and open', function () {
    $contact = azohoContact();
    $id = azohoPost('/creditnotes', ['customer_id' => $contact['contact_id'], 'line_items' => [['name' => 'Goodwill', 'rate' => 5.0]]])->json('creditnote.creditnote_id');

    $draft = azohoPost("/creditnotes/{$id}/status/draft", []);
    $applyFromDraft = azohoPost("/creditnotes/{$id}/invoices", ['invoices' => []]);
    $open = azohoPost("/creditnotes/{$id}/status/open", []);
    $void = azohoPost("/creditnotes/{$id}/status/void", []);

    expect($draft->json('code'))->toBe(0)
        ->and($applyFromDraft->status())->toBe(400)
        ->and($open->json('code'))->toBe(0)
        ->and($void->json('code'))->toBe(0)
        ->and($this->fake->record('creditnotes', $id))->toMatchArray(['status' => 'void', 'balance' => 0.0]);
});

it('accepts the classic JSONString form body', function () {
    $response = (test()->api)()->asForm()->post('/contacts?organization_id=' . FakeZohoBooks::ORGANIZATION_ID, [
        'JSONString' => json_encode(['contact_name' => 'Form Customer']),
    ]);

    expect($response->status())->toBe(201)
        ->and($response->json('contact.contact_name'))->toBe('Form Customer')
        ->and($this->fake->lastCall()->body)->toBe(['contact_name' => 'Form Customer']);
});

it('answers an unknown route with 404 Invalid URL and still journals it', function () {
    $response = ($this->api)()->get('/salesorders', azohoOrg());
    $status = azohoPost('/invoices/1/status/teleport', []);

    expect($response->status())->toBe(404)
        ->and($response->json('code'))->toBe(FakeErrors::INVALID_URL)
        ->and($status->status())->toBe(404)
        ->and($this->fake->lastCall()->path)->toBe('/books/v3/invoices/1/status/teleport');
});
