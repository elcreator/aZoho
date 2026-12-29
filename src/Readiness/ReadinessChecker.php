<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Readiness;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Mappings\MappingValue;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Mappings\Mappings;
use Elcreator\aZoho\OAuth\DataCentre;
use Elcreator\aZoho\OAuth\Scopes;
use Elcreator\aZoho\OAuth\ZohoGrant;
use Elcreator\aZoho\Payments\PaymentMethodCodes;
use Elcreator\aZoho\Support\Clock;
use Elcreator\aZoho\Support\Lang;
use Elcreator\aZoho\Support\Settings;
use Elcreator\aZoho\Tax\LineKind;
use Elcreator\aZoho\Tax\MappedTaxResolver;
use Elcreator\aZoho\Tax\TaxResolverInterface;
use Elcreator\aZoho\Vouchers\VoucherLines;
use Elcreator\aZoho\Vouchers\VoucherUses;

/**
 * Whether a connection may start exporting (§26.3). Reads only the connection, its snapshot, the
 * mappings and the settings, stored or about to be. It never calls Zoho and never writes.
 *
 * It decides one thing, switching `export_enabled` on ({@see \Elcreator\aZoho\Connections\ZohoConnectionSource});
 * a running export never asks it. A point that cannot be read counts as missing, except whether the shop can
 * charge for delivery: that is only a warning, as an order that needs the item stops by itself.
 */
final class ReadinessChecker
{
    public const SNAPSHOT_MAX_AGE = 86400;

    private const LISTED = 3;

    /**
     * @param array<string, mixed> $package `cms.settings.aZoho`
     * @param (\Closure(): bool)|null $mailsDecided whether aFina decides about e-mails to buyers, so that `invoice.send_email` has no effect
     */
    public function __construct(
        private readonly ZohoConnections $connections,
        private readonly Mappings $mappings,
        private readonly TaxResolverInterface $taxes,
        private readonly PaymentMethodCodes $methods,
        private readonly DeliveryCharges $deliveries,
        private readonly array $package,
        private readonly Clock $clock,
        private readonly ?\Closure $mailsDecided = null,
    ) {
    }

    /** @param array<string, mixed>|null $fields the whole settings about to be stored (a cleared one is absent); null checks the stored ones */
    public function check(Connection $connection, ?array $fields = null): Readiness
    {
        $proposed = $fields === null ? $connection : self::withConfig($connection, $fields);
        $fields ??= $connection->config();

        return new Readiness([
            $this->item('sign_in', ReadinessItem::FIX_CONNECTION, fn () => $this->signIn($connection, $fields)),
            $this->item('organization', ReadinessItem::FIX_CONNECTION, fn () => $this->organization($connection, $fields)),
            $this->item('snapshot', ReadinessItem::FIX_REFRESH, fn () => $this->snapshot($connection)),
            $this->item('currencies', ReadinessItem::FIX_MAPPINGS, fn () => $this->currencies($proposed)),
            $this->item('payment_methods', ReadinessItem::FIX_MAPPINGS, fn () => $this->paymentMethods($proposed)),
            $this->item('taxes', ReadinessItem::FIX_MAPPINGS, fn () => $this->taxes($proposed)),
            $this->item('accounts', ReadinessItem::FIX_MAPPINGS, fn () => $this->accounts($proposed)),
            ...($this->methods->giftCards() ? [$this->item('gift_cards', ReadinessItem::FIX_MAPPINGS, fn () => $this->giftCards($proposed))] : []),
            ...(($this->mailsDecided !== null && ($this->mailsDecided)() && (bool) Settings::get($connection, $this->package, 'invoice.send_email', false))
                ? [new ReadinessItem('buyer_mails', ReadinessItem::UNCONFIRMED, Lang::get('readiness_buyer_mails_moved'))] : []),
            // Routes are shared rows, which aFina's Mappings tab does not edit: the text names the command.
            $this->item('routing', null, fn () => $this->routing($connection)),
            new ReadinessItem('accountant', ReadinessItem::UNCONFIRMED, Lang::get('readiness_accountant_unconfirmed')),
            new ReadinessItem('deposits', ReadinessItem::UNCONFIRMED, Lang::get('readiness_deposits_unconfirmed')),
        ]);
    }

