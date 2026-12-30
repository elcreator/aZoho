<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Refunds;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\Corrections\Correction;
use Elcreator\aFina\Documents\Corrections\CorrectionException;
use Elcreator\aFina\Documents\Corrections\CorrectionLedger;
use Elcreator\aFina\Documents\Corrections\CorrectionLine;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Documents\Corrections\Settlement;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\Money;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Support\Decimal;
use Elcreator\aZoho\Tax\MappedTaxResolver;
use Illuminate\Database\QueryException;

/**
 * What a Zoho credit note changes, told to aFina's correction ledger (ACC-12): reserved right before aZoho asks Zoho for
 * it, recorded with its document once Zoho made it, abandoned when Zoho refused it, blocked when aZoho leaves it to the
 * accountant, and settled by the aFina refund that paid it back. A credit note the accountant made in Zoho is recorded by
 * the external route. The only place that names the kernel's `Documents\Corrections` classes, so an aFina without them
 * never loads it (make() answers null).
 *
 * A correction is keyed by its refund. A key once abandoned or withdrawn cannot be used again, so a correction asked for
 * again after that takes the next free key (`…/2`, `…/3`, …). A credit note voided or deleted in Zoho is withdrawn, with an
 * aFina that can (ACC-12w); with an older one it keeps counting, and a credit note that needs its room waits.
 */
final class LedgerCorrections
{
    public const SOURCE = ZohoConnections::PROVIDER;
    public const ACTOR = 'azoho';
    /** Zoho refused the credit note for sure. */
    public const ISSUER_REFUSED = 'issuer_refused';
    /** A reservation whose request was never sent, taken back to reserve the credit note as it is now. */
    public const NOT_SENT = 'not_sent';
    /** Zoho made the credit note with another total than reserved: it counts with what it says. */
    public const TOTAL_DIFFERS = 'issued_total_differs';
    /** `refund.export` became `accountant` before aZoho finished the credit note: the accountant makes it in Zoho. */
    public const ACCOUNTANT_ISSUES = 'accountant_issues';
    /** The credit note was voided or deleted in Zoho: one reason for both, as the ledger refuses a second reason. */
    public const VOIDED = 'issuer_voided';
    /** A top-up under a refund that settled the correction before, which the ledger of an aFina before 0.1.85 cannot add. */
    public const TOP_UP_UNSUPPORTED = 'top_up_unsupported';
    /** The accountant's task ended with no credit note. */
    public const TASK_ENDED = 'accountant_task_ended';
    /** The accountant's credit note was matched while the task's reservation was made: it is recorded from what it says. */
    public const TASK_MATCHED = 'accountant_task_matched';
    private const MAX_KEYS = 20;
    private const MAX_KEY = 191;
    /** How often a settlement is worked out again after another worker recorded one meanwhile. */
    private const SETTLE_TRIES = 3;

    private bool $installed = false;

    /**
     * @param bool|null $withdraws whether the ledger can take an issued correction back; null asks the ledger
     * @param bool|null $topsUp whether the ledger takes more of a refund that settled the correction before; null asks the ledger
     */
    public function __construct(private readonly CorrectionLedger $ledger, private readonly CorrectionQueries $queries, private readonly ?bool $withdraws = null,
        private readonly ?bool $topsUp = null)
    {
    }

    /** The ledger of this aFina, or null when it has none. */
    public static function make(): ?self
    {
        return class_exists(CorrectionLedger::class) ? new self(new CorrectionLedger(), new CorrectionQueries()) : null;
    }

    /** Whether aFina's migrations made the ledger's tables: asked through the ledger, until they are there. */
    public function installed(): bool
    {
        if (!$this->installed) {
            try {
                $this->queries->find('00000000-0000-0000-0000-000000000000');
                $this->installed = true;
            } catch (QueryException $e) {
                // Only a missing table means the migrations have not run; any other failure stops the correction.
                if (!in_array((string) $e->getCode(), ['42S02', '42P01'], true) && !str_contains($e->getMessage(), 'no such table')) {
                    throw $e;
                }

                return false;
            }
        }

        return true;
    }

