<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Tax;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aZoho\Exceptions\MappingException;
use Elcreator\aZoho\Exceptions\TaxMappingException;
use Elcreator\aZoho\Support\Settings;

/**
 * The customer kind from configuration (§13.3), never a tax judgment:
 *
 * - `never` (default): always B2C;
 * - `vat_present`: a VAT id makes the customer B2B;
 * - `vat_validated`: B2B only when the validated flag (§13.6) is strictly true, else B2C.
 *
 * A B2B customer is domestic in the organization's country, EU in another `tax.eu_countries`
 * member, else non-EU.
 */
final class CustomerKindClassifier
{
    public const MODES = ['never', 'vat_present', 'vat_validated'];

    /** The default `tax.vat_validated_path`; the kernel snapshot carries it as `customer.vat_validated` (aFina K40). */
    public const DEFAULT_VALIDATED_PATH = 'user_info.vat_validated';

    /** @param array<string, mixed> $package `cms.settings.aZoho` */
    public function __construct(private readonly array $package)
    {
    }

    /**
     * @throws TaxMappingException UNMAPPED for an unknown `tax.b2b_detection`
     * @throws MappingException COUNTRY for a B2B customer without a billing country
     */
    public function classify(Connection $connection, string $orgCountry, string $customerCountry, ?string $taxId, bool $validated): CustomerKind
    {
        $mode = Settings::get($connection, $this->package, 'tax.b2b_detection', 'never');

        if (!in_array($mode, self::MODES, true)) {
            throw new TaxMappingException(TaxMappingException::UNMAPPED, 'tax.b2b_detection is not one of ' . implode(', ', self::MODES) . '.', [
                'setting' => 'tax.b2b_detection',
            ]);
        }

        if ($mode === 'never' || $taxId === null || ($mode === 'vat_validated' && !$validated)) {
            return CustomerKind::B2C;
        }

        if ($customerCountry === '') {
            throw new MappingException(MappingException::COUNTRY, 'A B2B customer needs a billing country to tell domestic, EU and non-EU apart.', ['setting' => 'tax.b2b_detection']);
        }

        if ($customerCountry === $orgCountry) {
            return CustomerKind::B2B_DOMESTIC;
        }

        $eu = Settings::get($connection, $this->package, 'tax.eu_countries', []);

        return is_array($eu) && in_array($customerCountry, $eu, true) ? CustomerKind::B2B_EU : CustomerKind::B2B_NON_EU;
    }

    /** The VAT id without whitespace, upper-cased; null when empty. */
    public static function normalizeTaxId(?string $taxId): ?string
    {
        $taxId = strtoupper((string) preg_replace('/\s+/u', '', (string) $taxId));

        return $taxId === '' ? null : $taxId;
    }

    /**
     * The validated flag at `tax.vat_validated_path`, strictly `true`. The default path is the
     * snapshot's `customer.vat_validated`; another path is read from the snapshot array, where
     * `user_info.` stands for the scalar `contact` fields.
     */
    public function validated(OrderSnapshot $order, Connection $connection): bool
    {
        $path = Settings::get($connection, $this->package, 'tax.vat_validated_path', self::DEFAULT_VALIDATED_PATH);

        if (!is_string($path) || $path === '' || $path === self::DEFAULT_VALIDATED_PATH) {
            return $order->customer?->vatValidated === true;
        }

        $value = $order->toArray();

        foreach (explode('.', str_starts_with($path, 'user_info.') ? 'contact.' . substr($path, 10) : $path) as $part) {
            $value = is_array($value) && array_key_exists($part, $value) ? $value[$part] : null;
        }

        return $value === true;
    }
}
