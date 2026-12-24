<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Payments;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Finance\Internal\CaptureTreatment;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Minimisation\Minimiser;
use Elcreator\aFina\SCommerce\Payments\CheckoutPayments;
use Elcreator\aFina\SCommerce\Payments\PaymentMethodCatalog;
use Elcreator\aZoho\Delivery\PaymentsSubscriber;
use Elcreator\aZoho\Vouchers\VoucherUses;
use Illuminate\Contracts\Container\Container;

/**
 * The payment method codes aFina can take payments with now, as far as it can tell without an order: the
 * available aFina methods of the sCommerce checkout, else what the connected payment providers offer.
 * The shop's own methods (cash, bank transfer) are not among them: aFina lists those per order only. Both layers
 * are optional, so they are looked up by binding.
 */
final class PaymentMethodCodes
{
    public function __construct(private readonly Container $app)
    {
    }

    /** @return list<string> sorted; empty when aFina knows none */
    public function active(string $environment): array
    {
        $codes = $this->app->bound(PaymentMethodCatalog::class) && $this->app->bound(CheckoutPayments::class)
            ? $this->checkout()
            : ($this->app->bound(ProviderRegistry::class) ? $this->offered($environment) : []);
        $codes = array_values(array_unique(array_filter($codes, static fn (string $code) => $code !== '')));
        sort($codes);

        return $codes;
    }

    /** Whether a gift card package gives payments a treatment on this site. */
    public function giftCards(): bool
    {
        return class_exists(CaptureTreatment::class) && $this->app->bound(ProviderRegistry::class) && $this->app->make(ProviderRegistry::class)->hasInternalSource(VoucherUses::SOURCE);
    }

    /** Whether a minimisation policy of the site keeps the treatment from the payments consumer of the connection. */
    public function treatmentHidden(string $connectionId): bool
    {
        $policy = $this->app->bound('config') ? ((array) $this->app->make('config')->get('cms.settings.aFina.minimisation.recipients', []))[PaymentsSubscriber::consumer($connectionId)] ?? null : null;

        if (!is_array($policy) || ($policy['mode'] ?? null) === Minimiser::FULL) {
            return false;
        }

        $allow = ($policy['mode'] ?? null) === Minimiser::ALLOWLIST ? (array) ($policy['allow'] ?? []) : [];

        return array_intersect(['/treatment', '/treatment/*'], $allow) === [] && array_diff(['/treatment/role', '/treatment/voucher_treatment'], $allow) !== [];
    }

    /** @return list<string> */
    private function checkout(): array
    {
        // Test orders are paid through the same checkout methods. A row that is switched on is not
        // available while its connection takes no payments.
        $rows = $this->app->make(PaymentMethodCatalog::class)->methods($this->app->make(CheckoutPayments::class));

        return array_map(static fn (array $row) => (string) $row['method'], array_filter($rows, static fn (array $row) => (bool) $row['available']));
    }

    /** @return list<string> */
    private function offered(string $environment): array
    {
        $registry = $this->app->make(ProviderRegistry::class);
        $codes = [];

        foreach ($this->app->make(ConnectionRepository::class)->list() as $connection) {
            if ($connection->environment() === $environment && self::takesPayments($connection) && $registry->has($connection->provider())) {
                $codes = [...$codes, ...array_map('strval', array_values($registry->manifest($connection->provider())->paymentMethods))];
            }
        }

        return $codes;
    }

    /** As aFina's PaymentInitiator decides before it starts a payment. */
    private static function takesPayments(Connection $connection): bool
    {
        // An older aFina has no provisional account keys.
        return $connection->status() === 'active' && !(method_exists($connection, 'accountKeyProvisional') && $connection->accountKeyProvisional());
    }
}
