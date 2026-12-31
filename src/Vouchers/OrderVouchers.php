<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Vouchers;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Events\Money;
use Elcreator\aZoho\Support\Decimal;

/**
 * The gift cards that change the lines of an order's invoice: a promotional card lowers its total, a single-purpose card its tax.
 * What an invoice was made with is kept with its reference ({@see applied()}), so a card used later never changes an issued one.
 */
final readonly class OrderVouchers
{
    /** Member of the invoice reference; left out of an invoice without such cards. */
    public const KEY = 'vouchers';

    /**
     * @param array<string, array{treatment: string, amount_minor: int}> $uses by aFina's payment id
     * @param list<string> $unknown payment ids of cards nobody decided about yet
     * @param list<string> $foreign payment ids of cards that paid in another currency than the order, whatever is known of their treatment
     */
    public function __construct(public array $uses = [], public array $unknown = [], public array $foreign = [])
    {
    }

    /** @param array<string, mixed>|null $metadata of an invoice reference */
    public static function applied(?array $metadata): self
    {
        $uses = [];

        foreach (is_array($metadata[self::KEY] ?? null) ? $metadata[self::KEY] : [] as $payment => $use) {
            $uses[(string) $payment] = ['treatment' => (string) ($use['treatment'] ?? ''), 'amount_minor' => (int) ($use['amount_minor'] ?? 0)];
        }

        ksort($uses);

        return new self($uses);
    }

    /** What the cards of one treatment paid, in minor units. */
    public function used(string $treatment): int
    {
        return array_sum(array_map(static fn (array $use) => $use['treatment'] === $treatment ? $use['amount_minor'] : 0, $this->uses));
    }

    /** @return list<string> the payments that are a discount: Zoho shows no money for them */
    public function discounts(): array
    {
        return array_map('strval', array_keys(array_filter($this->uses, static fn (array $use) => $use['treatment'] === VoucherUses::PROMOTIONAL)));
    }

    /** What the invoice of the order costs, rounded: promotional cards lower the price, all others only pay it. */
    public function total(OrderSnapshot $order, int $precision): string
    {
        $discount = (new Money($this->used(VoucherUses::PROMOTIONAL), $order->total->currency))->toDecimalString();

        return Decimal::round(Decimal::sub($order->total->toDecimalString(), $discount), $precision);
    }
}
