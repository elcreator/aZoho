<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aZoho\Refunds\CreditNoteReconciler;

it('keys a tax by its rate without losing integer zeros', function (mixed $percentage, string $key) {
    $document = [
        'line_items' => [['tax_id' => 't1', 'tax_percentage' => $percentage]],
        'taxes' => [['tax_id' => 't1', 'tax_name' => 'VAT', 'tax_amount' => '1.00']],
    ];

    expect(array_keys(CreditNoteReconciler::rates($document)))->toBe([$key]);
})->with([
    ['20', '20%'],
    [20, '20%'],
    ['20.0', '20%'],
    [20.0, '20%'],
    ['20.50', '20.5%'],
    [20.5, '20.5%'],
    ['0', '0%'],
    [0, '0%'],
    ['0.0', '0%'],
    ['7.5', '7.5%'],
    [7.5, '7.5%'],
    ['100', '100%'],
    ['10', '10%'],
]);
