<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Payments;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\SCommerce\Payments\CheckoutPayments;
use Elcreator\aFina\SCommerce\Payments\PaymentMethodCatalog;
use Illuminate\Contracts\Container\Container;

/**
 * The payment method codes aFina can tell without an order: the active aFina methods of the sCommerce
 * checkout, else what the connected payment providers offer. The shop's own methods (cash, bank transfer)
 * are not among them: aFina lists those per order only. Both layers are optional, so they are looked up by binding.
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

    /** @return list<string> */
    private function checkout(): array
    {
        // Test orders are paid through the same checkout methods.
        $rows = $this->app->make(PaymentMethodCatalog::class)->methods($this->app->make(CheckoutPayments::class));

        return array_map(static fn (array $row) => (string) $row['method'], array_filter($rows, static fn (array $row) => (bool) $row['active']));
    }

    /** @return list<string> */
    private function offered(string $environment): array
    {
        $registry = $this->app->make(ProviderRegistry::class);
        $codes = [];

        foreach ($this->app->make(ConnectionRepository::class)->list() as $connection) {
            if ($connection->environment() === $environment && $connection->status() !== 'disabled' && $registry->has($connection->provider())) {
                $codes = [...$codes, ...array_map('strval', array_values($registry->manifest($connection->provider())->paymentMethods))];
            }
        }

        return $codes;
    }
}
