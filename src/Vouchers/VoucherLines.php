<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Vouchers;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\Money;
use Elcreator\aZoho\Exceptions\AZohoException;
use Elcreator\aZoho\Exceptions\MappingException;
use Elcreator\aZoho\Exceptions\PolicyException;
use Elcreator\aZoho\Mappings\MappingDomains;
use Elcreator\aZoho\Mappings\Mappings;
use Elcreator\aZoho\Support\Decimal;
use Elcreator\aZoho\Support\Lang;
use Elcreator\aZoho\Support\Minor;
use Elcreator\aZoho\Tax\MappedTaxResolver;
use Elcreator\aZoho\Tax\OrderTaxes;
use Elcreator\aZoho\Tax\TaxDecision;

/**
 * The invoice lines the use of gift cards adds. A promotional card is a discount, shared between the taxes of the order. The part
 * a single-purpose card paid was taxed when the card was sold: it is taken off at the tax of the goods and put back with the tax
 * the accountant mapped, so the total stays and the tax falls.
 */
final class VoucherLines
{
    /** `azoho.tax_code` key: the Zoho tax or exemption of the part a single-purpose card paid; `sold_with_tax_id` when an order has several taxes. */
    public const TAX_KEY = 'voucher:single_purpose';

    /** Purposes of `azoho.account`: the Zoho items of the lines. */
    public const PROMOTIONAL_ITEM = 'promotional_use';
    public const SINGLE_PURPOSE_ITEM = 'single_purpose_use';

    public function __construct(private readonly Mappings $mappings, private readonly OrderTaxes $taxes)
    {
    }