    /**
     * The connection as it would be with these settings; aFina's read model has no such copy.
     *
     * @param array<string, mixed> $config
     */
    private static function withConfig(Connection $c, array $config): Connection
    {
        return new Connection(...[
            'id' => $c->id(),
            'provider' => $c->provider(),
            'type' => $c->type(),
            'environment' => $c->environment(),
            'accountKey' => $c->accountKey(),
            'status' => $c->status(),
            'config' => $config,
            'configRevision' => $c->configRevision(),
            'credentialsRevision' => $c->credentialsRevision(),
            'configKey' => $c->configKey(),
            'hasCredentials' => $c->hasCredentials(),
            'publicId' => $c->publicId(),
            'managedBy' => $c->managedBy(),
            'capabilities' => $c->capabilities(),
            'syncMode' => $c->syncMode(),
            'pollingOwner' => $c->pollingOwner(),
            'throttledUntil' => $c->throttledUntil(),
            'statusReason' => $c->statusReason(),
            'statusChangedAt' => $c->statusChangedAt(),
            // An older aFina has no provisional account keys.
            ...(method_exists($c, 'accountKeyProvisional') ? ['accountKeyProvisional' => $c->accountKeyProvisional()] : []),
        ]);
    }

    /** @param \Closure(): array{0: ?bool, 1: string, 2?: string} $check met (null: cannot be told, a warning), detail and a fix other than the usual one */
    private function item(string $key, ?string $fix, \Closure $check): ReadinessItem
    {
        try {
            $result = $check();
        } catch (\Throwable $e) {
            // The class only: a message may hold what the failing part read.
            $result = [false, Lang::get('readiness_unreadable', ['error' => (new \ReflectionClass($e))->getShortName()])];
        }

        return $result[0]
            ? new ReadinessItem($key, ReadinessItem::OK, $result[1])
            : new ReadinessItem($key, $result[0] === null ? ReadinessItem::UNCONFIRMED : ReadinessItem::MISSING, $result[1], $result[2] ?? $fix);
    }

    /** @param array<string, mixed> $fields */
    private function signIn(Connection $connection, array $fields): array
    {
        $credentials = $connection->hasCredentials() ? $this->connections->repository()->credentials($connection->id()) : [];

        if (($credentials[ZohoGrant::REFRESH_TOKEN] ?? '') === '') {
            return [false, Lang::get('readiness_sign_in_none')];
        }

        $recorded = (string) ($connection->config()['accounts_server'] ?? '');

        // Scopes Zoho did not list count as granted, as in the connection check.
        if (Scopes::missing(ZohoGrant::scopes($credentials) ?? Scopes::required()) !== []
            || ($recorded !== '' && $recorded !== DataCentre::tryFrom((string) ($fields['data_centre'] ?? ''))?->accountsUrl())) {
            return [false, Lang::get('readiness_sign_in_again')];
        }

        // ConnectionRouter gives orders to an active connection only.
        return $connection->status() === 'active'
            ? [true, Lang::get('readiness_sign_in_ok')]
            : [false, Lang::get('readiness_sign_in_status', ['status' => $connection->status()])];
    }

    /** @param array<string, mixed> $fields */
    private function organization(Connection $connection, array $fields): array
    {
        $chosen = (string) ($fields['organization_id'] ?? '');
        $config = $connection->config();

        if ($chosen === '') {
            return [false, Lang::get('readiness_organization_none')];
        }

        // A choice made in the same save is claimed and read from Zoho only after it.
        if ($chosen !== (string) ($config['organization_id'] ?? '') || ZohoConnections::organizationPending($connection)) {
            return [false, Lang::get('readiness_organization_pending')];
        }

        $name = is_array($config['organization'] ?? null) ? (string) ($config['organization']['name'] ?? '') : '';

        return [true, $name !== '' ? $name : $chosen];
    }

