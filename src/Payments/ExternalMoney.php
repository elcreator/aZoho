<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Payments;

use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Documents\Corrections\MirroredRefunds;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\External\AdoptionTarget;
use Elcreator\aFina\Finance\External\ExternalMoneyLedger;
use Elcreator\aFina\Finance\External\ExternalMovement;
use Elcreator\aFina\Finance\External\ExternalOrigins;
use Elcreator\aFina\Finance\External\MovementState;
use Elcreator\aFina\Finance\External\OriginAllocation;
use Elcreator\aFina\Hooks\SoftEvents;
use Elcreator\aFina\References\ExternalIdentity;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;
use Elcreator\aFina\References\ReferenceQuery;
use Elcreator\aFina\Support\SiteDay;
use Elcreator\aZoho\Connections\ZohoConnections;
use Elcreator\aZoho\Routing\ConnectionRouter;
use Illuminate\Support\Facades\Schema;

/**
 * Payments entered in Zoho, told to aFina's ledger of money recorded in an accounting service (ACC-07), and where the
 * payments aZoho sends to Zoho came from. The only place that names the kernel's `Finance\External` classes, so an aFina
 * without them never loads it: make() answers null and the static methods do nothing.
 *
 * A payment is one movement per invoice it is applied to: the Zoho payment id with the invoice id as its allocation.
 * Zoho does not document whether `invoice_payment_id` survives an edit of the payment, and a payment applies to an
 * invoice once, so the invoice id is the stable allocation.
 */
final class ExternalMoney
{
    /** What the ledger did, as its AdoptionResult names it. */
    public const ADOPTED = 'adopted';
    public const MATCHED = 'matched';
    public const UNCHANGED = 'unchanged';
    public const REVIEW = 'review';
    public const OWN_EXPORT = 'own_export';
    public const DECLINED = 'declined';
    public const CHANGED = 'changed';
    public const UNKNOWN = 'unknown';

    public const REVERSED = 'reversed';
    public const DEALLOCATED = 'deallocated';

    /** How the ledger holds a movement, {@see self::standing()}. */
    public const WAITS = 'waits';
    public const COUNTED = 'counted';
    public const IDLE = 'idle';

    /**
     * A reference from the Zoho invoice to its order as Finance names the order (`order` with its source), one per
     * invoice, written before aFina 0.1.84: its ledger did not read the invoice reference's `<source>.order` as that
     * order. Rows written then stay; a newer aFina binds the invoice reference itself.
     */
    public const BINDING = 'zoho.books.invoice_order';

    private bool $installed = false;

    private static ?bool $current = null;

    private bool $dated = false;

    private bool $daily = false;

    /** @param \Closure(): ExternalMoneyLedger $ledger the container's, which carries the recognisers of the shop's receipts */
    private function __construct(private readonly \Closure $ledger, private readonly ExternalReferenceRepository $references)
    {
    }

    public static function available(): bool
    {
        return class_exists(ExternalMoneyLedger::class);
    }

    /** @param \Closure(string): object $make resolves a class from the container */
    public static function make(\Closure $make, ExternalReferenceRepository $references): ?self
    {
        return self::available() ? new self(static fn () => $make(ExternalMoneyLedger::class), $references) : null;
    }

    /**
     * Whether aFina has the ledger calls of 0.1.84: find(), the `<source>.order` binding, an export to several orders
     * and origins that check their own table. Older ones keep the alias binding and aZoho's own checks.
     */
    public static function current(): bool
    {
        return self::$current ??= class_exists(MovementState::class) && class_exists(OriginAllocation::class) && method_exists(ExternalMoneyLedger::class, 'find');
    }

    /** Whether aFina tells of a person's decision (0.1.86); with an older one a payment taken out keeps its row as before. */
    public static function tells(): bool
    {
        return self::current() && method_exists(SoftEvents::class, 'externalMoneyDecided');
    }

    /**
     * Whether aFina asks a person itself about another day of an adopted payment (0.1.86 and its migration run), from the
     * day each {@see self::observe()} reports.
     */
    public function asksDay(): bool
    {
        // The kernel watches the day only with both columns; the constant alone is there before its migration runs.
        return self::current() && defined(ExternalMoneyLedger::class . '::CASH_REDATED')
            && ($this->dated = $this->dated || Schema::hasColumns(ExternalMoneyLedger::TABLE, ['reported_occurred_at', 'settled_occurred_at']));
    }

