<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Delivery;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Delivery\DeliveryFilter;
use Elcreator\aFina\Delivery\DeliveryQueries;
use Elcreator\aFina\Delivery\DeliveryRecord;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aZoho\Exceptions\PolicyException;

/** The deliveries of orders that wait for a person: parked, or failed for good. */
final class WaitingDeliveries
{
    /** The most payment deliveries looked through; their events name the orders in the payload only. */
    public const PAYMENTS_READ = 200;

    /** Why the invoice of a cancelled order is still open. */
    private const CANCEL = [PolicyException::CANCEL_WITH_PAYMENTS, PolicyException::CANCEL_MANUAL, PolicyException::CANCEL_CHANGED,
        PolicyException::CANCEL_STATUS, PolicyException::CANCEL_UNCONFIRMED, PolicyException::CANCEL_REFUSED];

    /** The most deliveries counted per consumer and status. */
    public const COUNTED = 100;

    private const STATUSES = [DeliveryStatus::PARKED, DeliveryStatus::DEAD];

    private readonly DeliveryQueries $deliveries;

    public function __construct(?DeliveryQueries $deliveries = null)
    {
        $this->deliveries = $deliveries ?? new DeliveryQueries();
    }

    /**
     * One query per source and one for the payments, however many orders.
     *
     * @param list<array{0: string, 1: string}> $orders source and local id
     * @return array{orders: array<string, list<DeliveryRecord>>, complete: bool} by {@see key()}; not complete when there may be more payment deliveries than looked through
     */
    public function of(Connection $connection, array $orders): array
    {
        $ids = [];
        $found = [];

        foreach ($orders as [$source, $id]) {
            $ids[$source][] = $id;
        }

        foreach ($ids as $source => $of) {
            foreach ($this->orders($connection, (string) $source, $of) as $delivery) {
                $found[self::key($delivery->source, $delivery->entityId)][] = $delivery;
            }
        }

        $payments = $orders === [] ? [] : $this->deliveries->list(new DeliveryFilter(PaymentsSubscriber::consumer($connection->id()), self::STATUSES, withPayload: true), self::PAYMENTS_READ);

        foreach ($payments as $delivery) {
            foreach (self::paid($delivery) as $key) {
                $found[$key][] = $delivery;
            }
        }

        return ['orders' => $found, 'complete' => count($payments) < self::PAYMENTS_READ];
    }

    /**
     * How many deliveries of the connection wait or failed, also of orders that have no invoice yet.
     *
     * @return list<array{consumer: string, status: string, count: int}> without those that are 0; above {@see COUNTED} there may be more
     */
    public function counts(Connection $connection): array
    {
        $counts = [];

        foreach ([OrdersSubscriber::consumer($connection->id()), PaymentsSubscriber::consumer($connection->id())] as $consumer) {
            foreach (self::STATUSES as $status) {
                // Not statusCounts(), which reads every delivery the consumer ever had.
                $count = count($this->deliveries->list(new DeliveryFilter($consumer, [$status]), self::COUNTED + 1));
                $count === 0 || $counts[] = ['consumer' => $consumer, 'status' => $status, 'count' => $count];
            }
        }

        return $counts;
    }

    /** The waiting cancellation of an order, the latest when there are several. */
    public function cancellation(Connection $connection, string $source, string $orderId): ?DeliveryRecord
    {
        $waiting = array_filter($this->orders($connection, $source, [$orderId]), self::isCancellation(...));
        usort($waiting, static fn (DeliveryRecord $a, DeliveryRecord $b) => $b->createdAt <=> $a->createdAt);

        return $waiting[0] ?? null;
    }

    /** One that failed for good is not among them: redelivering it is an action of aFina with aFina's permission. */
    public static function isCancellation(DeliveryRecord $delivery): bool
    {
        return $delivery->status === DeliveryStatus::PARKED && in_array(strtolower((string) self::code($delivery)), array_map(static fn (string $code) => str_replace('.', '_', $code), self::CANCEL), true);
    }

    /** A waiting cancellation whose next run is due: somebody asked for it, or aFina looks again by itself. */
    public static function isDue(DeliveryRecord $delivery): bool
    {
        return self::isCancellation($delivery) && $delivery->nextAt !== null && $delivery->nextAt <= Carbon::now();
    }

    /** Why it waits; of one that waited too long, what it waited for. */
    public static function code(DeliveryRecord $delivery): ?string
    {
        return $delivery->park?->code ?? $delivery->errorCode;
    }

    public static function key(string $source, string $orderId): string
    {
        return $source . "\n" . $orderId;
    }

    /**
     * @param list<string> $ids
     * @return list<DeliveryRecord>
     */
    private function orders(Connection $connection, string $source, array $ids): array
    {
        return $this->deliveries->list(new DeliveryFilter(OrdersSubscriber::consumer($connection->id()), self::STATUSES, source: $source, entityType: 'order', entityIds: $ids), DeliveryQueries::MAX_LIMIT);
    }

    /** @return list<string> keys of the orders the money belongs to */
    private static function paid(DeliveryRecord $delivery): array
    {
        $keys = [];

        foreach ((array) ($delivery->payload['allocations'] ?? []) as $allocation) {
            if (is_array($allocation) && is_scalar($allocation['commerce_source'] ?? null) && is_scalar($allocation['order_local_id'] ?? null)) {
                $keys[] = self::key((string) $allocation['commerce_source'], (string) $allocation['order_local_id']);
            }
        }

        // The site may hide the payload; a parked one still names the orders that wake it.
        foreach ($delivery->park?->waitsFor ?? [] as $subject) {
            $subject->entityType !== 'order' || $keys[] = self::key($subject->source, $subject->entityId);
        }

        return array_values(array_unique($keys));
    }
}
