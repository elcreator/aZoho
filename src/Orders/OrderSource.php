<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Orders;

use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Commerce\OrderQueryProviderInterface;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aZoho\Exceptions\ConfigurationException;
use Illuminate\Container\Container;

/**
 * Orders come only from the kernel's order source (aFina `OrderProviderInterface`), never from
 * shop tables. Lists (backfill, reconcile) need a source that also implements
 * `OrderQueryProviderInterface`; one that reads single orders only is still enough for exports.
 */
final class OrderSource
{
    /** Older aFina versions bound the sCommerce adapter only, not the interface. */
    private const LEGACY_ADAPTER = 'Elcreator\aFina\SCommerce\SCommerceAdapter';

    public function __construct(private readonly ?OrderProviderInterface $provider = null)
    {
    }

    /** @throws ConfigurationException ORDER_SOURCE when no order source is installed */
    public function provider(): OrderProviderInterface
    {
        if ($this->provider !== null) {
            return $this->provider;
        }

        $app = Container::getInstance();

        foreach ([OrderProviderInterface::class, self::LEGACY_ADAPTER] as $abstract) {
            if ($app->bound($abstract) && ($source = $app->make($abstract)) instanceof OrderProviderInterface) {
                return $source;
            }
        }

        throw new ConfigurationException(ConfigurationException::ORDER_SOURCE, 'No order source is installed (aFina OrderProviderInterface is not bound).');
    }

    public function get(string $localId): OrderSnapshot
    {
        return $this->provider()->get($localId);
    }

    /** The source when it can list orders, else null (aZoho then works from ids it already knows). */
    public function queries(): ?OrderQueryProviderInterface
    {
        $provider = $this->provider();

        return $provider instanceof OrderQueryProviderInterface ? $provider : null;
    }
}
