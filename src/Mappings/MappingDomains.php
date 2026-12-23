<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Mappings;

use Elcreator\aZoho\Contacts\Countries;
use Elcreator\aZoho\Contacts\ContactPayload;
use Elcreator\aZoho\Organization\OrganizationService;
use Elcreator\aZoho\Vouchers\VoucherLines;
use Elcreator\aZoho\Vouchers\VoucherUses;

/**
 * The mapping domains of aZoho (§12.1), stored in the kernel's `afina_mappings`, and the checks an
 * import runs on them. `check()` refuses what is malformed (an error) and flags Zoho ids that the
 * organization snapshot does not list (a warning, an error with `--strict`).
 */
final class MappingDomains
{
    public const PAYMENT_MODE = 'payment_mode';
    public const DEPOSIT_ACCOUNT = 'azoho.deposit_account';
    public const FEE_ACCOUNT = 'azoho.fee_account';
    public const VOUCHER_ACCOUNT = 'azoho.voucher_account';
    public const VOUCHER_TREATMENT = 'azoho.voucher_treatment';
    public const TAX = 'azoho.tax';
    public const TAX_CODE = 'azoho.tax_code';
    public const TAX_RATE = 'azoho.tax_rate';
    public const TAX_CLASS = 'azoho.tax_class';
    public const ITEM = 'azoho.item';
    public const CURRENCY = 'azoho.currency';
    public const COUNTRY = 'azoho.country';
    public const LANGUAGE = 'azoho.language';
    public const TEMPLATE = 'azoho.template';
    public const ACCOUNT = 'azoho.account';
    public const ROUTE = 'azoho.route';
    public const TRIGGER = 'azoho.trigger';
    public const PROFORMA = 'azoho.proforma';

    /** Domain => target type: `id` (a Zoho id or name), `json` (an object), or a list of allowed values. */
    public const ALL = [
        self::PAYMENT_MODE => 'id',
        self::DEPOSIT_ACCOUNT => 'id',
        self::FEE_ACCOUNT => 'id',
        self::VOUCHER_ACCOUNT => 'id',
        self::VOUCHER_TREATMENT => VoucherUses::DECISIONS,
        self::TAX => 'json',
        self::TAX_CODE => 'json',
        self::TAX_RATE => 'json',
        self::TAX_CLASS => 'id',
        self::ITEM => 'id',
        self::CURRENCY => 'id',
        self::COUNTRY => 'country',
        self::LANGUAGE => 'id',
        self::TEMPLATE => 'id',
        self::ACCOUNT => 'id',
        self::ROUTE => 'id',
        self::TRIGGER => ['on_order', 'on_payment', 'on_shipment', 'on_completion', 'manual'],
        self::PROFORMA => ['none', 'retainer', 'estimate'],
    ];

    /** Purposes of `azoho.account` (§14.4). */
    public const ACCOUNT_PURPOSES = ['shipping', 'adhoc', 'adjustment', 'rounding', 'refund_line', 'advance', VoucherLines::PROMOTIONAL_ITEM, VoucherLines::SINGLE_PURPOSE_ITEM];

    /** Domain => regular expression its source keys must match; other domains take any key. */
    private const KEYS = [
        self::ITEM => '~^(sku:.+|product:\d+)$~',
        self::TAX_CLASS => '~^(sku:.+|product:\d+|category:\d+|default)$~',
        // {country}|{tax class}|{customer kind}|{line kind}, `*` anywhere (§13.4); `document` rows are document-level.
        self::TAX => '~^([A-Z]{2}|\*)\|[^|]+\|(b2c|b2b_domestic|b2b_eu|b2b_non_eu|\*)\|(product|service|shipping|advance|refund|adjustment|document|\*)$~',
        self::TAX_RATE => '~^[A-Z]{2}\|\d+\.\d{2}$~',
        self::CURRENCY => '~^[A-Z]{3}$~',
        self::ROUTE => '~^(order:.+|domain:.+|country:[A-Z]{2}|currency:[A-Z]{3}|default)$~',
        self::TRIGGER => '~^.+$~',
        self::PROFORMA => '~^.+$~',
        self::VOUCHER_ACCOUNT => '~^(single_purpose|multi_purpose|customer_credit|\*)$~',
        // aFina's payment id: a decision is about one payment.
        self::VOUCHER_TREATMENT => '~^[^*]+$~',
    ];

    private const MAX_KEY = 191;
    private const MAX_ID = 191;

    /** Domain => [snapshot section, id field] for the snapshot check. */
    private const SNAPSHOT = [
        self::CURRENCY => ['currencies', 'currency_id'],
        self::DEPOSIT_ACCOUNT => ['accounts', 'account_id'],
        self::FEE_ACCOUNT => ['accounts', 'account_id'],
        self::VOUCHER_ACCOUNT => ['accounts', 'account_id'],
        self::TEMPLATE => ['templates', 'template_id'],
    ];

    public static function known(string $domain): bool
    {
        return array_key_exists($domain, self::ALL);
    }