    private function snapshot(Connection $connection): array
    {
        $fetched = $connection->config()['org_snapshot']['fetched_at'] ?? null;
        $at = is_string($fetched) && $fetched !== '' ? strtotime($fetched) : false;

        if ($at === false) {
            return [false, Lang::get('readiness_snapshot_none')];
        }

        $time = gmdate('Y-m-d H:i', $at) . ' UTC';

        return $this->clock->now()->getTimestamp() - $at < self::SNAPSHOT_MAX_AGE
            ? [true, Lang::get('readiness_snapshot_ok', ['time' => $time])]
            : [false, Lang::get('readiness_snapshot_old', ['time' => $time])];
    }

    private function currencies(Connection $connection): array
    {
        $configured = Settings::get($connection, $this->package, 'readiness.currencies', 'auto');
        $base = strtoupper((string) ($connection->config()['organization']['currency_code'] ?? ''));
        $auto = !is_array($configured);

        if ($auto && $base === '') {
            return [false, Lang::get('readiness_currencies_unknown'), ReadinessItem::FIX_REFRESH];
        }

        $wanted = $auto ? [$base] : array_values(array_unique(array_map('strtoupper', array_filter($configured, static fn ($c) => is_string($c) && $c !== ''))));
        $snapshot = is_array($connection->config()['org_snapshot'] ?? null) ? $connection->config()['org_snapshot'] : null;
        $missing = array_values(array_filter($wanted, function (string $currency) use ($connection, $snapshot): bool {
            $id = $this->mappings->resolve(MappingDomains::CURRENCY, $currency, $connection);

            // An id the organization does not have would be refused with the first contact.
            return !is_scalar($id) || trim((string) $id) === '' || MappingDomains::check(MappingDomains::CURRENCY, $currency, $id, $snapshot)['warning'] !== null;
        }));

        return match (true) {
            $missing !== [] => [false, Lang::get('readiness_currencies_missing', ['list' => self::some($missing)])],
            $auto => [true, Lang::get('readiness_currencies_auto', ['list' => $base])],
            default => [true, implode(', ', $wanted)],
        };
    }

    private function paymentMethods(Connection $connection): array
    {
        if (!(bool) Settings::get($connection, $this->package, 'payments.export', true)) {
            return [true, Lang::get('readiness_payment_methods_off')];
        }

        $domains = [MappingDomains::PAYMENT_MODE];

        if (!(bool) Settings::get($connection, $this->package, 'payments.allow_default_account', false)) {
            $domains[] = MappingDomains::DEPOSIT_ACCOUNT;
        }

        $codes = $this->methods->active($connection->environment());
        $missing = [];

        foreach ($domains as $domain) {
            if ($codes === []) {
                // Nothing names the methods, so one row of the domain is the most that can be asked for.
                if (!$this->mappings->anyIn($domain, $connection->id(), $connection->environment()) && !$this->mappings->anyIn($domain, '', $connection->environment())) {
                    $missing[] = $domain . '[*]';
                }

                continue;
            }

            foreach ($codes as $code) {
                $value = $this->mappings->resolve($domain, $code, $connection);

                if (!is_scalar($value) || trim((string) $value) === '') {
                    $missing[] = "{$domain}[{$code}]";
                }
            }
        }

        return match (true) {
            $missing !== [] => [false, Lang::get('readiness_payment_methods_missing', ['list' => self::some($missing)])],
            $codes === [] => [true, Lang::get('readiness_payment_methods_unknown')],
            default => [true, Lang::get('readiness_payment_methods_ok', ['list' => implode(', ', $codes)])],
        };
    }

