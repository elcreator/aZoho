<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Readiness;

/** What ReadinessChecker found for one connection. */
final readonly class Readiness
{
    /** @param list<ReadinessItem> $items in the order of the check */
    public function __construct(public array $items)
    {
    }

    public function ready(): bool
    {
        return $this->missing() === [];
    }

    /** @return list<ReadinessItem> the points that keep the export from being switched on */
    public function missing(): array
    {
        return array_values(array_filter($this->items, static fn (ReadinessItem $item) => $item->state === ReadinessItem::MISSING));
    }

    public function item(string $key): ?ReadinessItem
    {
        foreach ($this->items as $item) {
            if ($item->key === $key) {
                return $item;
            }
        }

        return null;
    }
}