    /**
     * @param list<array{tax: TaxDecision, amount: string}> $parts the lines, shipping and adjustment line of the order, as the document has its prices
     * @param string $tolerance the largest gap between them and the order total that is rounding
     * @return array{0: list<array{purpose: string, name: string, amount: string, tax: TaxDecision}>, 1: ?TaxDecision, 2: string} the lines, the mapped tax,
     *         and what a promotional card worth more than the lines changes in the rounding adjustment: it pays a part of the one of gross prices;
     *         net prices have none, so the cents it leaves unpaid become one
     * @throws AZohoException
     */
    public function of(OrderVouchers $vouchers, OrderSnapshot $order, Connection $connection, array $parts, bool $inclusive, int $precision, string $tolerance = '0'): array
    {
        $promotional = $vouchers->used(VoucherUses::PROMOTIONAL);
        $single = $vouchers->used(VoucherUses::SINGLE_PURPOSE);

        if ($promotional + $single === 0) {
            return [[], null, '0'];
        }

        $groups = $this->groups($parts, $order, $connection, $inclusive);
        $costs = array_sum(array_column($groups, 'gross'));
        $rounding = self::rounding($order, $costs, $tolerance, $precision);
        // What the order costs, and what is left of it for the next card.
        $rest = $costs + $rounding;
        $lines = [];
        $add = static function (string $purpose, string $amount, TaxDecision $tax) use (&$lines): void {
            $lines[] = ['purpose' => $purpose, 'name' => Lang::get('invoice_line_' . $purpose), 'amount' => $amount, 'tax' => $tax];
        };
        $line = static function (string $purpose, int $minor, array $group) use ($order, $inclusive, $precision, $add): string {
            $gross = (new Money(abs($minor), $order->currency))->toDecimalString();
            $amount = Decimal::round($inclusive || $group['rate'] === 0.0 ? $gross : bcdiv($gross, self::factor($group['rate']), 10), $precision);
            $add($purpose, ($minor < 0 ? '-' : '') . $amount, $group['tax']);

            return $amount;
        };
        // Zoho adds the tax to net prices, so nothing is left of a group only when all of its net amount is taken off.
        $whole = static function (string $purpose, array $group) use ($precision, $add): void {
            foreach ($group['split'] ?? [$group['net']] as $net) {
                Decimal::cmp($net, '0') === 0 || $add($purpose, Decimal::round(Decimal::sub('0', $net), $precision), $group['tax']);
            }
        };
        $over = 0;

        if ($promotional > 0) {
            $this->assertItem(self::PROMOTIONAL_ITEM, $order, $connection);

            if ($promotional > $rest) {
                throw self::unplaced($order, 'The promotional gift card is worth more than the order costs.');
            }

            $over = max(0, $promotional - $costs);
            $rest -= $promotional;

            // Only for a card worth more than the lines: any other keeps the lines its invoice always had, or issued invoices would seem changed.
            if (!$inclusive && $over > 0 && min(array_column($groups, 'gross')) >= 0) {
                foreach ($groups as $i => $group) {
                    $whole(self::PROMOTIONAL_ITEM, $group);
                    $groups[$i]['gross'] = 0;
                }
            } else {
                foreach (self::shares($promotional - $over, $groups) as $i => $share) {
                    if ($share !== 0) {
                        $groups[$i]['net'] = Decimal::sub($groups[$i]['net'], $line(self::PROMOTIONAL_ITEM, -$share, $groups[$i]));
                        $groups[$i]['split'] = null;
                        $groups[$i]['gross'] -= $share;
                    }
                }
            }
        }

        $adjusts = $over === 0 ? '0' : (new Money($inclusive ? -$over : $rest, $order->currency))->toDecimalString();

        $paid = array_values(array_filter($groups, static fn (array $group) => $group['gross'] > 0));

        if ($single === 0) {
            return [$lines, null, $adjusts];
        }

        // Without a tax there is none to leave out, but the card must still fit what the order costs.
        if (array_filter($paid, static fn (array $group) => $group['rate'] > 0.0) === []) {
            return $single <= $rest ? [$lines, null, $adjusts]
                : throw self::unplaced($order, 'The single-purpose gift card paid more than the order costs.');
        }

        $this->assertItem(self::SINGLE_PURPOSE_ITEM, $order, $connection);
        [$untaxed, $soldWith] = $this->untaxed($order, $connection);
        // Goods without tax count, too: the card may have paid those.
        $paid = $soldWith === null ? $paid : array_values(array_filter($paid, static fn (array $group) => $group['tax']->taxId === $soldWith));

        // A line below zero with another tax leaves the goods above what the order costs. Cents of rounding above the goods have no tax to leave out.
        if (count($paid) !== 1 || $single > min($paid[0]['gross'] + max(0, $rounding), $rest)) {
            throw self::unplaced($order, count($paid) === 1 ? 'The single-purpose gift card paid more than the order, or its lines with the card\'s tax, cost.'
                : 'The order has lines with several taxes, or none with the tax the card was sold with, so which of them the single-purpose gift card paid is not known.');
        }

        if ($paid[0]['rate'] === 0.0) {
            return [$lines, null, $adjusts];
        }

        $taxed = min($single, $paid[0]['gross']);

        // As above: only a card worth more than these goods.
        if (!$inclusive && $single > $taxed) {
            $whole(self::SINGLE_PURPOSE_ITEM, $paid[0]);
        } else {
            $line(self::SINGLE_PURPOSE_ITEM, -$taxed, $paid[0]);
        }

        // With net prices nothing else has the rounding; otherwise the adjustment keeps it.
        $line(self::SINGLE_PURPOSE_ITEM, $inclusive ? $taxed : $single, ['tax' => $untaxed, 'rate' => 0.0]);

        return [$lines, $untaxed, $adjusts];
    }

    /**
     * What the order costs with tax, by the tax of its lines; the largest first. `net` is the amount the document has, and `split` its
     * lines when their taxes, rounded one by one, are not the tax of the sum: which of the two Zoho does is a setting there.
     *
     * @param list<array{tax: TaxDecision, amount: string}> $parts
     * @return list<array{tax: TaxDecision, rate: float, gross: int, net: string, split: ?list<string>}>
     */
    private function groups(array $parts, OrderSnapshot $order, Connection $connection, bool $inclusive): array
    {
        $groups = [];

        foreach ($parts as ['tax' => $tax, 'amount' => $amount]) {
            $key = implode('|', [$tax->taxId, $tax->taxExemptionId, $tax->taxTreatmentCode]);
            $groups[$key] ??= ['tax' => $tax, 'rate' => $this->rate($tax, $order, $connection), 'net' => '0', 'split' => []];
            $groups[$key]['net'] = Decimal::add($groups[$key]['net'], $amount);
            $groups[$key]['split'][] = $amount;
        }

        foreach ($groups as $key => $group) {
            $gross = static fn (string $amount): int => (int) Minor::of(Decimal::round($inclusive ? $amount : bcmul($amount, self::factor($group['rate']), 10),
                CurrencyTable::exponent($order->currency) ?? 2), $order->currency);
            $groups[$key]['gross'] = $gross($group['net']);
            $groups[$key]['split'] = array_sum(array_map($gross, $group['split'])) === $groups[$key]['gross'] ? null : $group['split'];
        }

        usort($groups, static fn (array $a, array $b) => $b['gross'] <=> $a['gross']);

        return $groups;
    }

