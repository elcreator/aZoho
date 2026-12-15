<?php

// SPDX-License-Identifier: GPL-3.0-or-later

use Elcreator\aZoho\Support\Decimal;

it('rounds half up, away from zero', function (string $value, int $precision, string $rounded) {
    expect(Decimal::round($value, $precision))->toBe($rounded);
})->with([
    ['1.005', 2, '1.01'],
    ['1.00499', 2, '1.00'],
    ['-1.005', 2, '-1.01'],
    ['-0.004', 2, '0.00'],
    ['10.5', 0, '11'],
    ['19.9905', 3, '19.991'],
]);

it('adds and multiplies without float error', function () {
    expect(Decimal::add('0.1', '0.2'))->toBe('0.300000')
        ->and(Decimal::cmp(Decimal::mul('19.99', '3'), '59.97'))->toBe(0)
        ->and(Decimal::cmp(Decimal::abs('-0.05'), '0.05'))->toBe(0)
        ->and(Decimal::of(123.45))->toBe('123.450000')
        ->and(Decimal::of('abc'))->toBe('0')
        ->and(Decimal::of(null))->toBe('0');
});
