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
 * A correction is keyed by its refund. A key once abandoned cannot be used again, so a correction asked for again after
 * that takes the next free key (`…/2`, `…/3`, …).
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
    private const MAX_KEYS = 20;
    private const MAX_KEY = 191;

    private bool $installed = false;

    public function __construct(private readonly CorrectionLedger $ledger, private readonly CorrectionQueries $queries)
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

    /** aFina's id of the Zoho invoice the credit note corrects; null while aFina does not hold it. */
    public static function original(Connection $connection, string $invoiceId): ?string
    {
        return (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $connection->id(), $connection->environment(), $invoiceId)?->id;
    }

    /**
     * Holds the credit note's amount before Zoho is asked. The same correction again returns its reservation; one left by
     * a request that was never sent and differs now is taken back first.
     *
     * @param array<string, array{0: int, 1: int}> $rates signed tax base and VAT per VAT rate, in minor units
     * @return array{id: string, key: string}
     * @throws CorrectionException
     */
    public function reserve(string $originalId, string $key, string $currency, array $rates, string $reason): array
    {
        $live = $this->liveKey($originalId, $key);
        $correction = static fn (string $key) => new Correction($originalId, self::SOURCE, $key, $currency, self::lines($rates), reasonCode: $reason);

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

    /**
     * Whether the room of aZoho's own credit notes voided or deleted in Zoho, which the ledger keeps counting once recorded,
     * covers `$rates` alone, in total and per tax treatment. What the ledger has left beyond it is not used: the credit note
     * is sent unreserved, and another package or a manager may reserve that meanwhile. False when what is left is unknown,
     * the invoice is cancelled or replaced, or a standing credit note of aZoho is not in aFina yet, so the ledger does not
     * count it.
     *
     * @param list<string> $creditNoteIds Zoho ids of the withdrawn credit notes
     * @param list<string> $standing Zoho ids of aZoho's other credit notes of the invoice that stand
     * @param array<string, array{0: int, 1: int}> $rates the new credit note, as for reserve()
     */
    public function withdrawnCover(Connection $connection, string $originalId, array $creditNoteIds, array $standing, array $rates): bool
    {
        $find = static fn (string $id) => (new DocumentQueries())->findByExternal(ZohoConnections::PROVIDER, $connection->id(), $connection->environment(), $id);

        // Read before the position: one registered after it is counted there.
        foreach ($standing as $id) {
            if ($find($id) === null) {
                return false;
            }
        }

        $position = $this->queries->position($originalId);

        if ($position === null || $position->closed || $position->remainingMinor === null) {
            return false;
        }

        $documents = [];

        foreach ($creditNoteIds as $id) {
            $document = $find($id);
            $document === null || $documents[$document->id] = true;
        }

        $total = min($position->remainingMinor, 0);
        $buckets = $position->remaining === null ? null
            : array_map(static fn (array $b) => [min($b['base_minor'], 0), min($b['vat_minor'], 0)], $position->remaining);
        $returned = false;

        foreach ($position->corrections as $r) {
            if ($r->status !== CorrectionRecord::ISSUED || $r->documentId === null || !isset($documents[$r->documentId])) {
                continue;
            }

            $returned = true;
            $total -= $r->netMinor;

            foreach ($buckets === null ? [] : $r->lines as $l) {
                $buckets[$l->treatment()] = [($buckets[$l->treatment()][0] ?? 0) - $l->baseDeltaMinor, ($buckets[$l->treatment()][1] ?? 0) - $l->vatDeltaMinor];
            }
        }

        $touched = [];

        foreach (self::lines($rates) as $l) {
            $total += $l->baseDeltaMinor + $l->vatDeltaMinor;

            if ($buckets !== null) {
                $touched[$l->treatment()] = true;
                $buckets[$l->treatment()] = [($buckets[$l->treatment()][0] ?? 0) + $l->baseDeltaMinor, ($buckets[$l->treatment()][1] ?? 0) + $l->vatDeltaMinor];
            }
        }

        return $returned && $total >= 0 && array_filter(array_intersect_key($buckets ?? [], $touched), static fn (array $b) => $b[0] < 0 || $b[1] < 0) === [];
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
     * Names the aFina refund that paid the credit note back, for at most what is left to settle. The same refund again
     * returns its settlement; null when nothing is left.
     *
     * @throws CorrectionException
     */
    public function settle(string $id, string $refundId, int $amountMinor, string $currency, ?string $day, string $actor = self::ACTOR): ?string
    {
        $record = $this->queries->find($id) ?? throw new CorrectionException('correction_unknown', "No correction {$id}.");

        foreach ($record->settlements as $settlement) {
            if ($settlement->kind === Settlement::REFUND && $settlement->ref === $refundId) {
                return $settlement->id;
            }
        }

        $amount = min($amountMinor, abs($record->netMinor) - $record->settledMinor());

        if ($record->status !== CorrectionRecord::ISSUED || $amount <= 0) {
            return null;
        }

        return $this->ledger->settle($id, new Settlement(Settlement::REFUND, $refundId, $amount, $currency, $day, actor: $actor))->id;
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

    /** The first key of the correction that is free or not abandoned. */
    private function liveKey(string $originalId, string $key): string
    {
        $ours = [];

        foreach ($this->queries->position($originalId)?->corrections ?? [] as $r) {
            if ($r->source === self::SOURCE) {
                $ours[$r->key] = $r->status;
            }
        }

        for ($n = 1; $n <= self::MAX_KEYS; $n++) {
            $candidate = $n === 1 ? $key : $key . '/' . $n;

            if (($ours[$candidate] ?? null) !== CorrectionRecord::ABANDONED) {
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