    /** The key of the correction of a refund (or of the rest of a cancelled order's invoice) on a connection. */
    public static function key(string $connectionId, string $refund): string
    {
        $key = 'refund/' . $connectionId . '/' . $refund;

        return strlen($key) <= self::MAX_KEY - 4 ? $key : 'refund/' . hash('sha256', $connectionId . "\n" . $refund);
    }

    /** The key of the correction of a credit note made in Zoho for no task of aZoho: one per credit note. */
    public static function creditNoteKey(string $connectionId, string $creditNoteId): string
    {
        $key = 'creditnote/' . $connectionId . '/' . $creditNoteId;

        return strlen($key) <= self::MAX_KEY - 4 ? $key : 'creditnote/' . hash('sha256', $connectionId . "\n" . $creditNoteId);
    }

    /** What names a credit note made outside the API as the evidence of its correction. */
    public static function evidence(?string $number, string $creditNoteId): string
    {
        return mb_substr('Zoho credit note ' . (($number ?? '') !== '' ? $number : $creditNoteId) . ' (id ' . $creditNoteId . ')', 0, 191);
    }

    /** Whether a correction of the invoice, of any source and state, holds aFina's document `$documentId`. */
    public function holds(string $originalId, string $documentId): bool
    {
        foreach ($this->queries->position($originalId)?->corrections ?? [] as $r) {
            if ($r->documentId === $documentId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the issued correction of the document under `$key`, or one of its next keys, has room left and holds less than `$amountMinor`
     * settled by the aFina refund. With a ledger that takes no top-up, only when it holds none.
     */
    public function unsettledBy(string $originalId, string $key, string $documentId, string $refundId, int $amountMinor): bool
    {
        foreach ($this->queries->position($originalId)?->corrections ?? [] as $r) {
            if ($r->documentId === $documentId && $r->source === self::SOURCE && ($r->key === $key || str_starts_with($r->key, $key . '/'))
                && $r->status === CorrectionRecord::ISSUED && $r->settledMinor() < abs($r->netMinor)
                && (($held = self::settledBy($r, $refundId)[0]) === 0 || ($held < $amountMinor && $this->topsUp()))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Records a credit note found in Zoho with no correction by the external route, under the first free key of `$key`:
     * with its tax base and VAT per rate when they are known, else from its document's own total.
     *
     * @param array<string, array{0: int, 1: int}>|null $rates
     * @return string the id of the correction
     * @throws CorrectionException
     */
    public function backfill(string $originalId, string $key, string $currency, string $documentId, ?string $issuedOn, string $reason, ?array $rates, string $evidence,
        string $actor): string
    {
        return $this->ledger->record(new Correction($originalId, self::SOURCE, $this->liveKey($originalId, $key), $currency, $rates === null ? [] : self::lines($rates),
            documentId: $documentId, issuedOn: $issuedOn, route: Correction::EXTERNAL, evidence: $evidence, actor: $actor, reasonCode: $reason))->id;
    }

    /** aFina's id of the Zoho invoice the credit note corrects; null while aFina does not hold it. */
    public static function original(Connection $connection, string $invoiceId): ?string
    {
        return (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $connection->id(), $connection->environment(), $invoiceId)?->id;
    }

    /** Whether this aFina's ledger can take back an issued correction whose credit note was voided (ACC-12w). */
    public function withdraws(): bool
    {
        return $this->withdraws ?? method_exists($this->ledger, 'withdraw');
    }

    /** Whether this aFina's ledger takes more of a refund under the ref `<refund id>#<tag>` (ACC-12y). */
    public function topsUp(): bool
    {
        return $this->topsUp ?? method_exists(Settlement::class, 'refundId');
    }

    /** The aFina refund that settled the correction of the document, withdrawn or not; null when none or several did. */
    public function refundOf(string $originalId, string $documentId): ?string
    {
        $refunds = [];

        foreach ($this->queries->position($originalId)?->corrections ?? [] as $r) {
            foreach ($r->documentId === $documentId ? $r->settlements : [] as $s) {
                $s->kind === Settlement::REFUND && $refunds[explode('#', $s->ref, 2)[0]] = true;
            }
        }

        return count($refunds) === 1 ? (string) array_key_first($refunds) : null;
    }

    /**
     * The issued corrections of aZoho's credit notes among `$documentIds`, aFina's ids of credit notes voided or deleted
     * in Zoho: what is left to withdraw.
     *
     * @param list<string> $documentIds
     * @return list<string>
     */
    public function standing(string $originalId, array $documentIds): array
    {
        $documents = array_flip($documentIds);
        $ids = [];

        foreach ($documentIds === [] ? [] : $this->queries->position($originalId)?->corrections ?? [] as $r) {
            if ($r->source === self::SOURCE && $r->status === CorrectionRecord::ISSUED && $r->documentId !== null && isset($documents[$r->documentId])) {
                $ids[] = $r->id;
            }
        }

        return $ids;
    }

    /**
     * Takes back an issued correction whose credit note was voided or deleted in Zoho, once its document is cancelled in
     * aFina. Again, it changes nothing.
     *
     * @return bool false with an aFina whose ledger cannot
     * @throws CorrectionException
     */
    public function withdraw(string $id): bool
    {
        if (!$this->withdraws()) {
            return false;
        }

        $this->ledger->withdraw($id, self::VOIDED, self::ACTOR);

        return true;
    }

    /**
     * Holds the credit note's amount before Zoho is asked. The same correction again returns its reservation; one left by
     * a request that was never sent and differs now is taken back first. `$withdraw` are the corrections of voided
     * credit notes still counted: the last is taken back in the same lock as the reservation, so nothing can take its
     * room meanwhile; when that reservation is refused, they are taken back all the same.
     *
     * @param array<string, array{0: int, 1: int}> $rates signed tax base and VAT per VAT rate, in minor units
     * @param list<string> $withdraw
     * @return array{id: string, key: string}
     * @throws CorrectionException
     */
    public function reserve(string $originalId, string $key, string $currency, array $rates, string $reason, array $withdraw = []): array
    {
        $live = $this->liveKey($originalId, $key);
        $correction = static fn (string $key) => new Correction($originalId, self::SOURCE, $key, $currency, self::lines($rates), reasonCode: $reason);
        $last = $this->withdraws() ? array_pop($withdraw) : null;

        // One that cannot be taken back keeps counting, and the reservation below finds out whether there is room without it.
        foreach ($last === null ? [] : $withdraw as $id) {
            $this->tryWithdraw($id);
        }

        if ($last !== null) {
            try {
                return ['id' => $this->ledger->withdrawAndReserve($last, self::VOIDED, $correction($live), self::ACTOR)[1]->id, 'key' => $live];
            } catch (CorrectionException) {
                // Both or neither: the voided one is taken back alone, and the reservation tried as below.
                $this->tryWithdraw($last);
            }
        }

        try {
            $record = $this->ledger->reserve($correction($live));
        } catch (CorrectionException $e) {
            $pending = $this->find($originalId, $live);

            if ($e->reason !== 'conflict' || $pending?->status !== CorrectionRecord::PENDING) {
                throw $e;
            }

            $this->abandon($pending->id, self::NOT_SENT);
            $live = $this->liveKey($originalId, $key);
            $record = $this->ledger->reserve($correction($live));
        }

        return ['id' => $record->id, 'key' => $live];
    }

    /**
     * Holds the credit note the accountant is to make, blocked at once: aFina shows it as due by the accountant, not as free
     * room. One reserved under the key already is only blocked.
     *
     * @param array<string, array{0: int, 1: int}> $rates signed tax base and VAT per VAT rate, in minor units
     * @param list<string> $withdraw corrections of voided credit notes it takes the place of, as {@see self::reserve()}
     * @return string the id of the correction
     * @throws CorrectionException
     */
    public function reserveBlocked(string $originalId, string $key, string $currency, array $rates, string $reason, array $withdraw = []): string
    {
        $id = $this->pending($originalId, $key) ?? ($withdraw !== [] ? $this->reserve($originalId, $key, $currency, $rates, $reason, $withdraw)['id']
            : $this->ledger->reserve(new Correction($originalId, self::SOURCE, $this->liveKey($originalId, $key), $currency, self::lines($rates), reasonCode: $reason))->id);
        $this->block($id, self::ACCOUNTANT_ISSUES);

        return $id;
    }

    /**
     * Tax base and VAT per VAT rate of a credit note for `$amountMinor` of the invoice, below zero, taken from Zoho's invoice:
     * the whole invoice at each of its rates, or a part of an invoice with a single rate split at that rate. Null for a part
     * of an invoice with several rates, whose lines are the accountant's choice, and whenever the invoice does not add up:
     * a tax without a rate, a taxed line whose tax is not listed, a shipping charge or an adjustment outside the lines, a rate
     * below zero, another currency.
     *
     * @param array<string, mixed> $invoice Zoho's answer for the invoice
     * @return array<string, array{0: int, 1: int}>|null
     */
    public static function fromInvoice(array $invoice, int $amountMinor, string $currency): ?array
    {
        $exponent = CurrencyTable::exponent($currency);

        if ($exponent === null || $amountMinor <= 0 || strtoupper((string) ($invoice['currency_code'] ?? '')) !== strtoupper($currency) || !is_numeric($invoice['total'] ?? null)) {
            return null;
        }

        $minor = static fn (mixed $value) => Money::fromDecimalString(Decimal::round(Decimal::of($value), $exponent), $currency)->amount_minor;
        $rateOf = [];
        $sums = [];
        // Taxes of the lines at a rate above zero, each to be told in `taxes` with an amount: without, an inclusive line would count as all tax base.
        $untold = [];

        foreach ((array) ($invoice['line_items'] ?? []) as $line) {
            $taxId = is_array($line) ? (string) ($line['tax_id'] ?? '') : '';

            if (!is_array($line) || !is_numeric($line['item_total'] ?? null) || ($taxId !== '' && !is_numeric($line['tax_percentage'] ?? null))) {
                return null;
            }

            $rate = $taxId === '' ? '0' : Decimal::of($line['tax_percentage']);
            $rate = str_contains($rate, '.') ? rtrim(rtrim($rate, '0'), '.') : $rate;

            if (preg_match('/^\d{1,3}(\.\d{1,4})?$/D', $rate) !== 1 || ($taxId !== '' && ($rateOf[$taxId] ??= $rate) !== $rate)) {
                return null;
            }

            $sums[$rate] = [($sums[$rate][0] ?? 0) + $minor($line['item_total']), $sums[$rate][1] ?? 0];

            if ($rate !== '0' && $minor($line['item_total']) !== 0) {
                $untold[$taxId] = true;
            }
        }

        foreach ((array) ($invoice['taxes'] ?? []) as $tax) {
            $rate = is_array($tax) ? $rateOf[(string) ($tax['tax_id'] ?? '')] ?? null : null;

            if ($rate === null || !is_numeric($tax['tax_amount'] ?? null)) {
                return null;
            }

            $sums[$rate][1] += $minor($tax['tax_amount']);

            if ($minor($tax['tax_amount']) !== 0) {
                unset($untold[(string) $tax['tax_id']]);
            }
        }

        if ($untold !== []) {
            return null;
        }

        // Zoho's line totals include the tax when its prices do.
        $inclusive = (bool) ($invoice['is_inclusive_tax'] ?? false);
        $rates = array_map(static fn (array $s) => [$inclusive ? $s[0] - $s[1] : $s[0], $s[1]], $sums);
        $total = $minor($invoice['total']);

        $negative = array_filter($rates, static fn (array $r) => $r[0] < 0 || $r[1] < 0) !== [];

        if ($rates === [] || $negative || array_sum(array_map(static fn (array $r) => $r[0] + $r[1], $rates)) !== $total || $amountMinor > $total) {
            return null;
        }

        if ($amountMinor !== $total) {
            if (count($rates) !== 1) {
                return null;
            }

            $rate = (string) array_key_first($rates);
            $vat = (int) Decimal::round(bcdiv(Decimal::mul((string) $amountMinor, $rate), Decimal::add('100', $rate), Decimal::SCALE), 0);
            $rates = [$rate => [$amountMinor - $vat, $vat]];
        }

        ksort($rates);

        return array_map(static fn (array $r) => [-$r[0], -$r[1]], $rates);
    }

    /**
     * Records the issued credit note, or issues its reservation. A reservation whose amount the credit note does not match
     * is abandoned, and the credit note is recorded under the next key with what it says. With `$evidence` and `$actor` it
     * was made outside the API, by the accountant in Zoho.
     *
     * @param array<string, array{0: int, 1: int}> $rates used only when the credit note tells no amount of its own
     * @return array{id: string, status: string}
     * @throws CorrectionException
     */
    public function record(string $originalId, string $key, string $currency, string $documentId, ?string $issuedOn, string $reason, array $rates = [],
        ?string $evidence = null, ?string $actor = null): array
    {
        $record = static fn (string $key, array $lines) => new Correction($originalId, self::SOURCE, $key, $currency, $lines, documentId: $documentId,
            issuedOn: $issuedOn, route: $evidence === null ? Correction::API : Correction::EXTERNAL, evidence: $evidence, actor: $actor, reasonCode: $reason);

        $live = $this->liveKey($originalId, $key);

        try {
            $stored = $this->ledger->record($record($live, []));
        } catch (CorrectionException $e) {
            $pending = $this->find($originalId, $live);

            if ($e->reason === 'lines_required' && $pending === null && $rates !== []) {
                $stored = $this->ledger->record($record($live, self::lines($rates)));
            } elseif ($e->reason === 'document_mismatch' && $pending?->status === CorrectionRecord::PENDING) {
                // Between the two calls the credit note, registered already, counts from its own total.
                $this->ledger->abandon($pending->id, self::TOTAL_DIFFERS);
                $stored = $this->ledger->record($record($this->liveKey($originalId, $key), []));
            } else {
                throw $e;
            }
        }

        return ['id' => $stored->id, 'status' => $stored->status];
    }

    /** The id of the correction still reserved under `$key` or one of its next keys, if any. */
    public function pending(string $originalId, string $key): ?string
    {
        foreach ($this->queries->position($originalId)?->corrections ?? [] as $r) {
            if ($r->source === self::SOURCE && $r->status === CorrectionRecord::PENDING && ($r->key === $key || str_starts_with($r->key, $key . '/'))) {
                return $r->id;
            }
        }

        return null;
    }

    /** aZoho will not ask Zoho for the reserved credit note: it stays due with `$code` until it is made outside the API. */
    public function block(string $id, string $code): void
    {
        $this->quietly(fn () => $this->ledger->block($id, $code));
    }

    /** What the reservation held is free again. */
    public function abandon(string $id, string $code): void
    {
        $this->quietly(fn () => $this->ledger->abandon($id, $code));
    }

    /**
     * Names the aFina refund that paid the credit note back, for `$amountMinor` in all and at most what is left to settle.
     * The same refund again returns its settlement; null when nothing is left. More of the same refund later, a top-up, is
     * recorded as a settlement of its own for the difference; with an aFina whose ledger cannot, it stays outstanding,
     * refused as `top_up_unsupported`.
     *
     * @return string|null the refund's last settlement
     * @throws CorrectionException
     */
    public function settle(string $id, string $refundId, int $amountMinor, string $currency, ?string $day, string $actor = self::ACTOR): ?string
    {
        for ($try = 1; ; $try++) {
            $record = $this->queries->find($id) ?? throw new CorrectionException('correction_unknown', "No correction {$id}.");
            [$held, $last] = self::settledBy($record, $refundId);
            $amount = min($amountMinor - $held, abs($record->netMinor) - $record->settledMinor());

            if ($record->status !== CorrectionRecord::ISSUED || $amount <= 0) {
                return $last;
            }

            if ($last !== null && !$this->topsUp()) {
                throw new CorrectionException(self::TOP_UP_UNSUPPORTED, "Correction {$id} holds refund {$refundId} for {$held}; the ledger cannot raise it.");
            }

            // Tagged by the total it adds to: two workers that read the same total take the same ref, so only one of them adds to it.
            $ref = $last === null ? $refundId : $refundId . '#after-' . $held;

            try {
                return $this->ledger->settle($id, new Settlement(Settlement::REFUND, $ref, $amount, $currency, $day, actor: $actor))->id;
            } catch (CorrectionException $e) {
                // Another worker settled some of it since it was read: only what is still missing is recorded.
                if ($try >= self::SETTLE_TRIES || !in_array($e->reason, ['conflict', 'exceeds_settleable'], true)) {
                    throw $e;
                }
            }
        }
    }

    /**
     * What the aFina refund settled of the correction, its top-ups included, and the last of those settlements.
     *
     * @return array{0: int, 1: string|null}
     */
    private static function settledBy(CorrectionRecord $record, string $refundId): array
    {
        $held = 0;
        $last = null;

        foreach ($record->settlements as $s) {
            if ($s->kind === Settlement::REFUND && ($s->ref === $refundId || str_starts_with($s->ref, $refundId . '#'))) {
                $held += $s->amountMinor;
                $last = $s->id;
            }
        }

        return [$held, $last];
    }

    /**
     * Tax base and VAT per VAT rate of a credit note's line items, below zero, in minor units: gross prices split at the
     * rate, net prices taxed at it, then the rounding put on the largest rate so they add up to `$amount`. An estimate held
     * until Zoho made the credit note, whose own total then counts. Null when a line's amount or rate cannot be told, or
     * the lines are further from `$amount` than rounding goes.
     *
     * @param list<array<string, mixed>> $lines the `line_items` of the request
     * @param array<string, mixed> $invoice Zoho's answer for the invoice, whose lines tell the rates of their taxes
     * @return array<string, array{0: int, 1: int}>|null
     */
    public static function estimate(Connection $connection, array $lines, array $invoice, string $amount, string $currency): ?array
    {
        $exponent = CurrencyTable::exponent($currency);
        $inclusive = (bool) ($invoice['is_inclusive_tax'] ?? false);
        $percent = [];

        foreach ((array) ($invoice['line_items'] ?? []) as $line) {
            if (is_array($line) && (string) ($line['tax_id'] ?? '') !== '' && is_numeric($line['tax_percentage'] ?? null)) {
                $percent[(string) $line['tax_id']] = Decimal::of($line['tax_percentage']);
            }
        }

        if ($exponent === null || $lines === []) {
            return null;
        }

        $minor = static fn (string $value) => Money::fromDecimalString(Decimal::round($value, $exponent), $currency)->amount_minor;
        $rates = [];

        foreach ($lines as $line) {
            $taxId = (string) ($line['tax_id'] ?? '');
            $rate = $taxId === '' ? '0' : ($percent[$taxId] ?? (($p = MappedTaxResolver::taxPercentage($connection, $taxId)) === null ? null : Decimal::of($p)));
            $discount = $line['discount'] ?? 0;

            if ($rate === null || !is_numeric($discount) || !is_numeric($line['rate'] ?? null) || !is_numeric($line['quantity'] ?? null)) {
                return null;
            }

            $price = $minor(Decimal::sub(Decimal::mul(Decimal::of($line['rate']), Decimal::of($line['quantity'])), Decimal::of($discount)));
            $key = str_contains($rate, '.') ? rtrim(rtrim($rate, '0'), '.') : $rate;

            if (preg_match('/^\d{1,3}(\.\d{1,4})?$/D', $key) !== 1) {
                return null;
            }

            $vat = (int) Decimal::round(bcdiv(Decimal::mul((string) $price, $rate), $inclusive ? Decimal::add('100', $rate) : '100', Decimal::SCALE), 0);
            $base = $inclusive ? $price - $vat : $price;
            $rates[$key] = [($rates[$key][0] ?? 0) + $base, ($rates[$key][1] ?? 0) + $vat];
        }

        $off = $minor(Decimal::of($amount)) - array_sum(array_map(static fn (array $r) => $r[0] + $r[1], $rates));

        if (abs($off) > count($lines)) {
            return null;
        }

        uasort($rates, static fn (array $a, array $b) => ($b[0] + $b[1]) <=> ($a[0] + $a[1]));
        $rates[array_key_first($rates)][0] += $off;
        ksort($rates);

        return array_map(static fn (array $r) => [-$r[0], -$r[1]], $rates);
    }

    /**
     * Names the part of the credit note applied to what its own invoice still had open, with no money moved (ACC-12s): once,
     * for exactly that amount. Null with an aFina without that kind of settlement.
     *
     * @throws CorrectionException
     */
    public function applied(string $id, string $originalId, int $amountMinor, string $currency, ?string $day): ?string
    {
        if (!defined(Settlement::class . '::APPLIED')) {
            return null;
        }

        return $this->ledger->settle($id, new Settlement(Settlement::APPLIED, $originalId, $amountMinor, $currency, $day, actor: self::ACTOR))->id;
    }

    /** The first key of the correction that is free: neither abandoned nor withdrawn. */
    private function liveKey(string $originalId, string $key): string
    {
        $used = array_filter([CorrectionRecord::ABANDONED, defined(CorrectionRecord::class . '::WITHDRAWN') ? constant(CorrectionRecord::class . '::WITHDRAWN') : null]);
        $ours = [];

        foreach ($this->queries->position($originalId)?->corrections ?? [] as $r) {
            if ($r->source === self::SOURCE) {
                $ours[$r->key] = $r->status;
            }
        }

        for ($n = 1; $n <= self::MAX_KEYS; $n++) {
            $candidate = $n === 1 ? $key : $key . '/' . $n;

            if (!in_array($ours[$candidate] ?? null, $used, true)) {
                return $candidate;
            }
        }

        throw new CorrectionException('conflict', "Correction {$key} was abandoned " . self::MAX_KEYS . ' times.');
    }

    private function find(string $originalId, string $key): ?CorrectionRecord
    {
        foreach ($this->queries->position($originalId)?->corrections ?? [] as $r) {
            if ($r->source === self::SOURCE && $r->key === $key) {
                return $r;
            }
        }

        return null;
    }

    private function tryWithdraw(string $id): void
    {
        try {
            $this->withdraw($id);
        } catch (CorrectionException) {
        }
    }

    /** A correction no longer pending (issued meanwhile, or by the external route) keeps its state. */
    private function quietly(\Closure $move): void
    {
        try {
            $move();
        } catch (CorrectionException $e) {
            if ($e->reason !== 'not_pending') {
                throw $e;
            }
        }
    }

    /**
     * @param array<string, array{0: int, 1: int}> $rates
     * @return list<CorrectionLine>
     */
    private static function lines(array $rates): array
    {
        $lines = [];

        foreach ($rates as $rate => [$base, $vat]) {
            if ($base !== 0 || $vat !== 0) {
                $lines[] = new CorrectionLine((string) $rate, $base, $vat);
            }
        }

        return $lines;
    }
}
