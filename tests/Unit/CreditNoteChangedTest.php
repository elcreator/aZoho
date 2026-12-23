<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aZoho\Refunds\CreditNoteDiscovery;

function azohoChangedDetail(array $overrides = []): array
{
    return $overrides + ['creditnote_number' => 'CN-00001', 'customer_id' => '7001', 'reference_number' => 'REFUND-1', 'status' => 'closed',
        'currency_code' => 'eur', 'total' => 123.0, 'balance' => 0.0, 'date' => '2026-12-12', 'invoice_id' => '5001',
        'invoices_credited' => [['invoice_id' => '5001', 'amount_applied' => 23.0]],
        'line_items' => [['line_item_id' => '1', 'tax_id' => 't23', 'tax_name' => 'VAT', 'tax_percentage' => 23.0, 'item_total' => 100.0]],
        'taxes' => [['tax_id' => 't23', 'tax_name' => 'VAT', 'tax_amount' => 23.0]]];
}

/** The row as MySQL or PostgreSQL return it: decimals padded to their scale. */
function azohoChangedRow(): object
{
    $detail = azohoChangedDetail();
    $applied = json_encode(Elcreator\aZoho\Refunds\CreditNoteReconciler::applied($detail), JSON_THROW_ON_ERROR);

    return (object) ['number' => 'CN-00001', 'customer_id' => '7001', 'reference' => 'REFUND-1', 'status' => 'closed', 'currency' => 'EUR',
        'total' => '123.0000', 'balance' => '0.0000', 'issued_on' => '2026-12-12', 'invoice_id' => '5001', 'applied' => $applied,
        'taxes' => CreditNoteDiscovery::taxes($detail)];
}

it('takes a credit note Zoho answers as the status check stored it as unchanged, with padded decimals', function () {
    expect(CreditNoteDiscovery::changed(azohoChangedRow(), azohoChangedDetail()))->toBeFalse();
});

it('takes a credit note changed in Zoho since the status check as changed', function (array $overrides) {
    expect(CreditNoteDiscovery::changed(azohoChangedRow(), azohoChangedDetail($overrides)))->toBeTrue();
})->with([
    'total' => [['total' => 100.0]],
    // A refund added in Zoho lowers the balance.
    'balance' => [['balance' => 23.0]],
    'issue day' => [['date' => '2026-12-14']],
    'status' => [['status' => 'void']],
    'applied' => [['invoices_credited' => [['invoice_id' => '5001', 'amount_applied' => 50.0]]]],
    // The same total, at another rate or split otherwise between the rates: the comparison checks the tax by rate.
    'tax rate' => [['line_items' => [['line_item_id' => '1', 'tax_id' => 't23', 'tax_name' => 'VAT', 'tax_percentage' => 20.0, 'item_total' => 100.0]]]],
    'tax amount' => [['taxes' => [['tax_id' => 't23', 'tax_name' => 'VAT', 'tax_amount' => 20.0], ['tax_id' => 't0', 'tax_name' => 'Zero', 'tax_amount' => 3.0]]]],
]);

it('takes a credit note the status check read before it stored the taxes as changed, so it is read again', function () {
    $row = azohoChangedRow();
    $row->taxes = null;

    expect(CreditNoteDiscovery::changed($row, azohoChangedDetail()))->toBeTrue()
        ->and(CreditNoteDiscovery::changed($row, azohoChangedDetail(['line_items' => [], 'taxes' => []])))->toBeTrue();
});

it('takes the lines Zoho answers in another order, with the same tax by rate, as unchanged', function () {
    $detail = azohoChangedDetail(['taxes' => [['tax_id' => 't23', 'tax_name' => 'VAT', 'tax_amount' => 20.0], ['tax_id' => 't0', 'tax_name' => 'Zero', 'tax_amount' => 0.0]],
        'line_items' => [['tax_id' => 't23', 'tax_percentage' => 23.0], ['tax_id' => 't0', 'tax_percentage' => 0.0]]]);
    $row = azohoChangedRow();
    $row->taxes = CreditNoteDiscovery::taxes($detail);

    expect(CreditNoteDiscovery::changed($row, ['taxes' => array_reverse($detail['taxes'])] + $detail))->toBeFalse();
});
