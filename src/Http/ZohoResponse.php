<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Http;

use Illuminate\Support\Arr;

/** A successful Zoho answer, decoded. */
final readonly class ZohoResponse
{
    /** @param array<array-key, mixed> $data */
    public function __construct(
        public int $status,
        public array $data,
        public int $durationMs,
        public string $requestId,
    ) {
    }

    /** A value by dotted path, e.g. `invoice.invoice_id`; the whole body without a key. */
    public function json(?string $key = null, mixed $default = null): mixed
    {
        return $key === null ? $this->data : Arr::get($this->data, $key, $default);
    }
}