    /**
     * Whether aFina takes a day without a time and counts days at the website (0.1.87 and its migration run). Before the
     * migration it would take the day for midnight UTC, which may still be ahead on a site east of UTC.
     */
    public function takesDay(): bool
    {
        return self::current() && class_exists(SiteDay::class) && property_exists(ExternalMovement::class, 'occurredOn')
            && ($this->daily = $this->daily || Schema::hasColumns(ExternalMoneyLedger::TABLE, ['occurred_on', 'reported_on', 'settled_on', 'day_zone']));
    }

    /** @internal for tests: act as with an aFina before 0.1.84 (true), or as the installed one (false). */
    public static function olderKernel(bool $older): void
    {
        self::$current = $older ? false : null;
    }

    /** Whether aFina's migrations made the ledger's tables. */
    public function installed(): bool
    {
        return $this->installed = $this->installed || Schema::hasTable(ExternalMoneyLedger::TABLE);
    }

    /**
     * Reports a payment applied to one invoice of an order.
     *
     * @param string|null $occurredAt null says nothing about the day: the ledger keeps what it has
     * @param string|null $occurredOn the day (Y-m-d) instead of a time, only where {@see self::takesDay()}
     *
     * @return array{status: string, state: string, movement: string, payment: ?string, code: ?string}
     */
    public function observe(Connection $connection, OrderSnapshot $order, object $document, string $paymentId, Money $money, ?string $occurredAt, string $method, string $kind,
        ?string $reference, bool $partialAllowed, ?string $occurredOn = null): array
    {
        $invoiceId = (string) $document->zoho_id;
        $target = new AdoptionTarget(self::order($order), PaymentRows::organization($connection), strtoupper($order->currency), $order->total->amount_minor,
            $this->bind($connection, $order, $document), mb_strcut((string) $document->zoho_number, 0, 191));
        $result = ($this->ledger)()->observe(new ExternalMovement(PaymentImporter::SOURCE, $connection->id(), $connection->environment(), PaymentRows::organization($connection),
            ExternalMovement::PAYMENT, $paymentId, $money, [$target], $invoiceId,
            // An older aFina does not know the argument.
            ...($occurredOn === null ? [] : ['occurredOn' => $occurredOn]), partialAllowed: $partialAllowed, occurredAt: $occurredAt, methodCode: $method,
            ledgerKind: $kind, reference: $reference === null || trim($reference) === '' ? null : mb_strcut(trim($reference), 0, 191)));

        return ['status' => $result->status, 'state' => $result->state, 'movement' => $result->movementId, 'payment' => $result->paymentId, 'code' => $result->code];
    }

    /**
     * The payment was deleted in Zoho ({@see self::REVERSED}) or no longer applies to the invoice ({@see self::DEALLOCATED}).
     *
     * @return string {@see self::UNKNOWN} when the ledger never had it
     */
    public function withdraw(Connection $connection, string $paymentId, string $invoiceId, string $how, ?string $evidence = null): string
    {
        return ($this->ledger)()->withdraw($connection->environment(), $connection->id(), PaymentRows::organization($connection), ExternalMovement::PAYMENT, $paymentId, $invoiceId,
            $how === self::DEALLOCATED ? ExternalMoneyLedger::DEALLOCATED : ExternalMoneyLedger::REVERSED, $evidence)->status;
    }

    /**
     * How the ledger holds the movement of a payment on an invoice: {@see self::WAITS} while a person may decide it in
     * its review, {@see self::COUNTED} once it counts or counted for an order, {@see self::IDLE} otherwise (never seen,
     * declined, aZoho's own, or withdrawn before it counted). Null with an aFina before 0.1.84, which cannot tell.
     */
    public function standing(Connection $connection, string $paymentId, string $invoiceId): ?string
    {
        if (!self::current()) {
            return null;
        }

        $state = ($this->ledger)()->find($connection->environment(), $connection->id(), PaymentRows::organization($connection), ExternalMovement::PAYMENT, $paymentId, $invoiceId);

        return match (true) {
            $state?->state === ExternalMoneyLedger::REVIEW => self::WAITS,
            $state?->order !== null => self::COUNTED,
            default => self::IDLE,
        };
    }

    /**
     * What the ledger holds of the movement of a payment on an invoice, as {@see self::observe()} tells it, with the order it
     * counts or counted for. Null when it never saw the payment, or with an aFina before 0.1.84.
     *
     * @return array{status: string, state: string, movement: string, payment: ?string, kind: ?string, order: ?array{0: string, 1: string}}|null
     */
    public function held(Connection $connection, string $paymentId, string $invoiceId): ?array
    {
        $state = self::current() ? ($this->ledger)()->find($connection->environment(), $connection->id(), PaymentRows::organization($connection), ExternalMovement::PAYMENT, $paymentId, $invoiceId) : null;

        return $state === null ? null : ['status' => self::UNCHANGED, 'state' => $state->state, 'movement' => $state->movementId, 'payment' => $state->paymentId, 'kind' => $state->ledgerKind,
            'order' => $state->order === null ? null : [$state->order->source, $state->order->localId]];
    }

