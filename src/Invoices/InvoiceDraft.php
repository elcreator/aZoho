<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Invoices;

use Elcreator\aZoho\Vouchers\OrderVouchers;

/** A built invoice, ready for `POST /invoices` (§14.3). */
final readonly class InvoiceDraft
{
    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $query query string of the create
     * @param string $orderTotal what the order costs, rounded to the currency precision
     * @param string $tolerance largest accepted difference between the Zoho total and `orderTotal`
     * @param array<string, array{treatment: string, amount_minor: int}> $vouchers the gift cards in it, {@see OrderVouchers::$uses}
     */
    public function __construct(
        public array $payload,
        public array $query,
        public string $orderTotal,
        public string $tolerance,
        public array $vouchers = [],
    ) {
    }

    public function reference(): string
    {
        return (string) $this->payload['reference_number'];
    }

    public function customerId(): string
    {
        return (string) $this->payload['customer_id'];
    }

    public function date(): string
    {
        return (string) $this->payload['date'];
    }
}
