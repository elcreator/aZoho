<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Readiness;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Whether the shop can charge for delivery, from the active rows of sCommerce's `s_delivery_methods`. Electronic
 * delivery has no row there. Only reads the table: no sCommerce class is loaded and no cost is calculated.
 */
final class DeliveryCharges
{
    private const PICKUP = 'Seiger\sCommerce\Delivery\PickupDelivery';
    private const COURIER = 'Seiger\sCommerce\Delivery\CourierDelivery';

    /** @return bool|null false when no method is active or every one is free; null when that cannot be told */
    public function possible(): ?bool
    {
        try {
            if (!Schema::hasTable('s_delivery_methods')) {
                return null;
            }

            $charges = DB::table('s_delivery_methods')->where('active', true)->get()->map(self::charges(...))->all();
        } catch (\Throwable) {
            return null;
        }

        return in_array(true, $charges, true) ? true : (in_array(null, $charges, true) ? null : false);
    }

    private static function charges(object $row): ?bool
    {
        $class = ltrim((string) ($row->class ?? ''), '\\');

        // sCommerce returns 0 for it whatever the row holds.
        if ($class === self::PICKUP) {
            return false;
        }

        if ((float) ($row->cost ?? 0) > 0) {
            return true;
        }

        if ($class === self::COURIER) {
            return isset($row->cost) ? self::cityCharges($row->settings ?? null) : null;
        }

        // Another class calculates its cost itself, so 0 in the row does not mean free.
        return (float) ($row->minimum ?? 0) > 0 || trim((string) ($row->formula ?? '')) !== '' ? true : null;
    }

    /** The courier adds `extra_cost` of the buyer's city to the cost of the row. */
    private static function cityCharges(mixed $settings): ?bool
    {
        if ($settings === null || $settings === '') {
            return false;
        }

        $settings = json_decode((string) $settings, true);

        if (!is_array($settings)) {
            return null;
        }

        foreach (is_array($settings['cities'] ?? null) ? $settings['cities'] : [] as $city) {
            if (is_array($city) && (float) ($city['extra_cost'] ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }
}