    /** What the order total is above its lines, in minor units: they are rounded one by one. More than the tolerance is no rounding. */
    private static function rounding(OrderSnapshot $order, int $costs, string $tolerance, int $precision): int
    {
        $gap = (int) Minor::of(Decimal::round($order->total->toDecimalString(), $precision), $order->currency) - $costs;

        return Decimal::cmp((new Money(abs($gap), $order->currency))->toDecimalString(), $tolerance) <= 0 ? $gap : 0;
    }

    private static function factor(float $rate): string
    {
        return bcadd('1', bcdiv(Decimal::of($rate), '100', 10), 10);
    }

    /**
     * @param list<array{tax: TaxDecision, rate: float, gross: int, net: string, split: ?list<string>}> $groups
     * @return list<int> minor units, by group: together exactly the amount, none below zero or above what its group costs
     */
    private static function shares(int $amount, array $groups): array
    {
        if ($amount <= 0) {
            return [];
        }

        // A group below zero takes no part, so it must not lower the base of the others either.
        $costs = array_map(static fn (array $group) => max(0, $group['gross']), $groups);
        $total = array_sum($costs);
        $shares = array_map(static fn (int $cost) => intdiv($amount * $cost, $total), $costs);

        // Fewer units are left than groups were rounded down: one each, the largest first.
        for ($i = 0, $left = $amount - array_sum($shares); $i < $left; $i++) {
            $shares[$i]++;
        }

        return $shares;
    }

    /**
     * The tax of the part that is not taxed again. It must be known to charge nothing.
     *
     * @return array{0: TaxDecision, 1: ?string} and the Zoho tax id the card was sold with, when the mapping names one
     */
    private function untaxed(OrderSnapshot $order, Connection $connection): array
    {
        $target = $this->mappings->exact(MappingDomains::TAX_CODE, self::TAX_KEY, $connection->id(), $connection->environment());

        if (!is_array($target)) {
            throw new MappingException(MappingException::VOUCHER_TAX, 'No Zoho tax is mapped for the part a single-purpose gift card paid (azoho.tax_code ' . self::TAX_KEY . ').', ['order' => $order->localId]);
        }

        $text = static fn (string $key): ?string => is_scalar($target[$key] ?? null) && trim((string) $target[$key]) !== '' ? trim((string) $target[$key]) : null;
        $tax = $this->taxes->checked(new TaxDecision($text('tax_id'), $text('tax_exemption_id'), $text('exemption_reason'), $text('tax_treatment_code'),
            MappingDomains::TAX_CODE . '[' . self::TAX_KEY . ']', self::class), $connection, 'voucher');

        if ($this->rate($tax, $order, $connection) > 0.0) {
            throw self::unplaced($order, 'The tax mapped for the part a single-purpose gift card paid (azoho.tax_code ' . self::TAX_KEY . ') is not 0 %.');
        }

        return [$tax, $text('sold_with_tax_id')];
    }

    private function rate(TaxDecision $tax, OrderSnapshot $order, Connection $connection): float
    {
        return $tax->taxId === null ? 0.0 : MappedTaxResolver::taxPercentage($connection, $tax->taxId)
            ?? throw self::unplaced($order, "The organization data has no rate of the Zoho tax {$tax->taxId}, which the lines of the gift card need.");
    }

    private function assertItem(string $purpose, OrderSnapshot $order, Connection $connection): void
    {
        $item = $this->mappings->exact(MappingDomains::ACCOUNT, $purpose, $connection->id(), $connection->environment());

        if (!is_scalar($item) || trim((string) $item) === '') {
            throw new MappingException(MappingException::VOUCHER_ITEM, "No Zoho item is mapped for the invoice line of a gift card (azoho.account {$purpose}).", ['order' => $order->localId, 'purpose' => $purpose]);
        }
    }

    private static function unplaced(OrderSnapshot $order, string $why): PolicyException
    {
        return new PolicyException(PolicyException::VOUCHER_UNPLACED, $why, ['order' => $order->localId]);
    }
}