    /** Only warnings: which kinds of card the shop sells is not known, and an order that needs a mapping stops by itself. */
    private function giftCards(Connection $connection): array
    {
        if ($this->methods->treatmentHidden($connection->id())) {
            return [false, Lang::get('readiness_gift_cards_hidden'), null];
        }

        $given = static fn (mixed $value): bool => is_array($value) ? $value !== [] : is_scalar($value) && trim((string) $value) !== '';
        $exact = fn (string $domain, string $key): bool => $given($this->mappings->exact($domain, $key, $connection->id(), $connection->environment()));
        $wanted = [
            [MappingDomains::ACCOUNT, VoucherLines::PROMOTIONAL_ITEM],
            [MappingDomains::ACCOUNT, VoucherLines::SINGLE_PURPOSE_ITEM],
            [MappingDomains::TAX_CODE, VoucherLines::TAX_KEY],
        ];
        $missing = array_map(static fn (array $row) => "{$row[0]}[{$row[1]}]", array_values(array_filter($wanted, static fn (array $row) => !$exact(...$row))));

        if ((bool) Settings::get($connection, $this->package, 'payments.export', true) && !$exact(MappingDomains::DEPOSIT_ACCOUNT, VoucherUses::SOURCE)) {
            foreach ([VoucherUses::MULTI_PURPOSE, VoucherUses::SINGLE_PURPOSE, VoucherUses::CUSTOMER_CREDIT] as $treatment) {
                $given($this->mappings->resolve(MappingDomains::VOUCHER_ACCOUNT, $treatment, $connection)) || $missing[] = MappingDomains::VOUCHER_ACCOUNT . "[{$treatment}]";
            }
        }

        return $missing === [] ? [true, Lang::get('readiness_gift_cards_ok')] : [null, Lang::get('readiness_gift_cards_missing', ['list' => implode(', ', $missing)])];
    }

    private function taxes(Connection $connection): array
    {
        $requirements = $this->taxes->describeRequirements($connection);

        // No country to check the mappings for; a project's own resolver may need nothing.
        if ($requirements === [] && $this->taxes instanceof MappedTaxResolver) {
            return [false, Lang::get('readiness_taxes_unknown'), ReadinessItem::FIX_REFRESH];
        }

        $missing = [];

        foreach ($requirements as $row) {
            if (is_array($row) && ($row['status'] ?? 'ok') !== 'ok') {
                $missing[] = implode('|', array_map(static fn (string $part) => is_scalar($row[$part] ?? null) && (string) $row[$part] !== '' ? (string) $row[$part] : '*',
                    ['country', 'tax_class', 'customer_kind', 'line_kind']));
            }
        }

        return $missing === [] ? [true, Lang::get('readiness_taxes_ok')] : [false, Lang::get('readiness_taxes_missing', ['list' => self::some(array_values(array_unique($missing)))])];
    }

    /** The service items the enabled settings and the shop's delivery methods put on invoices. `advance` is not asked for: retainers are not built. */
    private function accounts(Connection $connection): array
    {
        $setting = fn (string $key, string $default) => (string) Settings::get($connection, $this->package, $key, $default);
        $needed = array_keys(array_filter([
            'adjustment' => $setting('cost_mismatch.policy', 'fail') === 'adjustment_line',
            'adhoc' => $setting('items.mode', 'match_or_create') === 'adhoc',
        ]));
        $unmapped = function (string $purpose) use ($connection): bool {
            $id = $this->mappings->exact(MappingDomains::ACCOUNT, $purpose, $connection->id(), $connection->environment());

            return !is_scalar($id) || trim((string) $id) === '';
        };
        $shipping = $this->shippingLine($connection);

        if ($shipping === true || ($shipping === null && !$unmapped('shipping'))) {
            array_unshift($needed, 'shipping');
            $shipping = true;
        }

        $missing = array_values(array_filter($needed, $unmapped));

        return match (true) {
            $missing !== [] => [false, Lang::get('readiness_accounts_missing', ['list' => implode(', ', $missing)])],
            $shipping === null => [null, Lang::get('readiness_accounts_shipping_unknown')],
            $needed === [] => [true, Lang::get('readiness_accounts_none')],
            default => [true, implode(', ', $needed)],
        };
    }

