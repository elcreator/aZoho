<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Items;

/**
 * How an order line maps to Zoho (§12.2). `itemId` null: the line goes without an item and
 * carries its own name, description and rate (adhoc without a generic item).
 */
final readonly class ItemResolution
{
    public const REFERENCE = 'reference';
    public const OVERRIDE = 'override';
    public const SEARCH = 'search';
    public const CREATED = 'created';
    public const ADHOC = 'adhoc';

    public function __construct(
        public ?string $itemId,
        public string $source,
        public ?string $sku = null,
        public bool $service = false,
    ) {
    }

    /** The line is sent with its own name and rate, with the generic item or without any. */
    public function adhoc(): bool
    {
        return $this->source === self::ADHOC;
    }
}
