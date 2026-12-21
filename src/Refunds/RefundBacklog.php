<?php

// SPDX-License-Identifier: GPL-3.0-or-later

namespace Elcreator\aZoho\Refunds;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Delivery\DeliveryFilter;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\DeliveryQueries;
use Elcreator\aFina\Delivery\DeliveryRecord;
use Elcreator\aFina\Delivery\DeliveryStatus;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aZoho\Delivery\InvoiceDelivery;
use Elcreator\aZoho\Delivery\PaymentsSubscriber;
use Elcreator\aZoho\Exceptions\ValidationException;
use Illuminate\Support\Facades\DB;

/**
 * Refunds that were skipped while `refund.export` was off become tasks for the accountant, only when a person asks for it. Each is run
 * through the delivery of refunds again, as the consumer saw it, so a refund already a task or credited by aZoho is not taken twice.
 */
final class RefundBacklog
{
    /** The refund deliveries read in one page, the latest first; all pages are looked through. */
    public const READ = 500;

    /** Readings of the whole list at most; two at least, as only two equal readings show that it held still. */
    public const PASSES = 4;

    /**
     * @param \Closure(): InvoiceDelivery $delivery
     * @param (\Closure(DeliveryFilter, int, int): list<DeliveryRecord>)|null $deliveries a page by limit and offset; aFina's list of deliveries by default
     */
    public function __construct(
        private readonly RefundExporter $refunds,
        private readonly AccountantRefunds $accountant,
        private readonly \Closure $delivery,
        private readonly ?\Closure $deliveries = null,
    ) {
    }

    /**
     * @return array{queued: int, refunds: int, failed: int, complete: bool} tasks made, skipped refunds found, those that could not be
     *     made now, and whether the list of deliveries held still for one whole reading (else run it again)
     * @throws ValidationException NOT_ACCOUNTANT while refunds are not left to the accountant
     */
    public function queue(Connection $connection): array
    {
        if ($this->refunds->mode($connection) !== RefundExporter::ACCOUNTANT) {
            throw new ValidationException(ValidationException::NOT_ACCOUNTANT, 'refund.export is not accountant for this connection.');
        }

        $list = $this->deliveries ?? static fn (DeliveryFilter $filter, int $limit, int $offset): array => (new DeliveryQueries())->list($filter, $limit, $offset);
        $filter = new DeliveryFilter(PaymentsSubscriber::consumer($connection->id()), [DeliveryStatus::SUCCEEDED], 'PaymentRefunded', withPayload: true);
        $result = ['queued' => 0, 'refunds' => 0, 'failed' => 0, 'complete' => false];
        $seen = [];
        $previous = null;

        // The list has offsets only, latest change first: a delivery that changes or goes meanwhile shifts the pages, and one could be
        // passed over. So the whole list is read again until two readings in a row give the same deliveries in the same order, each
        // page starting on the last row of the one before. A delivery read again is not taken twice.
        for ($pass = 0; $pass < self::PASSES && !$result['complete']; $pass++) {
            $order = [];
            $moved = false;
            $last = null;

            for ($offset = 0; ; $offset += self::READ - 1) {
                $page = $list($filter, self::READ, $offset);
                $shifted = $last !== null && ($page[0] ?? null)?->id !== $last;
                $moved = $moved || $shifted;
                $new = [];

                foreach ($page as $delivery) {
                    // A delivery run again between readings keeps its id, not its receipt: what it holds counts, so a changed one is taken again.
                    $key = self::version($delivery);
                    $order[$key] = true;

                    if (!isset($seen[$key])) {
                        $seen[$key] = true;
                        $new[] = $delivery;
                    }
                }

                $this->queuePage($connection, $new, $result);

                // Moved and nothing new: the list moved back by a page or more, or does not page at all; the next reading starts over.
                if (count($page) < self::READ || ($shifted && $new === [])) {
                    break;
                }

                $last = $page[self::READ - 1]->id;
            }

            $result['complete'] = !$moved && array_keys($order) === $previous;
            $previous = array_keys($order);
        }

        return $result;
    }

    /** The delivery as it stood when read: its id with what may change when it is run again. */
    private static function version(DeliveryRecord $delivery): string
    {
        return $delivery->id . "\n" . hash('sha256', json_encode([$delivery->status, $delivery->attempts, $delivery->receipt, $delivery->updatedAt?->format('U.u')], JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<DeliveryRecord> $deliveries
     * @param array{queued: int, refunds: int, failed: int} $result
     */
    private function queuePage(Connection $connection, array $deliveries, array &$result): void
    {
        $count = static fn (): int => DB::table(AccountantRefunds::TABLE)->where('connection_id', $connection->id())->count();

        foreach ($deliveries as $delivery) {
            if (($delivery->receipt['skipped'] ?? null) !== 'refund_export_off' || $delivery->payload === null) {
                continue;
            }

            $result['refunds']++;
            $at = ($delivery->createdAt ?? new \DateTimeImmutable())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
            $event = new IntegrationEvent($delivery->eventId, $delivery->eventType, 1, $delivery->source, $delivery->entityType, $delivery->entityId, null, $at, $at,
                IntegrationEvent::newId(), null, $delivery->payload);
            $before = $count();
            $outcome = $this->accountant->from(AccountantRefunds::FROM_BACKLOG, fn () => ($this->delivery)()->refund($connection->id(), $event));
            $outcome->kind === DeliveryOutcome::SUCCEEDED ? $result['queued'] += $count() - $before : $result['failed']++;
        }
    }
}