    /** Whether an invoice may get a shipping line, as InvoiceBuilder::shipping() makes it; null when that cannot be told. */
    private function shippingLine(Connection $connection): ?bool
    {
        $charges = $this->deliveries->possible();

        if ($charges === false || (string) Settings::get($connection, $this->package, 'shipping.mode', 'line') !== 'shipping_charge') {
            return $charges;
        }

        $taxed = $this->shippingTaxNeedsLine($connection);

        return $taxed === true ? $charges : $taxed;
    }

    /** Whether a tax of shipping is an exemption or a treatment, which Zoho's shipping charge cannot hold; null when that cannot be told. */
    private function shippingTaxNeedsLine(Connection $connection): ?bool
    {
        // Only the mappings tell; a project's own resolver decides per order.
        if (!$this->taxes instanceof MappedTaxResolver) {
            return null;
        }

        $needsLine = static fn (mixed $target): bool => is_array($target) && array_filter(['tax_exemption_id', 'tax_treatment_code'],
            static fn (string $field) => is_scalar($target[$field] ?? null) && trim((string) $target[$field]) !== '') !== [];

        foreach ($this->taxes->describeRequirements($connection) as $row) {
            if ($row['line_kind'] === LineKind::SHIPPING->value && $row['mapping_key'] !== null) {
                $key = substr($row['mapping_key'], strlen(MappingDomains::TAX) + 1, -1);

                if ($needsLine($this->mappings->first(MappingDomains::TAX, [$key], $connection)['value'] ?? null)) {
                    return true;
                }
            }
        }

        // A tax rate stored with the order's shipping may select one of these rows instead.
        if (Settings::get($connection, $this->package, 'tax.line_data_mode', 'prefer') === 'prefer') {
            foreach ([$connection->id(), ''] as $scope) {
                foreach ($this->mappings->list($scope, $connection->environment(), [MappingDomains::TAX_RATE]) as $row) {
                    if ($needsLine($row->value)) {
                        return null;
                    }
                }
            }
        }

        return false;
    }

    /** As ConnectionRouter would decide once this connection exports. */
    private function routing(Connection $connection): array
    {
        $environment = $connection->environment();
        $others = array_values(array_filter($this->connections->all(), static fn (Connection $c) => $c->environment() === $environment && $c->id() !== $connection->id()));
        $routes = $this->mappings->list('', $environment, [MappingDomains::ROUTE]);

        if ($routes === []) {
            $exporting = array_filter($others, static fn (Connection $c) => $c->status() === 'active' && ($c->config()['export_enabled'] ?? false) === true);

            // Two exporting connections without a route stop the orders of both.
            return $exporting === [] ? [true, Lang::get('readiness_routing_only')]
                : [false, Lang::get('readiness_routing_several', ['list' => self::some(array_map(static fn (Connection $c) => $c->accountKey(), array_values($exporting)))])];
        }

        $target = static fn (MappingValue $row) => is_scalar($row->value) ? (string) $row->value : '';
        $known = [$connection->accountKey(), ...array_map(static fn (Connection $c) => $c->accountKey(), $others)];
        $dead = array_values(array_map(static fn (MappingValue $row) => $row->sourceKey, array_filter($routes, static fn (MappingValue $row) => !in_array($target($row), $known, true))));

        if ($dead !== []) {
            return [false, Lang::get('readiness_routing_dead', ['list' => self::some($dead)])];
        }

        $own = array_values(array_map(static fn (MappingValue $row) => $row->sourceKey, array_filter($routes, static fn (MappingValue $row) => $target($row) === $connection->accountKey())));

        return $own === [] ? [false, Lang::get('readiness_routing_none', ['key' => $connection->accountKey()])] : [true, self::some($own)];
    }

    /** @param list<string> $names */
    private static function some(array $names): string
    {
        $more = count($names) - self::LISTED;

        return implode(', ', array_slice($names, 0, self::LISTED)) . ($more > 0 ? ' ' . Lang::get('readiness_more', ['n' => $more]) : '');
    }
}
