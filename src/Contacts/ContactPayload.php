<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Contacts;

use Elcreator\aFina\Commerce\OrderCustomer;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aZoho\Exceptions\MappingException;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Mappings\Mappings;
use Elcreator\aZoho\Support\Settings;

/**
 * The `POST /contacts` body of an order's customer (§11.3), from the kernel snapshot's
 * `customer` and `billingAddress` (aFina K40). Every mapping is resolved here, before any
 * operation is opened, so a missing one parks the order without a request.
 */
final class ContactPayload
{
    /** Zoho portal languages (§11.3, verified); others become `en`. */
    public const LANGUAGES = ['de', 'en', 'es', 'fr', 'it', 'ja', 'nl', 'pt', 'pt_br', 'sv', 'zh', 'en_gb'];

    /** Longest contact name sent (to verify). */
    public const MAX_NAME = 200;

    /** @param array<string, mixed> $package `cms.settings.aZoho` */
    public function __construct(private readonly Mappings $mappings, private readonly array $package)
    {
    }

    /**
     * @param array<string, mixed> $taxFields contact fields of the tax decision (§13), kept when allowlisted
     * @return array<string, mixed>
     * @throws MappingException CURRENCY, COUNTRY
     */
    public function build(OrderSnapshot $order, ContactIdentity $identity, Connection $connection, array $taxFields = [], ?string $nameTag = null): array
    {
        $currency = strtoupper($order->currency);
        $currencyId = $this->mappings->resolve(MappingDomains::CURRENCY, $currency, $connection);

        if (!is_string($currencyId) && !is_int($currencyId) || (string) $currencyId === '') {
            throw new MappingException(MappingException::CURRENCY, "No azoho.currency mapping for {$currency}.", ['currency' => $currency]);
        }

        $customer = $order->customer;
        $company = self::text($customer?->company ?? $order->billingAddress?->company);
        $business = $customer?->type === OrderCustomer::COMPANY || $company !== null || self::text($customer?->vatId) !== null;
        $allow = $this->setting($connection, 'contacts.tax_field_allowlist', []);
        $allow = is_array($allow) ? $allow : [];

        $payload = array_filter([
            'contact_name' => $this->name($order, $identity, $connection, $business ? $company : null, $nameTag),
            'company_name' => $company,
            'contact_type' => 'customer',
            'customer_sub_type' => $business ? 'business' : 'individual',
            'currency_id' => (string) $currencyId,
            'contact_persons' => $this->persons($order, $identity),
            'billing_address' => $this->address($order, $connection),
            'language_code' => $this->language($order->lang, $connection),
            'notes' => $identity->note(),
        ], static fn ($v) => $v !== null && $v !== []);

        $tax = array_filter(['vat_reg_no' => self::text($customer?->vatId)] + $taxFields, static fn ($v) => $v !== null && $v !== '');
        $payload += array_intersect_key($tax, array_flip($allow));
        $custom = $this->setting($connection, 'contacts.custom_field_evo_key');

        if (is_string($custom) && $custom !== '') {
            $payload['custom_fields'] = [['api_name' => $custom, 'value' => $identity->localType . ':' . $identity->localId]];
        }

        return $payload;
    }

    /** sha256 of a billing address, to tell whether it changed since it was pushed (§11.5). */
    public static function addressHash(?array $address): ?string
    {
        if ($address === null || $address === []) {
            return null;
        }

        ksort($address);

        return hash('sha256', json_encode($address, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** @return array<string, string>|null */
    public function address(OrderSnapshot $order, Connection $connection): ?array
    {
        $address = $order->billingAddress;

        if ($address === null) {
            return null;
        }

        $strategy = (string) $this->setting($connection, 'country.fallback_strategy', 'fail');
        $country = (new Countries($this->mappings, in_array($strategy, Countries::STRATEGIES, true) ? $strategy : 'fail'))
            ->resolve($address->country, $address->countryText, $connection, $order->domain, $order->lang);

        $fields = array_filter([
            'attention' => self::text($address->name),
            'address' => self::text($address->line1),
            'street2' => self::text($address->line2),
            'city' => self::text($address->city),
            'state' => self::text($address->region),
            'zip' => self::text($address->postcode),
            // ISO2 here; whether Zoho wants the code or a country name is to verify.
            'country' => $country,
        ], static fn ($v) => $v !== null);

        return $fields === [] ? null : $fields;
    }

    public function language(?string $lang, Connection $connection): ?string
    {
        $lang = self::text($lang);

        if ($lang === null) {
            return null;
        }

        $mapped = $this->mappings->resolve(MappingDomains::LANGUAGE, $lang, $connection);

        if (is_string($mapped) && in_array($mapped, self::LANGUAGES, true)) {
            return $mapped;
        }

        $lang = strtolower(str_replace('-', '_', $lang));

        return in_array($lang, self::LANGUAGES, true) ? $lang : 'en';
    }

    private function name(OrderSnapshot $order, ContactIdentity $identity, Connection $connection, ?string $company, ?string $tag): string
    {
        $contact = $order->contact;
        $person = trim(implode(' ', array_filter(array_map(static fn ($k) => self::text(is_scalar($contact[$k] ?? null) ? (string) $contact[$k] : null),
            ['first_name', 'middle_name', 'last_name']))));
        $name = $company ?? self::text($order->customer?->name) ?? self::text($order->billingAddress?->name)
            ?? ($person !== '' ? $person : null) ?? ($identity->email !== '' ? $identity->email : $identity->note());
        $suffix = ($tag !== null ? " ({$tag})" : '');

        if ((bool) $this->setting($connection, 'contacts.per_currency', true) && (bool) $this->setting($connection, 'contacts.currency_suffix', true)) {
            $suffix .= ' (' . strtoupper($order->currency) . ')';
        }

        return trim(mb_substr(preg_replace('/\s+/u', ' ', $name) ?? $name, 0, self::MAX_NAME - mb_strlen($suffix))) . $suffix;
    }

    /** @return list<array<string, mixed>> */
    private function persons(OrderSnapshot $order, ContactIdentity $identity): array
    {
        $contact = $order->contact;
        $scalar = static fn (string $key) => self::text(is_scalar($contact[$key] ?? null) ? (string) $contact[$key] : null);
        $first = $scalar('first_name');
        $last = $scalar('last_name');

        if ($first === null && $last === null) {
            $first = self::text($order->customer?->name);
        }

        $person = array_filter([
            'first_name' => $first,
            'last_name' => $last,
            'email' => $identity->email !== '' ? $identity->email : null,
            'phone' => self::text($order->customer?->phone ?? $scalar('phone')),
        ], static fn ($v) => $v !== null);

        return $person === [] ? [] : [$person + ['is_primary_contact' => true]];
    }

    private function setting(Connection $connection, string $key, mixed $default = null): mixed
    {
        return Settings::get($connection, $this->package, $key, $default);
    }

    private static function text(?string $value): ?string
    {
        $value = $value === null ? '' : trim($value);

        return $value === '' ? null : $value;
    }
}
