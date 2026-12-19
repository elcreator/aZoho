<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Support;

use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\Money;

/** Amounts of Zoho as minor units, exactly or not at all. */
final class Minor
{
    /** Null for what is no number, for a currency aFina does not know and for parts smaller than the currency has. */
    public static function of(mixed $amount, string $currency): ?int
    {
        $exponent = CurrencyTable::exponent(strtoupper($currency));

        if ($exponent === null || !(is_int($amount) || is_float($amount) || is_string($amount)) || !is_numeric($amount) || abs((float) $amount) > 1e12) {
            return null;
        }

        $plain = Decimal::of($amount);
        $rounded = Decimal::round($plain, $exponent);

        // Decimal::of() reads what it does not know, such as 1e3, as 0.
        return Decimal::cmp($plain, $rounded) !== 0 || (Decimal::cmp($plain, '0') === 0 && (float) $amount !== 0.0) ? null
            : Money::fromDecimalString($rounded, strtoupper($currency))->amount_minor;
    }

    public static function text(?int $minor, ?string $currency): string
    {
        return $minor === null || $currency === null ? '?' : (new Money($minor, $currency))->toDecimalString() . ' ' . $currency;
    }
}