    /**
     * @param array<string, mixed>|null $snapshot the connection's `org_snapshot`, null when there is none
     * @param list<string> $connectionKeys keys of the Zoho connections, for `azoho.route`
     * @return array{error: ?string, warning: ?string}
     */
    public static function check(string $domain, string $key, mixed $target, ?array $snapshot = null, array $connectionKeys = []): array
    {
        $error = static fn (string $message) => ['error' => $message, 'warning' => null];
        $type = self::ALL[$domain] ?? null;

        if ($type === null) {
            return $error("unknown domain {$domain}");
        }

        if ($key === '' || strlen($key) > self::MAX_KEY || preg_match('/[\x00-\x1F\x7F]/', $key) === 1) {
            return $error('the source key is empty, too long or holds control characters');
        }

        if (isset(self::KEYS[$domain]) && preg_match(self::KEYS[$domain], $key) !== 1) {
            return $error("the source key {$key} does not fit the domain");
        }

        if ($domain === self::ACCOUNT && !in_array($key, self::ACCOUNT_PURPOSES, true)) {
            return $error('the purpose is one of ' . implode(', ', self::ACCOUNT_PURPOSES));
        }

        if ($type === 'json') {
            if (!is_array($target) || $target === [] || array_is_list($target)) {
                return $error('the target is a JSON object');
            }

            $unreachable = $domain === self::TAX && !self::taxKeyReachable($key) ? "no tax lookup ever reaches the key {$key} (section 13.4 order)" : null;

            return ['error' => null, 'warning' => $unreachable ?? self::taxWarning($target, $snapshot)];
        }

        if (!is_string($target) && !is_int($target)) {
            return $error('the target is text');
        }

        $target = (string) $target;

        if (trim($target) === '' || strlen($target) > self::MAX_ID || preg_match('/[\x00-\x1F\x7F]/', $target) === 1) {
            return $error('the target is empty, too long or holds control characters');
        }

        if (is_array($type)) {
            return in_array($target, $type, true) ? ['error' => null, 'warning' => null] : $error('the target is one of ' . implode(', ', $type));
        }

        if ($type === 'country') {
            return Countries::isIso2($target) ? ['error' => null, 'warning' => null] : $error('the target is an ISO 3166-1 alpha-2 code');
        }

        return ['error' => null, 'warning' => self::idWarning($domain, $target, $snapshot, $connectionKeys)];
    }

    /** @param list<string> $connectionKeys */
    private static function idWarning(string $domain, string $target, ?array $snapshot, array $connectionKeys): ?string
    {
        if ($domain === self::ROUTE) {
            return in_array($target, $connectionKeys, true) ? null : "no Zoho connection has the key {$target}";
        }

        if ($domain === self::LANGUAGE) {
            return in_array($target, ContactPayload::LANGUAGES, true) ? null : "{$target} is not a Zoho portal language";
        }

        if ($domain === self::PAYMENT_MODE && $snapshot !== null) {
            $modes = is_array($snapshot['payment_modes'] ?? null) ? $snapshot['payment_modes'] : OrganizationService::PAYMENT_MODES;

            return in_array($target, $modes, true) ? null : "{$target} is not a standard Zoho payment mode";
        }

        if (!isset(self::SNAPSHOT[$domain]) || $snapshot === null) {
            return null;
        }

        [$section, $field] = self::SNAPSHOT[$domain];
        $ids = self::ids($snapshot, $section, $field);

        return $ids === null || in_array($target, $ids, true) ? null : "the organization snapshot lists no {$field} {$target}";
    }

    /**
     * Whether a well-formed `azoho.tax` key is one of the §13.4 lookup levels. The customer kind is a
     * wildcard only in `*|*|*|*` and `*|*|*|document`, so a key such as `SK|*|*|shipping` never matches.
     */
    public static function taxKeyReachable(string $key): bool
    {
        $parts = explode('|', $key) + ['', '', '', ''];
        $mask = implode('', array_map(static fn (string $part) => $part === '*' ? '*' : 'S', array_slice($parts, 0, 4)));

        if ($parts[3] === 'document') {
            return $parts[1] === '*' && in_array(substr($mask, 0, 3), ['S*S', '**S', '***'], true);
        }

        return in_array($mask, ['SSSS', 'SSS*', 'S*SS', 'S*S*', '*SS*', '**S*', '****'], true);
    }

    /** @param array<string, mixed> $target */
    private static function taxWarning(array $target, ?array $snapshot): ?string
    {
        $taxId = $target['tax_id'] ?? null;
        $ids = $snapshot === null ? null : self::ids($snapshot, 'taxes', 'tax_id');

        if ($ids === null || $taxId === null || $taxId === '') {
            return null;
        }

        return in_array((string) $taxId, $ids, true) ? null : "the organization snapshot lists no tax_id {$taxId}";
    }

    /** @return list<string>|null null when the snapshot has no such section, or Zoho refused it */
    private static function ids(array $snapshot, string $section, string $field): ?array
    {
        if (!is_array($snapshot[$section] ?? null) || isset($snapshot['unavailable'][$section])) {
            return null;
        }

        return array_values(array_map(static fn ($row) => (string) ($row[$field] ?? ''), array_filter($snapshot[$section], 'is_array')));
    }
}
