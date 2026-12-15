<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Support;

/** Money arithmetic on decimal strings (§14.6): scale 6 inside, half-up rounding, no floats. */
final class Decimal
{
    public const SCALE = 6;

    public static function add(string ...$values): string
    {
        return array_reduce($values, static fn (string $sum, string $value) => bcadd($sum, self::of($value), self::SCALE), '0');
    }

    public static function sub(string $a, string $b): string
    {
        return bcsub(self::of($a), self::of($b), self::SCALE);
    }

    public static function mul(string $a, string $b): string
    {
        return bcmul(self::of($a), self::of($b), self::SCALE);
    }

    public static function abs(string $value): string
    {
        return ltrim(self::of($value), '-');
    }

    public static function cmp(string $a, string $b): int
    {
        return bccomp(self::of($a), self::of($b), self::SCALE);
    }

    /** Half-up, away from zero on a tie: -0.005 is -0.01. Never returns "-0.00". */
    public static function round(string $value, int $precision): string
    {
        $value = self::of($value);
        $half = '0.' . str_repeat('0', $precision) . '5';
        $rounded = bcadd(self::abs($value), $half, $precision);

        return str_starts_with($value, '-') && bccomp($rounded, '0', $precision) !== 0 ? '-' . $rounded : $rounded;
    }

    /** A number Zoho sent or the config holds, as a plain decimal string; anything else is 0. */
    public static function of(mixed $value): string
    {
        if (is_float($value)) {
            $value = number_format($value, self::SCALE, '.', '');
        }

        $value = is_int($value) || is_string($value) ? trim((string) $value) : '0';

        return preg_match('/^-?\d+(\.\d+)?$/D', $value) === 1 ? $value : '0';
    }
}