    /** Binds the invoice to the order as the ledger reads orders; null when the invoice id does not fit a reference. */
    private function bind(Connection $connection, OrderSnapshot $order, object $document): ?ExternalIdentity
    {
        $invoiceId = (string) $document->zoho_id;

        if ($invoiceId === '' || strlen($invoiceId) > 64) {
            return null;
        }

        // The invoice reference names its order `<source>.order`, which this aFina reads as that source's order.
        if (self::current()) {
            return new ExternalIdentity(ZohoConnections::PROVIDER, ConnectionRouter::INVOICE_ENTITY, $invoiceId, $connection->id(), $connection->environment());
        }

        $this->references->attach(new ReferenceBinding(new ReferenceQuery(ZohoConnections::PROVIDER, self::BINDING, 'order', $order->localId, $connection->id(), $connection->environment(),
            $order->source, $invoiceId), $invoiceId));

        return new ExternalIdentity(ZohoConnections::PROVIDER, self::BINDING, $invoiceId, $connection->id(), $connection->environment());
    }

    private static function order(OrderSnapshot $order): OrderIdentity
    {
        return new OrderIdentity($order->environment, $order->source, $order->localId);
    }

    /**
     * Before aZoho sends a captured payment (by its Finance id) to Zoho: the order and amount of each invoice it is
     * applied to. An aFina before 0.1.84, or one whose migrations have not made the allocations table yet, holds the
     * first one only.
     *
     * @param non-empty-list<array{OrderSnapshot, Money}> $parts
     */
    public static function exporting(Connection $connection, string $localRef, array $parts): void
    {
        if (($origins = self::origins()) === null) {
            return;
        }

        // aFina throws for several parts without the allocations table or beyond its limit; one is held as before then.
        $several = self::current() && count($parts) > 1 && count($parts) <= ExternalOrigins::MAX_ALLOCATIONS && Schema::hasTable(ExternalOrigins::ALLOCATIONS);
        [$order, $money] = $parts[0];
        $origins->exporting($connection->environment(), $connection->id(), PaymentRows::organization($connection), 'payment', $localRef, ExternalMovement::PAYMENT,
            $several ? array_map(static fn (array $part) => new OriginAllocation(self::order($part[0]), $part[1]), $parts) : self::order($order), $several ? null : $money);
    }

    /** Whether aFina refuses exporting() until its migrations have run; one before 0.1.96 notes nothing instead. */
    public static function refuses(): bool
    {
        return self::available() && self::current() && class_exists(MirroredRefunds::class) && !Schema::hasTable(ExternalOrigins::TABLE);
    }

    /** Zoho made the payment with this id. */
    public static function exported(Connection $connection, string $localRef, string $zohoId): void
    {
        if (($origins = self::origins()) !== null) {
            $origins->exported($connection->environment(), $connection->id(), PaymentRows::organization($connection), 'payment', $localRef, ExternalMovement::PAYMENT, $zohoId);
        }
    }

    /** Zoho made nothing for the attempt. */
    public static function failed(Connection $connection, string $localRef): void
    {
        if (($origins = self::origins()) !== null) {
            $origins->failed($connection->environment(), $connection->id(), 'payment', $localRef);
        }
    }

    /** aFina's origins; one before 0.1.84 only once its migrations made their table, as it does not check it itself. */
    private static function origins(): ?ExternalOrigins
    {
        return self::available() && (self::current() || Schema::hasTable(ExternalOrigins::TABLE)) ? new ExternalOrigins() : null;
    }

    /** False when the Finance payment was adopted from this connection: sending it there again would count it twice. */
    public static function mayExport(string $connectionId, string $paymentId): bool
    {
        return !self::available() || $paymentId === '' || (new ExternalOrigins())->mayExport($connectionId, $paymentId);
    }

    /** Whether the Finance payment was adopted from this connection, also when a person chose its order in aFina. */
    public static function adoptedFrom(string $connectionId, string $paymentId): bool
    {
        return self::available() && $paymentId !== '' && (new ExternalOrigins())->adoptedFrom($paymentId) === $connectionId;
    }
}
